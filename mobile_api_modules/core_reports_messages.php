<?php

/**
 * PHPNuxBill Mobile API Plugin - Financial Reports, Broadcast Messages, Message Logs & Static Pages Module
 * Path: system/plugin/mobile_api_modules/core_reports_messages.php
 **/

global $config, $_c, $admin, $ui, $UPLOAD_PATH, $PAGES_PATH, $phpnux_root, $_app_stage, $api_secret;

if (!function_exists('ensure_message_logs_table')) {
    /**
     * Memastikan tabel resmi tbl_message_logs (sesuai phpnuxbill.sql) tersedia
     * bahkan pada instalasi PHPNuxBill lama yang belum menjalankan migrasi terbaru.
     */
    function ensure_message_logs_table()
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $db = ORM::get_db();
            $db->exec("CREATE TABLE IF NOT EXISTS `tbl_message_logs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `message_type` VARCHAR(50),
                `recipient` VARCHAR(255),
                `message_content` TEXT,
                `status` VARCHAR(50),
                `error_message` TEXT,
                `sent_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('get_latest_message_log_id')) {
    function get_latest_message_log_id()
    {
        try {
            $db  = ORM::get_db();
            $val = $db->query("SELECT COALESCE(MAX(`id`), 0) FROM `tbl_message_logs`")->fetchColumn();
            return (int) $val;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('record_message_log_if_missing')) {
    /**
     * Mencatat log pengiriman ke tbl_message_logs apabila class Message bawaan web
     * belum otomatis menyisipkan baris log pada pengiriman tersebut (anti-duplikat).
     */
    function record_message_log_if_missing($before_max_id, $message_type, $recipient, $content, $status, $error_message = '')
    {
        try {
            $after_max_id = get_latest_message_log_id();
            if ($after_max_id > (int) $before_max_id) {
                return;
            }
            $log                  = ORM::for_table('tbl_message_logs')->create();
            $log->message_type    = substr(trim((string) $message_type), 0, 50);
            $log->recipient       = substr(trim((string) $recipient), 0, 255);
            $log->message_content = (string) $content;
            $log->status          = substr(trim((string) $status), 0, 50);
            $log->error_message   = (string) $error_message;
            $log->sent_at         = date('Y-m-d H:i:s');
            $log->save();
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('resolve_phpnuxbill_pages_dir')) {
    /**
     * Resolusi direktori pages/ secara aman baik saat $PAGES_PATH berupa path absolut (init.php)
     * maupun path relatif ('pages').
     */
    function resolve_phpnuxbill_pages_dir($root_dir, $pages_path_global)
    {
        $raw = rtrim((string) $pages_path_global, '/\\');
        if ($raw !== '' && is_dir($raw)) {
            return $raw;
        }
        if ($raw !== '') {
            $joined = rtrim($root_dir, '/\\') . DIRECTORY_SEPARATOR . ltrim($raw, '/\\');
            if (is_dir($joined)) {
                return $joined;
            }
        }
        return rtrim($root_dir, '/\\') . DIRECTORY_SEPARATOR . 'pages';
    }
}

switch ($action) {
    // =========================================================================
    // 1. LAPORAN KEUANGAN & RINCIAN PER PAYMENT GATEWAY (SELARAS reports.php)
    // =========================================================================
    case 'admin_reports':
        require_admin_session($api_secret);

        $reset_day = (int) ($config['reset_day'] ?? 1);
        if ($reset_day < 1 || $reset_day > 28) {
            $reset_day = 1;
        }
        $reset_day_pad     = str_pad((string) $reset_day, 2, '0', STR_PAD_LEFT);
        $default_start_day = ((int) date('d') >= $reset_day)
            ? date('Y-m-' . $reset_day_pad)
            : date('Y-m-' . $reset_day_pad, strtotime('-1 MONTH'));

        $start_date  = trim((string) (_req('start_date') ?: _req('sd') ?: $default_start_day));
        $end_date    = trim((string) (_req('end_date') ?: _req('ed') ?: date('Y-m-d')));
        $search      = trim((string) _req('search'));
        $gw_filter   = trim((string) (_req('gateway') ?: _req('method')));
        $type_filter = trim((string) _req('type'));
        $rtr_filter  = trim((string) (_req('router') ?: _req('routers')));
        $limit       = max(20, min(300, (int) (_req('limit') ?: 150)));

        $base_q = ORM::for_table('tbl_transactions')
            ->where_gte('recharged_on', $start_date)
            ->where_lte('recharged_on', $end_date)
            ->where_not_equal('method', 'Customer - Balance')
            ->where_not_like('method', 'Recharge Balance%');

        if ($type_filter !== '' && strtolower($type_filter) !== 'all') {
            $base_q->where('type', $type_filter);
        }
        if ($rtr_filter !== '' && strtolower($rtr_filter) !== 'all') {
            $base_q->where('routers', $rtr_filter);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $base_q->where_raw(
                '(username LIKE ? OR invoice LIKE ? OR plan_name LIKE ? OR method LIKE ?)',
                [$like, $like, $like, $like]
            );
        }

        // Hitung rekap pendapatan per Metode / Payment Gateway pada periode tersebut
        $all_period_rows = (clone $base_q)->find_array();
        $breakdown_map   = [];
        foreach ($all_period_rows as $tr) {
            $raw_m   = trim((string) ($tr['method'] ?? 'Lainnya'));
            $parts   = explode('-', $raw_m, 2);
            $gw_name = strtoupper(trim($parts[0] ?: 'LAINNYA'));
            if (!isset($breakdown_map[$gw_name])) {
                $breakdown_map[$gw_name] = ['gateway' => $gw_name, 'count' => 0, 'total' => 0.0];
            }
            $breakdown_map[$gw_name]['count']++;
            $breakdown_map[$gw_name]['total'] += (float) $tr['price'];
        }
        $gateway_breakdown = array_values($breakdown_map);
        usort($gateway_breakdown, function ($a, $b) {
            return $b['total'] <=> $a['total'];
        });

        if ($gw_filter !== '' && strtolower($gw_filter) !== 'all') {
            $base_q->where_like('method', $gw_filter . '%');
        }

        $total_income = (clone $base_q)->sum('price') ?: 0;
        $total_count  = (clone $base_q)->count();
        $rows         = $base_q->order_by_desc('id')->limit($limit)->find_array();

        api_out(true, 'Laporan keuangan berhasil dimuat', [
            'period' => [
                'start_date' => $start_date,
                'end_date'   => $end_date
            ],
            'summary' => [
                'total_transactions' => (int) $total_count,
                'total_income'       => (float) $total_income
            ],
            'gateway_breakdown' => $gateway_breakdown,
            'active_gateways'   => get_active_gateways($config),
            'transactions'      => $rows
        ]);
        break;

    // =========================================================================
    // 2. KIRIM PESAN PERSONAL & BROADCAST MASSAL (+ LOG KE tbl_message_logs)
    // =========================================================================
    case 'admin_send_message':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin', 'Agent', 'Sales']);
        if (strtolower((string) ($_app_stage ?? '')) === 'demo') {
            api_out(false, 'You cannot perform this action in Demo mode', null, 403);
        }
        @set_time_limit(0);
        ensure_message_logs_table();

        $mode        = strtolower(trim((string) (_post('mode') ?: 'single'))); // single | broadcast
        $customer_id = (int) (_post('customer_id') ?: _post('id_customer'));
        $group       = strtolower(trim((string) (_post('group') ?: 'all'))); // all | active | expired | hotspot | pppoe
        $via         = strtolower(trim((string) (_post('via') ?: 'wa'))); // wa | sms | inbox | email | both | all
        $message_raw = trim((string) _post('message'));
        $comp_name   = $config['CompanyName'] ?? 'PHPNuxBill';
        $subject_raw = trim((string) (_post('subject') ?: ('Informasi Layanan ' . $comp_name)));

        if ($message_raw === '') {
            api_out(false, class_exists('Lang') ? Lang::T('Message is required') : 'Isi pesan tidak boleh kosong.', null, 400);
        }
        if ($via === 'wa' && empty($config['wa_url'])) {
            api_out(false, 'WhatsApp Gateway URL (wa_url) belum dikonfigurasi di Pengaturan Sistem.', null, 400);
        }
        if ($via === 'sms' && empty($config['sms_url'])) {
            api_out(false, 'SMS Gateway URL (sms_url) belum dikonfigurasi di Pengaturan Sistem.', null, 400);
        }

        if (function_exists('run_hook')) {
            try {
                @run_hook($mode === 'single' ? 'send_message_single' : 'send_message_bulk');
            } catch (Throwable $e) {
            }
        }

        $targets = [];
        if ($mode === 'single') {
            $c = ORM::for_table('tbl_customers')->find_one($customer_id);
            if (!$c && !empty(_post('username'))) {
                $c = ORM::for_table('tbl_customers')->where('username', trim((string) _post('username')))->find_one();
            }
            if (!$c) {
                api_out(false, class_exists('Lang') ? Lang::T('Customer not found') : 'Pilih pelanggan tujuan terlebih dahulu.', null, 404);
            }
            $targets[] = $c->as_array();
        } else {
            $q = ORM::for_table('tbl_customers');
            if ($group === 'hotspot') {
                $q->where('service_type', 'Hotspot');
            } elseif ($group === 'pppoe') {
                $q->where('service_type', 'PPPoE');
            } elseif ($group === 'active' || $group === 'expired') {
                $st   = ($group === 'active') ? 'on' : 'off';
                $urs  = ORM::for_table('tbl_user_recharges')->where('status', $st)->find_array();
                $cids = array_values(array_unique(array_column($urs, 'customer_id')));
                if (!empty($cids)) {
                    $q->where_in('id', $cids);
                } else {
                    api_out(false, 'Tidak ada pelanggan dalam kategori ' . $group, null, 404);
                }
            }
            $targets = $q->limit(500)->find_array();
        }

        // Lepaskan lock sesi PHP agar akses web admin tidak tertahan selama pengiriman massal
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $clean_root_url = defined('APP_URL') ? preg_replace('#/system/?$#i', '', rtrim((string) APP_URL, '/')) : '';
        $has_pay_link   = (strpos($message_raw, '[[payment_link]]') !== false);
        $sent_count     = 0;
        $failed_count   = 0;

        foreach ($targets as $cust) {
            $bal_num = (float) ($cust['balance'] ?? 0);
            $bal_fmt = (class_exists('Lang') && method_exists('Lang', 'moneyFormat'))
                ? Lang::moneyFormat($bal_num)
                : (($config['currency_code'] ?? 'Rp.') . ' ' . number_format($bal_num, 0, ',', '.'));

            $raw_phone = trim((string) ($cust['phonenumber'] ?? ''));
            $fmt_phone = ($raw_phone !== '' && class_exists('Lang') && method_exists('Lang', 'phoneFormat'))
                ? Lang::phoneFormat($raw_phone)
                : $raw_phone;
            $cust_label = trim((string) ($cust['fullname'] ?: $cust['username']));

            $search_tags = [
                '[[name]]',
                '[[user_name]]',
                '[[username]]',
                '[[phone]]',
                '[[email]]',
                '[[address]]',
                '[[company_name]]',
                '[[company]]',
                '[[balance]]',
                '[[current_balance]]'
            ];
            $replace_vals = [
                $cust_label,
                $cust['username'],
                $cust['username'],
                $raw_phone,
                $cust['email'] ?? '',
                $cust['address'] ?? '',
                $comp_name,
                $comp_name,
                $bal_fmt,
                $bal_fmt
            ];

            $msg     = str_replace($search_tags, $replace_vals, $message_raw);
            $subject = str_replace($search_tags, $replace_vals, $subject_raw);

            if ($has_pay_link) {
                $pay_url = '';
                if (class_exists('User') && method_exists('User', 'generateToken')) {
                    try {
                        $tok_data = User::generateToken($cust['id'], 1);
                        $tur      = ORM::for_table('tbl_user_recharges')->where('customer_id', $cust['id'])->order_by_desc('id')->find_one();
                        if (!empty($tok_data['token']) && $tur) {
                            $prefix_url = ($clean_root_url !== '') ? ($clean_root_url . '/') : '';
                            $pay_url    = $prefix_url . '?_route=home&recharge=' . $tur['id'] . '&uid=' . urlencode($tok_data['token']);
                        }
                    } catch (Throwable $e) {
                    }
                }
                $msg = str_replace('[[payment_link]]', $pay_url, $msg);
            }

            $ok = false;

            // 2a. WhatsApp
            if ($via === 'wa' || $via === 'both' || $via === 'all') {
                if (!empty($config['wa_url'])) {
                    if ($fmt_phone !== '') {
                        $before_id = get_latest_message_log_id();
                        $wa_err    = '';
                        $wa_ok     = false;
                        try {
                            $res   = notify_whatsapp_customer($fmt_phone, $msg, false);
                            $wa_ok = ($res !== false);
                            if (!$wa_ok) {
                                $wa_err = 'Gateway WhatsApp mengembalikan status gagal.';
                            }
                        } catch (Throwable $e) {
                            $wa_ok  = false;
                            $wa_err = $e->getMessage();
                        }
                        record_message_log_if_missing($before_id, 'WhatsApp', $fmt_phone . ' (' . $cust_label . ')', $msg, $wa_ok ? 'sent' : 'failed', $wa_err);
                        if ($wa_ok) {
                            $ok = true;
                        }
                    } elseif ($via === 'wa') {
                        record_message_log_if_missing(get_latest_message_log_id(), 'WhatsApp', $cust['username'] . ' (' . $cust_label . ')', $msg, 'failed', 'Nomor telepon pelanggan kosong.');
                    }
                }
            }

            // 2b. SMS
            if ($via === 'sms' || $via === 'all' || ($via === 'both' && !empty($config['sms_url']) && empty($config['wa_url']))) {
                if (!empty($config['sms_url'])) {
                    if ($fmt_phone !== '') {
                        $before_id = get_latest_message_log_id();
                        $sms_err   = '';
                        $sms_ok    = false;
                        try {
                            $res    = notify_sms_customer($fmt_phone, $msg, false);
                            $sms_ok = ($res !== false);
                            if (!$sms_ok) {
                                $sms_err = 'Gateway SMS mengembalikan status gagal.';
                            }
                        } catch (Throwable $e) {
                            $sms_ok  = false;
                            $sms_err = $e->getMessage();
                        }
                        record_message_log_if_missing($before_id, 'SMS', $fmt_phone . ' (' . $cust_label . ')', $msg, $sms_ok ? 'sent' : 'failed', $sms_err);
                        if ($sms_ok) {
                            $ok = true;
                        }
                    } elseif ($via === 'sms') {
                        record_message_log_if_missing(get_latest_message_log_id(), 'SMS', $cust['username'] . ' (' . $cust_label . ')', $msg, 'failed', 'Nomor telepon pelanggan kosong.');
                    }
                }
            }

            // 2c. Email
            if ($via === 'email' || $via === 'all') {
                $cust_email = trim((string) ($cust['email'] ?? ''));
                if ($cust_email !== '' && filter_var($cust_email, FILTER_VALIDATE_EMAIL)) {
                    $before_id = get_latest_message_log_id();
                    $em_err    = '';
                    $em_ok     = false;
                    if (class_exists('Message') && method_exists('Message', 'sendEmail')) {
                        try {
                            $res   = Message::sendEmail($cust_email, $subject, $msg, $cust_email);
                            $em_ok = ($res !== false);
                            if (!$em_ok) {
                                $em_err = 'Pengiriman SMTP / Email gagal.';
                            }
                        } catch (Throwable $e) {
                            $em_ok  = false;
                            $em_err = $e->getMessage();
                        }
                    } else {
                        $em_err = 'Layanan Message::sendEmail tidak tersedia.';
                    }
                    record_message_log_if_missing($before_id, 'Email', $cust_email . ' (' . $cust_label . ')', '[' . $subject . '] ' . $msg, $em_ok ? 'sent' : 'failed', $em_err);
                    if ($em_ok) {
                        $ok = true;
                    }
                } elseif ($via === 'email') {
                    record_message_log_if_missing(get_latest_message_log_id(), 'Email', $cust['username'] . ' (' . $cust_label . ')', '[' . $subject . '] ' . $msg, 'failed', 'Alamat email pelanggan kosong atau tidak valid.');
                }
            }

            // 2d. Inbox Pelanggan
            if ($via === 'inbox' || $via === 'both' || $via === 'all') {
                $before_id = get_latest_message_log_id();
                $inb_err   = '';
                $inb_ok    = false;
                if (class_exists('Message') && method_exists('Message', 'addToInbox')) {
                    try {
                        $res    = Message::addToInbox($cust['id'], $subject, $msg, 'Admin');
                        $inb_ok = ($res !== false);
                    } catch (Throwable $e) {
                        $inb_ok  = false;
                        $inb_err = $e->getMessage();
                    }
                } else {
                    try {
                        $inb               = ORM::for_table('tbl_customers_inbox')->create();
                        $inb->customer_id  = $cust['id'];
                        $inb->date_created = date('Y-m-d H:i:s');
                        $inb->subject      = substr($subject, 0, 64);
                        $inb->body         = nl2br($msg);
                        $inb->from         = 'Admin';
                        $inb->admin_id     = (int) ($admin['id'] ?? 0);
                        $inb->save();
                        $inb_ok = true;
                    } catch (Throwable $e) {
                        $inb_ok  = false;
                        $inb_err = $e->getMessage();
                    }
                }
                record_message_log_if_missing($before_id, 'Inbox', $cust['username'] . ' (' . $cust_label . ')', '[' . $subject . '] ' . $msg, $inb_ok ? 'sent' : 'failed', $inb_err);
                if ($inb_ok) {
                    $ok = true;
                }
            }

            if ($ok) {
                $sent_count++;
            } else {
                $failed_count++;
            }
        }

        write_admin_log($admin, 'Mengirim pesan (' . strtoupper($via) . ') ke ' . $sent_count . ' pelanggan (gagal: ' . $failed_count . ')');
        api_out(
            $sent_count > 0,
            $sent_count > 0
                ? ('Pesan berhasil dikirim ke ' . $sent_count . ' pelanggan' . ($failed_count > 0 ? (' (' . $failed_count . ' gagal).') : '.'))
                : 'Gagal mengirim pesan ke tujuan. Periksa riwayat pesan untuk detail error.',
            [
                'sent_count'   => $sent_count,
                'failed_count' => $failed_count,
                'target_total' => count($targets)
            ],
            $sent_count > 0 ? 200 : 400
        );
        break;

    // =========================================================================
    // 3. RIWAYAT PENGIRIMAN PESAN (tbl_message_logs — SELARAS phpnuxbill.sql)
    // =========================================================================
    case 'admin_message_logs':
    case 'message_logs':
        require_admin_session($api_secret);
        ensure_message_logs_table();

        $type_filter   = strtolower(trim((string) (_req('message_type') ?: _req('type'))));
        $status_filter = strtolower(trim((string) _req('status')));
        $search        = trim((string) _req('search'));
        $limit         = max(20, min(300, (int) (_req('limit') ?: 100)));

        $q = ORM::for_table('tbl_message_logs');
        if ($type_filter !== '' && $type_filter !== 'all') {
            if ($type_filter === 'wa' || $type_filter === 'whatsapp') {
                $q->where_raw("(LOWER(message_type) LIKE ? OR LOWER(message_type) = ?)", ['%whatsapp%', 'wa']);
            } else {
                $q->where_raw("LOWER(message_type) LIKE ?", ['%' . $type_filter . '%']);
            }
        }
        if ($status_filter !== '' && $status_filter !== 'all') {
            if ($status_filter === 'sent' || $status_filter === 'success') {
                $q->where_raw("(LOWER(status) LIKE ? OR LOWER(status) LIKE ?)", ['%sent%', '%success%']);
            } elseif ($status_filter === 'failed' || $status_filter === 'error') {
                $q->where_raw("(LOWER(status) LIKE ? OR LOWER(status) LIKE ?)", ['%fail%', '%error%']);
            } else {
                $q->where_raw("LOWER(status) = ?", [$status_filter]);
            }
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $q->where_raw(
                '(recipient LIKE ? OR message_content LIKE ? OR error_message LIKE ? OR message_type LIKE ?)',
                [$like, $like, $like, $like]
            );
        }

        $rows = [];
        try {
            $rows = $q->order_by_desc('id')->limit($limit)->find_array();
        } catch (Throwable $e) {
            $rows = [];
        }

        $total_all    = 0;
        $sent_total   = 0;
        $failed_total = 0;
        try {
            $db           = ORM::get_db();
            $total_all    = (int) $db->query("SELECT COUNT(*) FROM `tbl_message_logs`")->fetchColumn();
            $sent_total   = (int) $db->query("SELECT COUNT(*) FROM `tbl_message_logs` WHERE LOWER(status) LIKE '%sent%' OR LOWER(status) LIKE '%success%'")->fetchColumn();
            $failed_total = (int) $db->query("SELECT COUNT(*) FROM `tbl_message_logs` WHERE LOWER(status) LIKE '%fail%' OR LOWER(status) LIKE '%error%'")->fetchColumn();
        } catch (Throwable $e) {
        }

        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'id'              => (int) ($r['id'] ?? 0),
                'message_type'    => (string) ($r['message_type'] ?? '-'),
                'recipient'       => (string) ($r['recipient'] ?? '-'),
                'message_content' => (string) ($r['message_content'] ?? ''),
                'status'          => (string) ($r['status'] ?? ''),
                'error_message'   => (string) ($r['error_message'] ?? ''),
                'sent_at'         => (string) ($r['sent_at'] ?? '')
            ];
        }

        api_out(true, 'Riwayat pengiriman pesan dimuat', [
            'summary' => [
                'total'        => $total_all,
                'sent_count'   => $sent_total,
                'failed_count' => $failed_total
            ],
            'items' => $items
        ]);
        break;

    // =========================================================================
    // 4. HALAMAN STATIS & TEMPLATE VOUCHER HTML (SELARAS pages.php)
    // =========================================================================
    case 'pages':
    case 'admin_pages':
        require_admin_session($api_secret);
        $root_dir  = !empty($phpnux_root) ? $phpnux_root : dirname(__DIR__, 3);
        $pages_dir = resolve_phpnuxbill_pages_dir($root_dir, $PAGES_PATH ?? 'pages');
        $tpl_dir   = $root_dir . DIRECTORY_SEPARATOR . 'pages_template';

        $page_files = [];
        foreach (glob($pages_dir . '/*.html') ?: [] as $f) {
            $page_files[basename($f, '.html')] = $f;
        }
        foreach (glob($tpl_dir . '/*.html') ?: [] as $tf) {
            $b = basename($tf, '.html');
            if (!isset($page_files[$b])) {
                $page_files[$b] = $tf;
            }
        }

        $list = [];
        foreach ($page_files as $name => $fPath) {
            $list[] = [
                'name'    => $name,
                'title'   => str_replace('_', ' ', $name),
                'content' => @file_get_contents($fPath) ?: ''
            ];
        }
        api_out(true, 'Halaman statis dimuat', $list);
        break;

    case 'page_save':
    case 'admin_page_save':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin']);
        if (strtolower((string) ($_app_stage ?? '')) === 'demo') {
            api_out(false, 'You cannot perform this action in Demo mode', null, 403);
        }

        $name = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) _post('name'));
        if ($name === '') {
            api_out(false, 'Nama halaman tidak valid.', null, 400);
        }
        $root_dir  = !empty($phpnux_root) ? $phpnux_root : dirname(__DIR__, 3);
        $pages_dir = resolve_phpnuxbill_pages_dir($root_dir, $PAGES_PATH ?? 'pages');
        if (!is_dir($pages_dir)) {
            @mkdir($pages_dir, 0755, true);
        }

        if (function_exists('run_hook')) {
            try {
                @run_hook('save_pages');
            } catch (Throwable $e) {
            }
        }

        if (@file_put_contents($pages_dir . DIRECTORY_SEPARATOR . $name . '.html', (string) _post('content')) !== false) {
            write_admin_log($admin, 'Menyimpan halaman statis: ' . $name);
            api_out(true, 'Halaman ' . str_replace('_', ' ', $name) . ' berhasil disimpan.');
        }
        api_out(false, 'Gagal menulis ke folder pages/. Pastikan permission writable.', null, 500);
        break;
}

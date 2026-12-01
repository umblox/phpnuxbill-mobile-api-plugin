<?php
/**
 * PHPNuxBill Mobile API Plugin - Auth, Brute-Force Protection, WebView SSO & Role-Aware Admin Dashboard Module
 * Path: system/plugin/mobile_api_modules/core_auth_dashboard.php
 */

global $config, $_c, $admin, $user, $ui, $UPLOAD_PATH, $CACHE_PATH, $phpnux_root, $api_secret;

if (!function_exists('admin_get_root_url')) {
    function admin_get_root_url()
    {
        $base_url = defined('APP_URL') ? trim((string) APP_URL) : '';
        if ($base_url === '') {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
                || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
            $scheme   = $isHttps ? 'https' : 'http';
            $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $dir      = rtrim(preg_replace('#/system$#i', '', dirname(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''))), '/');
            $base_url = "{$scheme}://{$host}{$dir}";
        }
        return rtrim(preg_replace('#(/system|/index\.php)$#i', '', $base_url), '/');
    }
}

if (!function_exists('admin_resolve_photo_url')) {
    function admin_resolve_photo_url($adm)
    {
        global $UPLOAD_PATH, $phpnux_root;
        $root_dir = !empty($phpnux_root) ? $phpnux_root : dirname(__DIR__, 3);
        $up_dir   = !empty($UPLOAD_PATH) ? trim($UPLOAD_PATH, '/\\') : 'system/uploads';
        $base_url = admin_get_root_url();
        $relPhoto = trim((string) ($adm['photo'] ?? ''));

        if ($relPhoto !== '' && strpos($relPhoto, 'default') === false) {
            $relPhoto = '/' . ltrim(str_replace('\\', '/', $relPhoto), '/');
            $thumbAbs = $root_dir . DIRECTORY_SEPARATOR . $up_dir . str_replace('/', DIRECTORY_SEPARATOR, $relPhoto) . '.thumb.jpg';
            if (is_file($thumbAbs) && filesize($thumbAbs) > 0) {
                $ver = (int) @filemtime($thumbAbs);
                return $base_url . '/' . str_replace('\\', '/', $up_dir) . $relPhoto . '.thumb.jpg' . ($ver > 0 ? ('?v=' . $ver) : '');
            }
            $origAbs = $root_dir . DIRECTORY_SEPARATOR . $up_dir . str_replace('/', DIRECTORY_SEPARATOR, $relPhoto);
            if (is_file($origAbs) && filesize($origAbs) > 0) {
                $ver = (int) @filemtime($origAbs);
                return $base_url . '/' . str_replace('\\', '/', $up_dir) . $relPhoto . ($ver > 0 ? ('?v=' . $ver) : '');
            }
        }

        $defAbs = $root_dir . DIRECTORY_SEPARATOR . $up_dir . DIRECTORY_SEPARATOR . 'admin.default.png';
        if (is_file($defAbs) && filesize($defAbs) > 0) {
            return $base_url . '/' . str_replace('\\', '/', $up_dir) . '/admin.default.png';
        }
        return '';
    }
}

// =============================================================================
// HELPER PROTEKSI BRUTE-FORCE LOGIN ADMIN (FILE-LOCKED CACHE, 0 MIGRASI SQL)
// =============================================================================

if (!function_exists('admin_login_client_ip')) {
    function admin_login_client_ip()
    {
        $candidates = [];
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $part) {
                $candidates[] = trim($part);
            }
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_X_REAL_IP']);
        }
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $candidates[] = trim((string) $_SERVER['REMOTE_ADDR']);
        }

        foreach ($candidates as $ip) {
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        return '0.0.0.0';
    }
}

if (!function_exists('admin_login_rl_dir')) {
    function admin_login_rl_dir()
    {
        global $CACHE_PATH, $phpnux_root;
        $candidates = [];
        if (!empty($CACHE_PATH)) {
            $candidates[] = rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'mobile_api_rl';
        }
        $root_dir     = !empty($phpnux_root) ? rtrim((string) $phpnux_root, '/\\') : dirname(__DIR__, 3);
        $candidates[] = $root_dir . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'mobile_api_rl';
        $candidates[] = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'phpnuxbill_mobile_rl';

        foreach ($candidates as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            if (is_dir($dir) && is_writable($dir)) {
                $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
                if (!is_file($ht)) {
                    @file_put_contents($ht, "Order deny,allow\nDeny from all\n");
                }
                return $dir;
            }
        }
        return '';
    }
}

if (!function_exists('admin_login_rl_path')) {
    function admin_login_rl_path($dir, $prefix, $raw_key)
    {
        return $dir . DIRECTORY_SEPARATOR . $prefix . '_' . hash('sha256', (string) $raw_key) . '.json';
    }
}

if (!function_exists('admin_login_rl_read_state')) {
    function admin_login_rl_read_state($path)
    {
        if (!is_file($path)) {
            return ['count' => 0, 'first_at' => 0, 'locked_until' => 0, 'alert_sent' => false];
        }
        $raw  = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return ['count' => 0, 'first_at' => 0, 'locked_until' => 0, 'alert_sent' => false];
        }
        return [
            'count'        => (int) ($data['count'] ?? 0),
            'first_at'     => (int) ($data['first_at'] ?? 0),
            'locked_until' => (int) ($data['locked_until'] ?? 0),
            'alert_sent'   => !empty($data['alert_sent'])
        ];
    }
}

if (!function_exists('admin_login_rl_check')) {
    function admin_login_rl_check($ip, $username)
    {
        $dir = admin_login_rl_dir();
        if ($dir === '') {
            return ['locked' => false, 'retry_after' => 0, 'scope' => ''];
        }

        $now       = time();
        $user_key  = strtolower(trim((string) $username));
        $user_file = admin_login_rl_path($dir, 'u', $ip . '|' . $user_key);
        $ip_file   = admin_login_rl_path($dir, 'ip', $ip);

        $u_state  = admin_login_rl_read_state($user_file);
        $ip_state = admin_login_rl_read_state($ip_file);

        $u_rem  = max(0, (int) $u_state['locked_until'] - $now);
        $ip_rem = max(0, (int) $ip_state['locked_until'] - $now);

        if ($u_rem > 0 || $ip_rem > 0) {
            return [
                'locked'      => true,
                'retry_after' => max($u_rem, $ip_rem),
                'scope'       => ($ip_rem >= $u_rem) ? 'ip' : 'account'
            ];
        }

        return ['locked' => false, 'retry_after' => 0, 'scope' => ''];
    }
}

if (!function_exists('admin_login_rl_bump_file')) {
    function admin_login_rl_bump_file($path, $max_attempts, $window_sec, $lock_sec)
    {
        $now = time();
        $fp  = @fopen($path, 'c+');
        if (!$fp) {
            return ['count' => 1, 'locked' => false, 'newly_locked' => false, 'retry_after' => 0];
        }

        $res = ['count' => 1, 'locked' => false, 'newly_locked' => false, 'retry_after' => 0];
        if (@flock($fp, LOCK_EX)) {
            $raw   = stream_get_contents($fp);
            $state = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($state)) {
                $state = ['count' => 0, 'first_at' => 0, 'locked_until' => 0, 'alert_sent' => false];
            }

            $locked_until = (int) ($state['locked_until'] ?? 0);
            $first_at     = (int) ($state['first_at'] ?? 0);
            $count        = (int) ($state['count'] ?? 0);
            $alert_sent   = !empty($state['alert_sent']);

            if (($locked_until > 0 && $locked_until <= $now) || ($first_at > 0 && ($now - $first_at) > $window_sec)) {
                $count        = 0;
                $first_at     = 0;
                $locked_until = 0;
                $alert_sent   = false;
            }

            if ($first_at === 0) {
                $first_at = $now;
            }
            $count++;

            $newly_locked = false;
            if ($count >= $max_attempts) {
                if ($locked_until <= $now) {
                    $locked_until = $now + $lock_sec;
                }
                if (!$alert_sent) {
                    $newly_locked = true;
                    $alert_sent   = true;
                }
            }

            $new_state = [
                'count'        => $count,
                'first_at'     => $first_at,
                'locked_until' => $locked_until,
                'alert_sent'   => $alert_sent
            ];

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($new_state));
            fflush($fp);
            @flock($fp, LOCK_UN);

            $retry_after = max(0, $locked_until - $now);
            $res         = [
                'count'        => $count,
                'locked'       => ($retry_after > 0),
                'newly_locked' => $newly_locked,
                'retry_after'  => $retry_after
            ];
        }
        fclose($fp);
        return $res;
    }
}

if (!function_exists('admin_login_rl_record_failure')) {
    function admin_login_rl_record_failure($ip, $username, $max_user_attempts = 5, $max_ip_attempts = 10, $window_sec = 900, $lock_sec = 900)
    {
        $dir = admin_login_rl_dir();
        if ($dir === '') {
            return [
                'locked'             => false,
                'newly_locked'       => false,
                'retry_after'        => 0,
                'remaining_attempts' => $max_user_attempts,
                'count'              => 1,
                'is_ip_wide'         => false
            ];
        }

        $user_key  = strtolower(trim((string) $username));
        $user_file = admin_login_rl_path($dir, 'u', $ip . '|' . $user_key);
        $ip_file   = admin_login_rl_path($dir, 'ip', $ip);

        $u_res  = admin_login_rl_bump_file($user_file, $max_user_attempts, $window_sec, $lock_sec);
        $ip_res = admin_login_rl_bump_file($ip_file, $max_ip_attempts, $window_sec, $lock_sec);

        if (mt_rand(1, 50) === 1) {
            $cutoff = time() - 7200;
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
                if ((int) @filemtime($f) < $cutoff) {
                    @unlink($f);
                }
            }
        }

        $is_locked    = $u_res['locked'] || $ip_res['locked'];
        $newly_locked = $u_res['newly_locked'] || $ip_res['newly_locked'];
        $retry_after  = max((int) $u_res['retry_after'], (int) $ip_res['retry_after']);
        $remaining    = max(0, min($max_user_attempts - (int) $u_res['count'], $max_ip_attempts - (int) $ip_res['count']));

        return [
            'locked'             => $is_locked,
            'newly_locked'       => $newly_locked,
            'retry_after'        => $retry_after,
            'remaining_attempts' => $remaining,
            'count'              => $ip_res['locked'] ? (int) $ip_res['count'] : (int) $u_res['count'],
            'is_ip_wide'         => (bool) $ip_res['locked']
        ];
    }
}

if (!function_exists('admin_login_rl_clear')) {
    function admin_login_rl_clear($ip, $username)
    {
        $dir = admin_login_rl_dir();
        if ($dir === '') {
            return;
        }
        $user_key  = strtolower(trim((string) $username));
        $user_file = admin_login_rl_path($dir, 'u', $ip . '|' . $user_key);
        if (is_file($user_file)) {
            @unlink($user_file);
        }
        $ip_file  = admin_login_rl_path($dir, 'ip', $ip);
        $ip_state = admin_login_rl_read_state($ip_file);
        if (is_file($ip_file) && (int) $ip_state['locked_until'] <= time()) {
            @unlink($ip_file);
        }
    }
}

if (!function_exists('admin_login_write_security_log')) {
    function admin_login_write_security_log($admin_row, $ip, $description)
    {
        try {
            $d              = ORM::for_table('tbl_logs')->create();
            $d->date        = date('Y-m-d H:i:s');
            $d->type        = is_array($admin_row) && !empty($admin_row['user_type']) ? (string) $admin_row['user_type'] : 'Security';
            $d->description = (string) $description;
            $d->userid      = is_array($admin_row) && !empty($admin_row['id']) ? (int) $admin_row['id'] : 0;
            $d->ip          = (string) $ip;
            $d->save();
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('admin_login_notify_telegram_lock')) {
    function admin_login_notify_telegram_lock($config, $username, $ip, $fail_count, $lock_minutes, $is_ip_wide)
    {
        if (empty($config['telegram_bot']) || empty($config['telegram_target_id'])) {
            return;
        }
        if (!class_exists('Message') || !method_exists('Message', 'sendTelegram')) {
            return;
        }
        $comp  = !empty($config['CompanyName']) ? $config['CompanyName'] : 'PHPNuxBill';
        $scope = $is_ip_wide ? 'Blokir IP (Multi-Username)' : 'Blokir IP + Username';
        $msg   = "⚠️ *PERINGATAN KEAMANAN LOGIN ADMIN*\n"
            . "Server: {$comp}\n"
            . "Username dicoba: `{$username}`\n"
            . "IP Pengirim: `{$ip}`\n"
            . "Gagal berturut-turut: {$fail_count}x\n"
            . "Tindakan: {$scope} selama {$lock_minutes} menit\n"
            . "Waktu: " . date('Y-m-d H:i:s');
        try {
            @Message::sendTelegram($msg);
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('admin_login_is_en')) {
    function admin_login_is_en()
    {
        return strtolower(trim((string) ($_SERVER['HTTP_X_APP_LANG'] ?? 'id'))) === 'en';
    }
}

switch ($action) {

    // =========================================================================
    // 1. AUTH ADMIN & CUSTOMER (Sesuai system/controllers/admin.php & login.php)
    // =========================================================================
    case 'auth':
    case 'admin_login':
    case 'customer_login':
        $role     = strtolower(trim((string) (_post('role') ?: ($action === 'customer_login' ? 'customer' : 'admin'))));
        $username = trim((string) _post('username'));
        $password = (string) _post('password');

        if ($role === 'customer') {
            enforce_customer_maintenance_gate(true);
        }

        if ($username === '' || $password === '') {
            api_out(false, class_exists('Lang') ? Lang::T('Invalid Username or Password') : 'Username dan Password wajib diisi.', null, 400);
        }

        $comp_name = !empty($config['CompanyName']) ? $config['CompanyName'] : 'PHPNuxBill';
        $curr_code = !empty($config['currency_code']) ? $config['currency_code'] : 'Rp.';
        $logo_url  = function_exists('get_server_logo_url') ? get_server_logo_url() : '';

        if ($role === 'customer') {
            if (function_exists('run_hook')) {
                try {
                    @run_hook('customer_login');
                } catch (Throwable $e) {
                }
            }
            $cust = ORM::for_table('tbl_customers')->where('username', $username)->find_one();
            if (!$cust || !check_user_password($password, $cust['password'])) {
                api_out(false, 'Username atau Password Pelanggan salah.', null, 401);
            }
            if (!empty($cust['status']) && $cust['status'] !== 'Active') {
                api_out(false, 'Status akun Anda: ' . $cust['status'], null, 403);
            }
            $_SESSION['uid']  = $cust['id'];
            $cust->last_login = date('Y-m-d H:i:s');
            $cust->save();
            $token    = create_native_token('c', $cust['id'], $api_secret);
            $cust_arr = $cust->as_array();
            unset($cust_arr['password']);
            api_out(true, 'Login Pelanggan berhasil', [
                'token'         => $token,
                'company_name'  => $comp_name,
                'currency_code' => $curr_code,
                'logo_url'      => $logo_url,
                'customer'      => $cust_arr,
                'company'       => [
                    'name'            => $comp_name,
                    'currency'        => $curr_code,
                    'logo_url'        => $logo_url,
                    'phone'           => $config['phone'] ?? '',
                    'address'         => $config['address'] ?? '',
                    'payment_gateway' => $config['payment_gateway'] ?? 'viaqris'
                ]
            ]);
        }

        // Proteksi Brute-Force Login Admin (5x gagal per IP+Username atau 10x gagal per IP -> blokir 15 menit HTTP 429)
        $client_ip = admin_login_client_ip();
        $is_en     = admin_login_is_en();
        $rl_check  = admin_login_rl_check($client_ip, $username);
        if (!empty($rl_check['locked'])) {
            $retry_sec = max(1, (int) $rl_check['retry_after']);
            $retry_min = (int) ceil($retry_sec / 60);
            if (!headers_sent()) {
                header('Retry-After: ' . $retry_sec);
            }
            $lock_msg = $is_en
                ? "Too many failed admin login attempts. Please try again in {$retry_min} minute(s)."
                : "Terlalu banyak percobaan login Admin gagal. Silakan coba lagi dalam {$retry_min} menit.";
            api_out(false, $lock_msg, [
                'locked'      => true,
                'retry_after' => $retry_sec
            ], 429);
        }

        if (function_exists('run_hook')) {
            try {
                @run_hook('admin_login');
            } catch (Throwable $e) {
            }
        }
        $admin = ORM::for_table('tbl_users')->where('username', $username)->find_one();
        if (!$admin || !check_user_password($password, $admin['password'])) {
            $adm_arr_log = $admin ? $admin->as_array() : null;
            if ($admin) {
                write_admin_log($adm_arr_log, $username . ' ' . (class_exists('Lang') ? Lang::T('Failed Login') : 'Failed Login'));
            } else {
                admin_login_write_security_log(null, $client_ip, "[Mobile API] Failed Admin Login (unknown user): {$username}");
            }

            $rl_fail = admin_login_rl_record_failure($client_ip, $username, 5, 10, 900, 900);
            if (!empty($rl_fail['locked'])) {
                $retry_sec = max(1, (int) $rl_fail['retry_after']);
                $retry_min = (int) ceil($retry_sec / 60);
                if (!empty($rl_fail['newly_locked'])) {
                    $scope_txt = !empty($rl_fail['is_ip_wide']) ? 'IP-wide' : 'IP+Username';
                    admin_login_write_security_log(
                        $adm_arr_log,
                        $client_ip,
                        "[Mobile API] Admin Login diblokir {$retry_min} menit ({$scope_txt}, {$rl_fail['count']}x gagal): {$username}"
                    );
                    admin_login_notify_telegram_lock($config, $username, $client_ip, (int) $rl_fail['count'], $retry_min, !empty($rl_fail['is_ip_wide']));
                }
                if (!headers_sent()) {
                    header('Retry-After: ' . $retry_sec);
                }
                $lock_msg = $is_en
                    ? "Too many failed admin login attempts. Login is temporarily locked for {$retry_min} minute(s)."
                    : "Terlalu banyak percobaan login Admin gagal. Akses login dikunci sementara selama {$retry_min} menit.";
                api_out(false, $lock_msg, [
                    'locked'      => true,
                    'retry_after' => $retry_sec
                ], 429);
            }

            $base_err  = $is_en
                ? 'Invalid Admin Username or Password.'
                : 'Username atau Password Admin salah.';
            $remaining = (int) ($rl_fail['remaining_attempts'] ?? 0);
            if ($remaining > 0 && $remaining <= 2) {
                $base_err .= $is_en
                    ? " ({$remaining} attempt(s) remaining before temporary lock)"
                    : " (Sisa {$remaining} percobaan sebelum dikunci sementara)";
            }
            api_out(false, $base_err, ['remaining_attempts' => $remaining], 401);
        }
        if (!empty($admin['status']) && $admin['status'] !== 'Active') {
            api_out(false, 'Akun Admin sedang dinonaktifkan (' . $admin['status'] . ').', null, 403);
        }

        admin_login_rl_clear($client_ip, $username);

        $_SESSION['aid']   = $admin['id'];
        $admin->last_login = date('Y-m-d H:i:s');
        $admin->save();
        write_admin_log($admin->as_array(), $username . ' ' . (class_exists('Lang') ? Lang::T('Login Successful') : 'Login Successful'));
        $token                = create_native_token('a', $admin['id'], $api_secret);
        $adm_arr              = $admin->as_array();
        $adm_arr['photo_url'] = admin_resolve_photo_url($adm_arr);
        unset($adm_arr['password']);

        api_out(true, 'Selamat datang, ' . ($admin['fullname'] ?: $admin['username']), [
            'token'         => $token,
            'company_name'  => $comp_name,
            'currency_code' => $curr_code,
            'logo_url'      => $logo_url,
            'admin'         => $adm_arr,
            'company'       => [
                'name'     => $comp_name,
                'currency' => $curr_code,
                'logo_url' => $logo_url,
                'phone'    => $config['phone'] ?? '',
                'address'  => $config['address'] ?? ''
            ]
        ]);
        break;

    // =========================================================================
    // 2. SSO WEBVIEW IN-APP (ADMIN & CUSTOMER)
    // =========================================================================
    case 'webview_sso':
    case 'admin_webview_sso':
        $GLOBALS['MOBILE_API_OUTPUT_SENT'] = true;
        $token  = get_req_token();
        $target = trim((string) (_req('redirect') ?: (_req('target') ?: 'dashboard')));
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_start();
        }
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @setcookie(session_name(), session_id(), 0, '/');
        }
        if (strpos($token, 'c.') === 0) {
            $cust            = require_customer_session($api_secret);
            $_SESSION['uid'] = $cust['id'];
            if (class_exists('User') && method_exists('User', 'setCookie')) {
                try {
                    @User::setCookie($cust['id']);
                } catch (Throwable $e) {
                }
            }
            if ($target === 'dashboard') {
                $target = 'home';
            }
        } else {
            $adm             = require_admin_session($api_secret);
            $_SESSION['aid'] = $adm['id'];
            if (class_exists('Admin') && method_exists('Admin', 'setCookie')) {
                try {
                    @Admin::setCookie($adm['id']);
                } catch (Throwable $e) {
                }
            }
        }
        $clean_root_url = admin_get_root_url();
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Location: ' . $clean_root_url . '/?_route=' . ltrim($target, '/'));
        exit();

    // =========================================================================
    // 3. DASBOR ADMIN (ROLE-AWARE: SUPERADMIN, ADMIN, REPORT, AGENT, SALES)
    // =========================================================================
    case 'admin_dashboard':
    case 'dashboard_extras':
        $admin       = require_admin_session($api_secret);
        $user_type   = (string) ($admin['user_type'] ?: 'Admin');
        $is_full     = in_array($user_type, ['SuperAdmin', 'Admin'], true);
        $can_finance = in_array($user_type, ['SuperAdmin', 'Admin', 'Report'], true);
        $is_agent    = ($user_type === 'Agent');
        $is_sales    = ($user_type === 'Sales');

        $today       = date('Y-m-d');
        $reset_day   = max(1, min(28, (int) ($config['reset_day'] ?? 1)));
        $start_month = ((int) date('d') >= $reset_day)
            ? date('Y-m-') . str_pad((string) $reset_day, 2, '0', STR_PAD_LEFT)
            : date('Y-m-', strtotime('-1 month')) . str_pad((string) $reset_day, 2, '0', STR_PAD_LEFT);
        $yr     = date('Y');
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        $scoped_staff_ids = [];
        if ($is_agent) {
            $scoped_staff_ids[] = (int) $admin['id'];
            foreach (ORM::for_table('tbl_users')->select('id')->where('root', $admin['id'])->find_array() as $s) {
                $scoped_staff_ids[] = (int) $s['id'];
            }
        } elseif ($is_sales) {
            $scoped_staff_ids[] = (int) $admin['id'];
        }

        // 1. Pendapatan
        $q_today = ORM::for_table('tbl_transactions')
            ->where('recharged_on', $today)
            ->where_not_equal('method', 'Customer - Balance')
            ->where_not_like('method', 'Recharge Balance%');
        $q_month = ORM::for_table('tbl_transactions')
            ->where_gte('recharged_on', $start_month)
            ->where_lte('recharged_on', $today)
            ->where_not_equal('method', 'Customer - Balance')
            ->where_not_like('method', 'Recharge Balance%');

        if (!empty($scoped_staff_ids)) {
            $q_today->where_in('admin_id', $scoped_staff_ids);
            $q_month->where_in('admin_id', $scoped_staff_ids);
        }

        $income_today = (float) ($q_today->sum('price') ?: 0);
        $income_month = (float) ($q_month->sum('price') ?: 0);

        $u_act = (int) ORM::for_table('tbl_user_recharges')->where('status', 'on')->count();
        $u_exp = (int) ORM::for_table('tbl_user_recharges')->where('status', 'off')->count();
        $c_all = (int) ORM::for_table('tbl_customers')->count();
        $cb    = $can_finance ? (float) (ORM::for_table('tbl_customers')->sum('balance') ?: 0) : 0.0;

        // 2. Rincian Pelanggan Aktif berdasarkan tipe layanan
        $active_hotspot = 0;
        $active_pppoe   = 0;
        $active_vpn     = 0;
        try {
            $db = ORM::get_db();
            foreach ($db->query("SELECT UPPER(type) AS t, COUNT(*) AS cnt FROM tbl_user_recharges WHERE status = 'on' GROUP BY UPPER(type)")->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $tp = (string) ($ar['t'] ?? '');
                if ($tp === 'HOTSPOT') {
                    $active_hotspot = (int) $ar['cnt'];
                } elseif ($tp === 'PPPOE') {
                    $active_pppoe = (int) $ar['cnt'];
                } elseif ($tp === 'VPN') {
                    $active_vpn = (int) $ar['cnt'];
                }
            }
        } catch (Throwable $e) {
        }

        // 3. Grafik 12 Bulan
        $reg_map   = array_fill(1, 12, 0);
        $sales_map = array_fill(1, 12, 0.0);
        try {
            $db     = ORM::get_db();
            $st_reg = $db->prepare("SELECT MONTH(created_at) AS m, COUNT(*) AS cnt FROM tbl_customers WHERE YEAR(created_at) = ? GROUP BY MONTH(created_at)");
            $st_reg->execute([$yr]);
            foreach ($st_reg->fetchAll(PDO::FETCH_ASSOC) as $rm) {
                $m_idx = (int) $rm['m'];
                if ($m_idx >= 1 && $m_idx <= 12) {
                    $reg_map[$m_idx] = (int) $rm['cnt'];
                }
            }

            if ($can_finance) {
                $st_sls = $db->prepare("SELECT MONTH(recharged_on) AS m, SUM(price) AS total FROM tbl_transactions WHERE YEAR(recharged_on) = ? AND method != 'Customer - Balance' AND method NOT LIKE 'Recharge Balance%' GROUP BY MONTH(recharged_on)");
                $st_sls->execute([$yr]);
            } else {
                $placeholders = implode(',', array_fill(0, count($scoped_staff_ids), '?'));
                $st_sls       = $db->prepare("SELECT MONTH(recharged_on) AS m, SUM(price) AS total FROM tbl_transactions WHERE YEAR(recharged_on) = ? AND admin_id IN ({$placeholders}) AND method != 'Customer - Balance' AND method NOT LIKE 'Recharge Balance%' GROUP BY MONTH(recharged_on)");
                $st_sls->execute(array_merge([$yr], $scoped_staff_ids));
            }
            foreach ($st_sls->fetchAll(PDO::FETCH_ASSOC) as $sm) {
                $m_idx = (int) $sm['m'];
                if ($m_idx >= 1 && $m_idx <= 12) {
                    $sales_map[$m_idx] = (float) $sm['total'];
                }
            }
        } catch (Throwable $e) {
        }

        $reg   = [];
        $sales = [];
        for ($m = 1; $m <= 12; $m++) {
            $reg[]   = ['month' => $months[$m - 1], 'count' => $reg_map[$m]];
            $sales[] = ['month' => $months[$m - 1], 'total' => $sales_map[$m]];
        }

        // 4. Stok Voucher & Pelanggan Aktif per Paket
        $v_unused_map = [];
        $v_used_map   = [];
        $ur_act_map   = [];
        try {
            $db = ORM::get_db();
            if (!empty($scoped_staff_ids)) {
                $ph  = implode(',', array_fill(0, count($scoped_staff_ids), '?'));
                $stv = $db->prepare("SELECT id_plan, status, COUNT(*) AS cnt FROM tbl_voucher WHERE generated_by IN ({$ph}) GROUP BY id_plan, status");
                $stv->execute($scoped_staff_ids);
                $v_rows = $stv->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $v_rows = $db->query("SELECT id_plan, status, COUNT(*) AS cnt FROM tbl_voucher GROUP BY id_plan, status")->fetchAll(PDO::FETCH_ASSOC);
            }
            foreach ($v_rows as $vr) {
                if ((int) $vr['status'] === 0) {
                    $v_unused_map[(int) $vr['id_plan']] = (int) $vr['cnt'];
                } else {
                    $v_used_map[(int) $vr['id_plan']] = (int) $vr['cnt'];
                }
            }
            foreach ($db->query("SELECT plan_id, COUNT(*) AS cnt FROM tbl_user_recharges WHERE status = 'on' GROUP BY plan_id")->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $ur_act_map[(int) $ur['plan_id']] = (int) $ur['cnt'];
            }
        } catch (Throwable $e) {
        }

        $stocks = [];
        foreach (ORM::for_table('tbl_plans')->where('enabled', 1)->find_array() as $p) {
            if (strtoupper(trim((string) $p['type'])) === 'BALANCE') {
                continue;
            }
            $pid      = (int) $p['id'];
            $stocks[] = [
                'plan_id'      => $pid,
                'name_plan'    => $p['name_plan'],
                'type'         => $p['type'],
                'unused'       => $v_unused_map[$pid] ?? 0,
                'used'         => $v_used_map[$pid] ?? 0,
                'active_users' => $ur_act_map[$pid] ?? 0
            ];
        }

        // 5. Antrean Payment Gateway Tertunda
        $unpaid_cnt = 0;
        if ($is_full) {
            $pending_pgs = ORM::for_table('tbl_payment_gateway')->where('status', 1)->order_by_desc('id')->limit(30)->find_many();
            foreach ($pending_pgs as $p_trx) {
                check_and_expire_trx($p_trx);
            }
            $unpaid_cnt = (int) ORM::for_table('tbl_payment_gateway')->where('status', 1)->count();
        }

        // 6. Log Aktivitas Terbaru
        $recent_logs = [];
        if ($is_full) {
            try {
                foreach (ORM::for_table('tbl_logs')->order_by_desc('id')->limit(8)->find_array() as $lg) {
                    $recent_logs[] = [
                        'id'          => (int) $lg['id'],
                        'date'        => (string) ($lg['date'] ?? ''),
                        'type'        => (string) ($lg['type'] ?? ''),
                        'description' => trim(strip_tags((string) ($lg['description'] ?? ''))),
                        'ip'          => (string) ($lg['ip'] ?? '')
                    ];
                }
            } catch (Throwable $e) {
            }
        }

        // 7. Daftar Widget Aktif Web per Role (tbl_widgets)
        $enabled_widgets = [];
        try {
            $w_role = $is_full ? 'Admin' : $user_type;
            $w_rows = ORM::for_table('tbl_widgets')
                ->where('enabled', 1)
                ->where('user', $w_role)
                ->order_by_asc('orders')
                ->find_array();
            foreach ($w_rows as $wr) {
                if (!empty($wr['widget'])) {
                    $enabled_widgets[] = (string) $wr['widget'];
                }
            }
        } catch (Throwable $e) {
        }

        $comp_name = !empty($config['CompanyName']) ? $config['CompanyName'] : 'PHPNuxBill';
        $curr_code = !empty($config['currency_code']) ? $config['currency_code'] : 'Rp.';

        api_out(true, 'Dashboard berhasil dimuat', [
            'company_name'  => $comp_name,
            'currency_code' => $curr_code,
            'admin'         => [
                'id'        => (int) $admin['id'],
                'username'  => (string) $admin['username'],
                'fullname'  => (string) ($admin['fullname'] ?: $admin['username']),
                'user_type' => $user_type,
                'photo_url' => admin_resolve_photo_url($admin)
            ],
            'feature_flags' => [
                'enable_balance'          => ($config['enable_balance'] ?? 'yes') === 'yes',
                'disable_voucher'         => ($config['disable_voucher'] ?? 'no') === 'yes',
                'enable_coupons'          => ($config['enable_coupons'] ?? 'no') === 'yes',
                'radius_enable'           => !empty($config['radius_enable']) && $config['radius_enable'] !== 'no' && $config['radius_enable'] !== '0',
                'maintenance_mode'        => is_maintenance_mode_active($config),
                'maintenance_mode_logout' => is_maintenance_force_logout($config),
                'maintenance_date'        => trim((string) ($config['maintenance_date'] ?? ''))
            ],
            'enabled_widgets' => $enabled_widgets,
            'company'         => [
                'name'        => $comp_name,
                'currency'    => $curr_code,
                'date_Period' => date('d M Y', strtotime($start_month)) . ' — ' . date('d M Y')
            ],
            'cards' => [
                'income_today'           => $income_today,
                'income_month'           => $income_month,
                'active_users'           => $u_act,
                'expired_users'          => $u_exp,
                'active_expired_label'   => $u_act . '/' . $u_exp,
                'total_customers'        => $c_all,
                'total_customer_balance' => $cb,
                'unpaid_qris_count'      => $unpaid_cnt
            ],
            'active_breakdown' => [
                'hotspot' => $active_hotspot,
                'pppoe'   => $active_pppoe,
                'vpn'     => $active_vpn
            ],
            'charts' => [
                'monthly_registered' => $reg,
                'monthly_sales'      => $sales
            ],
            'unpaid_qris_count'  => $unpaid_cnt,
            'monthly_registered' => $reg,
            'monthly_sales'      => $sales,
            'stocks'             => $stocks,
            'expiring_users'     => ORM::for_table('tbl_user_recharges')
                ->where_lte('expiration', date('Y-m-d', strtotime('+2 days')))
                ->order_by_desc('expiration')
                ->limit(15)
                ->find_array(),
            'recent_logs' => $recent_logs
        ]);
        break;

    // =========================================================================
    // 4. LIGHTWEIGHT PULSE CHECK BERANDA ADMIN (DETEKSI TRANSAKSI LINTAS DEVICE)
    // =========================================================================
    case 'admin_dashboard_pulse':
        $admin       = require_admin_session($api_secret);
        $user_type   = (string) ($admin['user_type'] ?: 'Admin');
        $is_full     = in_array($user_type, ['SuperAdmin', 'Admin'], true);
        $can_finance = in_array($user_type, ['SuperAdmin', 'Admin', 'Report'], true);
        $is_agent    = ($user_type === 'Agent');
        $is_sales    = ($user_type === 'Sales');
        $today       = date('Y-m-d');

        $scoped_staff_ids = [];
        if ($is_agent) {
            $scoped_staff_ids[] = (int) $admin['id'];
            foreach (ORM::for_table('tbl_users')->select('id')->where('root', $admin['id'])->find_array() as $s) {
                $scoped_staff_ids[] = (int) $s['id'];
            }
        } elseif ($is_sales) {
            $scoped_staff_ids[] = (int) $admin['id'];
        }

        $tx_sig = '0:0:0';
        $ur_sig = '0:0:0:0::';
        $cu_sig = '0:0:0';
        $pg_sig = '0:0';
        $vc_sig = '0:0';
        $lg_sig = '0';

        try {
            $db = ORM::get_db();

            // 1. Transaksi terbaru (mendeteksi recharge/deposit dari Web, APK Pelanggan, maupun Admin lain)
            if (!empty($scoped_staff_ids)) {
                $ph   = implode(',', array_fill(0, count($scoped_staff_ids), '?'));
                $stTx = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(CASE WHEN recharged_on = ? AND method != 'Customer - Balance' AND method NOT LIKE 'Recharge Balance%' THEN price ELSE 0 END), 0) AS today_sum FROM tbl_transactions WHERE admin_id IN ({$ph})");
                $stTx->execute(array_merge([$today], $scoped_staff_ids));
            } else {
                $stTx = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(CASE WHEN recharged_on = ? AND method != 'Customer - Balance' AND method NOT LIKE 'Recharge Balance%' THEN price ELSE 0 END), 0) AS today_sum FROM tbl_transactions");
                $stTx->execute([$today]);
            }
            $rTx    = $stTx->fetch(PDO::FETCH_ASSOC) ?: [];
            $tx_sig = (int) ($rTx['cnt'] ?? 0) . ':' . (int) ($rTx['max_id'] ?? 0) . ':' . round((float) ($rTx['today_sum'] ?? 0), 2);

            // 2. Layanan aktif / expired (mendeteksi perubahan status, perpanjangan, atau hapus layanan)
            $rUr    = $db->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN status = 'on' THEN 1 ELSE 0 END), 0) AS on_cnt, COALESCE(SUM(CASE WHEN status = 'off' THEN 1 ELSE 0 END), 0) AS off_cnt, COALESCE(MAX(id), 0) AS max_id, COALESCE(MAX(CONCAT(recharged_on, ' ', recharged_time)), '') AS last_rech, COALESCE(MAX(expiration), '') AS max_exp FROM tbl_user_recharges")->fetch(PDO::FETCH_ASSOC) ?: [];
            $ur_sig = (int) ($rUr['cnt'] ?? 0) . ':' . (int) ($rUr['on_cnt'] ?? 0) . ':' . (int) ($rUr['off_cnt'] ?? 0) . ':' . (int) ($rUr['max_id'] ?? 0) . ':' . (string) ($rUr['last_rech'] ?? '') . ':' . (string) ($rUr['max_exp'] ?? '');

            // 3. Pelanggan & total saldo
            $rCu    = $db->query("SELECT COUNT(*) AS cnt, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(balance), 0) AS sum_bal FROM tbl_customers")->fetch(PDO::FETCH_ASSOC) ?: [];
            $cu_sig = (int) ($rCu['cnt'] ?? 0) . ':' . (int) ($rCu['max_id'] ?? 0) . ':' . ($can_finance ? round((float) ($rCu['sum_bal'] ?? 0), 2) : '0');

            // 4. Stok voucher
            if (!empty($scoped_staff_ids)) {
                $ph   = implode(',', array_fill(0, count($scoped_staff_ids), '?'));
                $stVc = $db->prepare("SELECT COALESCE(SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END), 0) AS unused_cnt, COALESCE(MAX(id), 0) AS max_id FROM tbl_voucher WHERE generated_by IN ({$ph})");
                $stVc->execute($scoped_staff_ids);
                $rVc = $stVc->fetch(PDO::FETCH_ASSOC) ?: [];
            } else {
                $rVc = $db->query("SELECT COALESCE(SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END), 0) AS unused_cnt, COALESCE(MAX(id), 0) AS max_id FROM tbl_voucher")->fetch(PDO::FETCH_ASSOC) ?: [];
            }
            $vc_sig = (int) ($rVc['unused_cnt'] ?? 0) . ':' . (int) ($rVc['max_id'] ?? 0);

            // 5. Antrean Payment Gateway & Log terbaru (khusus SuperAdmin/Admin)
            if ($is_full) {
                $rPg    = $db->query("SELECT COUNT(*) AS unpaid_cnt, COALESCE(MAX(id), 0) AS max_id FROM tbl_payment_gateway WHERE status = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
                $pg_sig = (int) ($rPg['unpaid_cnt'] ?? 0) . ':' . (int) ($rPg['max_id'] ?? 0);

                $rLg    = $db->query("SELECT COALESCE(MAX(id), 0) AS max_id FROM tbl_logs")->fetch(PDO::FETCH_ASSOC) ?: [];
                $lg_sig = (string) (int) ($rLg['max_id'] ?? 0);
            }
        } catch (Throwable $e) {
        }

        $cfg_sig = (is_maintenance_mode_active($config) ? '1' : '0')
            . ':' . (is_maintenance_force_logout($config) ? '1' : '0')
            . ':' . trim((string) ($config['CompanyName'] ?? ''))
            . ':' . trim((string) ($config['currency_code'] ?? ''))
            . ':' . $today;

        $signature = sha1($user_type . '|' . $tx_sig . '|' . $ur_sig . '|' . $cu_sig . '|' . $vc_sig . '|' . $pg_sig . '|' . $lg_sig . '|' . $cfg_sig);

        api_out(true, 'OK', [
            'signature'   => $signature,
            'server_time' => time()
        ]);
        break;
}

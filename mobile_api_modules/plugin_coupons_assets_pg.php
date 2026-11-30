<?php

/**
 * PHPNuxBill Mobile API Plugin - Map, Coupons, Asset Manager & Payment Gateway Audit Module
 * Path: system/plugin/mobile_api_modules/plugin_coupons_assets_pg.php
 **/

global $config, $_c, $admin, $ui, $UPLOAD_PATH, $DEVICE_PATH, $PAYMENTGATEWAY_PATH, $phpnux_root, $_app_stage, $api_secret;

if (!function_exists('get_valid_payment_gateway_names')) {
    function get_valid_payment_gateway_names($pg_dir, $config)
    {
        $known = [
            'viaqris'  => true,
            'tripay'   => true,
            'duitku'   => true,
            'xendit'   => true,
            'paypal'   => true,
            'midtrans' => true,
            'ipaymu'   => true,
            'tokopay'  => true,
            'flip'     => true,
            'moota'    => true,
            'oy'       => true,
            'doku'     => true,
            'faspay'   => true,
            'nicepay'  => true,
            'stripe'   => true
        ];
        $root_dir  = !empty($GLOBALS['phpnux_root']) ? $GLOBALS['phpnux_root'] : dirname(__DIR__, 3);
        $scan_dirs = [
            rtrim($pg_dir, '/\\'),
            $root_dir . DIRECTORY_SEPARATOR . ltrim(rtrim($pg_dir, '/\\'), '/\\')
        ];
        foreach ($scan_dirs as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $f) {
                    $base = strtolower(basename($f, '.php'));
                    if ($base !== '' && $base !== 'index') {
                        $known[$base] = true;
                    }
                }
            }
        }
        $cfg_pgs = array_filter(array_map('trim', explode(',', strtolower((string) ($config['payment_gateway'] ?? '')))));
        foreach ($cfg_pgs as $g) {
            if ($g !== '' && $g !== 'none') {
                $known[$g] = true;
            }
        }
        return $known;
    }
}

if (!function_exists('get_table_columns_map')) {
    function get_table_columns_map($table)
    {
        $cols = [];
        try {
            $db = ORM::get_db();
            foreach ($db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[strtolower($c['Field'])] = true;
            }
        } catch (Throwable $e) {
        }
        return $cols;
    }
}

if (!function_exists('resolve_asset_manager_fks')) {
    /**
     * Resolusi atau buat otomatis Category, Brand, dan Model agar kompatibel 100%
     * dengan Foreign Key plugin resmi Focuslinks-Tech/PHPNuxBill-Assets-Manager.
     */
    function resolve_asset_manager_fks($cat_id, $cat_name, $brand_id, $brand_name, $model_id, $model_name)
    {
        // 1. Category
        $cid = (int) $cat_id;
        if ($cid <= 0) {
            $cname = trim((string) $cat_name) ?: 'Network Equipment';
            $cat   = ORM::for_table('tbl_asset_categories')->where('name', $cname)->find_one();
            if (!$cat) {
                $cat              = ORM::for_table('tbl_asset_categories')->create();
                $cat->name        = $cname;
                $cat->description = 'Created via Mobile App';
                $cat->status      = 'Active';
                $cat->save();
            }
            $cid = (int) $cat->id();
        }

        // 2. Brand
        $bid = (int) $brand_id;
        if ($bid <= 0) {
            $bname = trim((string) $brand_name) ?: 'Generic';
            $br    = ORM::for_table('tbl_asset_brands')->where('name', $bname)->find_one();
            if (!$br) {
                $br              = ORM::for_table('tbl_asset_brands')->create();
                $br->name        = $bname;
                $br->description = 'Created via Mobile App';
                $br->status      = 'Active';
                $br->save();
            }
            $bid = (int) $br->id();
        }

        // 3. Model (terikat ke brand_id)
        $mid = (int) $model_id;
        if ($mid <= 0) {
            $mname = trim((string) $model_name) ?: 'Standard';
            $md    = ORM::for_table('tbl_asset_models')
                ->where('brand_id', $bid)
                ->where('name', $mname)
                ->find_one();
            if (!$md) {
                $md               = ORM::for_table('tbl_asset_models')->create();
                $md->brand_id     = $bid;
                $md->name         = $mname;
                $md->model_number = '';
                $md->description  = 'Created via Mobile App';
                $md->status       = 'Active';
                $md->save();
            }
            $mid = (int) $md->id();
        }

        return [$cid, $bid, $mid];
    }
}

switch ($action) {
    // =========================================================================
    // 1. DATA PETA KOORDINAT (PELANGGAN, ROUTER & ASET JARINGAN)
    // =========================================================================
    case 'map_all':
    case 'admin_map_data':
        require_admin_session($api_secret);
        ensure_custom_tables();

        $parse_coords = function ($raw) {
            $s = trim((string) $raw);
            if ($s === '') {
                return null;
            }
            $normalize = function ($lat, $lng) {
                if (($lat == 0.0 && $lng == 0.0) || $lat < -90.0 || $lat > 90.0) {
                    return null;
                }
                // Normalisasi longitude hasil geser peta Leaflet (mis. 2270.599 -> 110.599) ke rentang [-180, 180]
                if ($lng < -180.0 || $lng > 180.0) {
                    $lng = fmod(fmod($lng + 180.0, 360.0) + 360.0, 360.0) - 180.0;
                }
                return [$lat, $lng];
            };

            $clean = str_replace([';', '(', ')', '[', ']'], [',', '', '', '', ''], $s);
            if (strpos($clean, ',') !== false) {
                $p = array_values(array_filter(array_map('trim', explode(',', $clean)), 'strlen'));
                if (count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])) {
                    $res = $normalize((float) $p[0], (float) $p[1]);
                    if ($res !== null) {
                        return $res;
                    }
                }
            }
            if (preg_match_all('/-?\d+(?:\.\d+)?/', $s, $m) && count($m[0]) >= 2) {
                return $normalize((float) $m[0][0], (float) $m[0][1]);
            }
            return null;
        };

        $parse_coverage_m = function ($raw) {
            $s = strtolower(trim((string) $raw));
            if ($s === '' || $s === '0') {
                return 0;
            }
            if (preg_match('/(\d+(?:[.,]\d+)?)/', $s, $m)) {
                $num = (float) str_replace(',', '.', $m[1]);
                if (strpos($s, 'km') !== false) {
                    return (int) round($num * 1000.0);
                }
                return (int) round($num);
            }
            return 0;
        };

        $haversine_m = function ($lat1, $lng1, $lat2, $lng2) {
            $r    = 6371000.0;
            $dLat = deg2rad($lat2 - $lat1);
            $dLng = deg2rad($lng2 - $lng1);
            $a    = sin($dLat / 2) * sin($dLat / 2)
                + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
            return (int) round($r * (2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)))));
        };

        // 1. Router Server (membaca koordinat & coverage asli dari tbl_routers)
        $routers               = [];
        $unmapped_router_names = [];
        foreach (ORM::for_table('tbl_routers')->find_array() as $r) {
            $rawCoord = (string) ($r['coordinates'] ?? '');
            $coord    = $parse_coords($rawCoord);
            if (!$coord) {
                $unmapped_router_names[] = (string) ($r['name'] ?: ('Router #' . $r['id']));
                continue;
            }
            $covMeters = $parse_coverage_m($r['coverage'] ?? '0');
            $routers[] = [
                'id'            => (int) $r['id'],
                'name'          => (string) ($r['name'] ?: 'Router'),
                'ip_address'    => (string) ($r['ip_address'] ?: '-'),
                'description'   => str_replace(["\r", "\n"], ' ', (string) ($r['description'] ?: '')),
                'status'        => (string) ($r['status'] ?? 'Online'),
                'enabled'       => (int) ($r['enabled'] ?? 1),
                'coverage'      => max(0, $covMeters),
                'covered_count' => 0,
                'lat'           => $coord[0],
                'lng'           => $coord[1]
            ];
        }

        // 2. Pelanggan + Analisis Jarak & Status Cakupan Radius Router
        $active_map = [];
        foreach (ORM::for_table('tbl_user_recharges')->find_array() as $ur) {
            $cid = (int) $ur['customer_id'];
            if (!isset($active_map[$cid]) || $ur['status'] === 'on') {
                $active_map[$cid] = $ur;
            }
        }

        $customers       = [];
        $covered_total   = 0;
        $uncovered_total = 0;

        foreach (ORM::for_table('tbl_customers')->where_not_equal('coordinates', '')->where_not_null('coordinates')->find_array() as $c) {
            $coord = $parse_coords($c['coordinates'] ?? '');
            if (!$coord) {
                continue;
            }
            $rech = $active_map[(int) $c['id']] ?? null;

            $covered_by_list  = [];
            $nearest_router   = '';
            $nearest_distance = -1;

            foreach ($routers as $rIdx => $rt) {
                $dist = $haversine_m($coord[0], $coord[1], $rt['lat'], $rt['lng']);
                if ($nearest_distance < 0 || $dist < $nearest_distance) {
                    $nearest_distance = $dist;
                    $nearest_router   = $rt['name'];
                }
                if ($rt['coverage'] > 0 && $dist <= $rt['coverage']) {
                    $covered_by_list[] = [
                        'name'     => $rt['name'],
                        'distance' => $dist,
                        'coverage' => $rt['coverage']
                    ];
                    $routers[$rIdx]['covered_count']++;
                }
            }

            usort($covered_by_list, function ($a, $b) {
                return $a['distance'] <=> $b['distance'];
            });

            $is_covered = count($covered_by_list) > 0;
            if ($is_covered) {
                $covered_total++;
            } else {
                $uncovered_total++;
            }

            $covered_labels = array_map(function ($it) {
                return $it['name'] . ' (' . $it['distance'] . ' m / radius ' . $it['coverage'] . ' m)';
            }, $covered_by_list);

            $customers[] = [
                'id'                 => (int) $c['id'],
                'username'           => (string) ($c['username'] ?: '-'),
                'fullname'           => (string) ($c['fullname'] ?: $c['username']),
                'phonenumber'        => (string) ($c['phonenumber'] ?: ''),
                'address'            => str_replace(["\r", "\n"], ' ', (string) ($c['address'] ?: '-')),
                'service_type'       => (string) ($c['service_type'] ?: 'Hotspot'),
                'lat'                => $coord[0],
                'lng'                => $coord[1],
                'plan_status'        => $rech ? (string) $rech['status'] : 'off',
                'plan_name'          => $rech ? (string) $rech['namebp'] : 'Non-Paket',
                'router_name'        => $rech ? (string) ($rech['routers'] ?? '') : '',
                'expiration'         => $rech ? (string) $rech['expiration'] : '-',
                'is_covered'         => $is_covered,
                'covered_by'         => implode(', ', $covered_labels),
                'nearest_router'     => $nearest_router,
                'nearest_distance_m' => $nearest_distance
            ];
        }

        // 3. Titik ODP (tbl_odps bawaan PHPNuxBill)
        $odps = [];
        try {
            foreach (ORM::for_table('tbl_odps')->find_array() as $odp) {
                $coord = $parse_coords($odp['coordinates'] ?? '');
                if (!$coord) {
                    continue;
                }
                $odps[] = [
                    'id'          => (int) $odp['id'],
                    'name'        => (string) ($odp['name'] ?: 'ODP'),
                    'port_amount' => (int) ($odp['port_amount'] ?? 0),
                    'attenuation' => (string) ($odp['attenuation'] ?? '0'),
                    'address'     => str_replace(["\r", "\n"], ' ', (string) ($odp['address'] ?: '-')),
                    'coverage'    => max(0, (int) preg_replace('/[^0-9]/', '', (string) ($odp['coverage'] ?? '0'))),
                    'lat'         => $coord[0],
                    'lng'         => $coord[1]
                ];
            }
        } catch (Throwable $e) {
        }

        // 4. Inventaris Aset Jaringan
        $assets = [];
        try {
            $asset_cols    = get_table_columns_map('tbl_assets');
            $is_focuslinks = isset($asset_cols['category_id']) || isset($asset_cols['latitude']);
            if ($is_focuslinks) {
                $a_rows = ORM::for_table('tbl_assets')
                    ->select('tbl_assets.*')
                    ->select('tbl_asset_categories.name', 'category_name')
                    ->select('tbl_asset_brands.name', 'brand_name')
                    ->select('tbl_asset_models.name', 'model_name')
                    ->select('tbl_customers.fullname', 'assigned_to_name')
                    ->left_outer_join('tbl_asset_categories', ['tbl_assets.category_id', '=', 'tbl_asset_categories.id'])
                    ->left_outer_join('tbl_asset_brands', ['tbl_assets.brand_id', '=', 'tbl_asset_brands.id'])
                    ->left_outer_join('tbl_asset_models', ['tbl_assets.model_id', '=', 'tbl_asset_models.id'])
                    ->left_outer_join('tbl_customers', ['tbl_assets.assigned_to', '=', 'tbl_customers.id'])
                    ->find_array();
            } else {
                $a_rows = ORM::for_table('tbl_assets')->find_array();
            }

            foreach ($a_rows as $a) {
                $coord = null;
                if (isset($a['latitude'], $a['longitude']) && is_numeric($a['latitude']) && is_numeric($a['longitude'])) {
                    $latVal = (float) $a['latitude'];
                    $lngVal = (float) $a['longitude'];
                    if ($latVal != 0.0 || $lngVal != 0.0) {
                        $coord = [$latVal, $lngVal];
                    }
                }
                if (!$coord && !empty($a['coordinates'])) {
                    $coord = $parse_coords($a['coordinates']);
                }
                if (!$coord) {
                    continue;
                }
                $catLabel = (string) ($a['category_name'] ?? ($a['category'] ?? 'Asset'));
                $brLabel  = (string) ($a['brand_name'] ?? ($a['brand'] ?? ''));
                $mdLabel  = (string) ($a['model_name'] ?? '');
                $tagLabel = (string) ($a['asset_tag'] ?? '');
                $assets[] = [
                    'id'          => (int) $a['id'],
                    'asset_tag'   => $tagLabel,
                    'name'        => (string) ($a['name'] ?: 'Asset'),
                    'category'    => $catLabel,
                    'brand'       => $brLabel,
                    'model'       => $mdLabel,
                    'status'      => (string) ($a['status'] ?? 'Active'),
                    'condition'   => (string) ($a['condition_status'] ?? 'Good'),
                    'location'    => str_replace(["\r", "\n"], ' ', (string) ($a['location'] ?? '')),
                    'assigned_to' => (string) ($a['assigned_to_name'] ?? ''),
                    'lat'         => $coord[0],
                    'lng'         => $coord[1]
                ];
            }
        } catch (Throwable $e) {
        }

        api_out(true, 'Data peta berhasil dimuat', [
            'summary' => [
                'routers_count'       => count($routers),
                'customers_count'     => count($customers),
                'covered_customers'   => $covered_total,
                'uncovered_customers' => $uncovered_total,
                'odps_count'          => count($odps),
                'assets_count'        => count($assets),
                'unmapped_routers'    => count($unmapped_router_names)
            ],
            'routers'   => $routers,
            'customers' => $customers,
            'odps'      => $odps,
            'assets'    => $assets
        ]);
        break;

    // =========================================================================
    // 2. MANAJEMEN KUPON PROMO (tbl_coupons — SELARAS phpnuxbill.sql)
    // =========================================================================
    case 'coupons':
    case 'admin_coupons':
        require_admin_session($api_secret, ['SuperAdmin', 'Admin', 'Sales']);
        ensure_custom_tables();

        $search        = trim((string) _req('search'));
        $status_filter = trim((string) _req('status'));
        $q             = ORM::for_table('tbl_coupons')->order_by_desc('id');

        if ($status_filter !== '' && strtolower($status_filter) !== 'all') {
            $q->where('status', strtolower($status_filter));
        }
        if ($search !== '') {
            $s_like = "%$search%";
            $q->where_raw(
                "(code LIKE ? OR type LIKE ? OR description LIKE ? OR status LIKE ?)",
                [$s_like, $s_like, $s_like, $s_like]
            );
        }

        $rows = $q->find_array();
        foreach ($rows as &$r) {
            if (empty($r['end_date']) && !empty($r['expired_date'])) {
                $r['end_date'] = $r['expired_date'];
            }
            if (empty($r['expired_date']) && !empty($r['end_date'])) {
                $r['expired_date'] = $r['end_date'];
            }
            if (empty($r['start_date'])) {
                $r['start_date'] = !empty($r['created_at']) ? substr((string) $r['created_at'], 0, 10) : date('Y-m-d');
            }
        }
        unset($r);

        api_out(true, 'Daftar kupon promo dimuat', $rows);
        break;

    case 'admin_coupon_save':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin', 'Sales']);
        if (strtolower((string) ($_app_stage ?? '')) === 'demo') {
            api_out(false, 'You cannot perform this action in Demo mode', null, 403);
        }
        ensure_custom_tables();

        $id       = (int) _post('id');
        $raw_code = (string) _post('code', '');
        $code     = (class_exists('Text') && method_exists('Text', 'alphanumeric'))
            ? strtoupper(Text::alphanumeric($raw_code))
            : strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw_code));

        $type                = (_post('type') === 'percent') ? 'percent' : 'fixed';
        $value               = (float) _post('value', 0);
        $description         = trim((string) _post('description', 'Promo Diskon Layanan'));
        $max_usage           = max(0, (int) _post('max_usage', 0));
        $min_order_amount    = max(0.0, (float) _post('min_order_amount', 0));
        $max_discount_amount = max(0.0, (float) _post('max_discount_amount', 0));
        $status              = (_post('status') === 'inactive') ? 'inactive' : 'active';
        $raw_start           = trim((string) (_post('start_date') ?: date('Y-m-d')));
        $raw_end             = trim((string) (_post('end_date') ?: _post('expired_date') ?: date('Y-m-d', strtotime('+30 days'))));
        $start_ts            = strtotime($raw_start);
        $end_ts              = strtotime($raw_end);

        if ($code === '') {
            api_out(false, class_exists('Lang') ? Lang::T('Coupon Code is required') : 'Kode kupon wajib diisi.', null, 400);
        }
        if ($value <= 0) {
            api_out(false, class_exists('Lang') ? Lang::T('Coupon Value is required') : 'Nilai potongan kupon harus lebih dari 0.', null, 400);
        }
        if (!$start_ts || !$end_ts) {
            api_out(false, 'Format tanggal mulai / berakhir kupon tidak valid.', null, 400);
        }

        $coupon_cols = get_table_columns_map('tbl_coupons');

        if ($id > 0) {
            $coupon = ORM::for_table('tbl_coupons')->find_one($id);
            if (!$coupon) {
                api_out(false, class_exists('Lang') ? Lang::T('Coupon Not Found') : 'Kupon tidak ditemukan.', null, 404);
            }
            if (strtoupper((string) $coupon['code']) !== $code) {
                $dup = ORM::for_table('tbl_coupons')->where('code', $code)->find_one();
                if ($dup) {
                    api_out(false, class_exists('Lang') ? Lang::T('Coupon Code already exists') : 'Kode kupon sudah digunakan.', null, 400);
                }
            }
        } else {
            $dup = ORM::for_table('tbl_coupons')->where('code', $code)->find_one();
            if ($dup) {
                api_out(false, class_exists('Lang') ? Lang::T('Coupon Code already exists') : 'Kode kupon sudah terdaftar.', null, 400);
            }
            $coupon              = ORM::for_table('tbl_coupons')->create();
            $coupon->usage_count = 0;
            if (empty($coupon_cols) || isset($coupon_cols['created_at'])) {
                $coupon->created_at = date('Y-m-d H:i:s');
            }
        }

        $start_sql = date('Y-m-d', $start_ts);
        $end_sql   = date('Y-m-d', $end_ts);

        $coupon->code                = $code;
        $coupon->type                = $type;
        $coupon->value               = $value;
        $coupon->description         = $description !== '' ? $description : "Diskon Kupon $code";
        $coupon->max_usage           = $max_usage;
        $coupon->min_order_amount    = $min_order_amount;
        $coupon->max_discount_amount = $max_discount_amount > 0 ? $max_discount_amount : $value;
        $coupon->status              = $status;

        // Patuhi skema asli phpnuxbill.sql (start_date & end_date); kolom legacy expired_date hanya ditulis jika benar-benar ada
        if (empty($coupon_cols) || isset($coupon_cols['start_date'])) {
            $coupon->start_date = $start_sql;
        }
        if (empty($coupon_cols) || isset($coupon_cols['end_date'])) {
            $coupon->end_date = $end_sql;
        }
        if (isset($coupon_cols['expired_date'])) {
            $coupon->expired_date = $end_sql;
        }
        if ($id > 0 && (empty($coupon_cols) || isset($coupon_cols['updated_at']))) {
            $coupon->updated_at = date('Y-m-d H:i:s');
        }
        $coupon->save();

        $saved_arr = $coupon->as_array();
        if (empty($saved_arr['expired_date'])) {
            $saved_arr['expired_date'] = $saved_arr['end_date'] ?? $end_sql;
        }

        write_admin_log($admin, ($id > 0 ? 'Mengubah' : 'Menambah') . ' Kupon Promo: ' . $code);
        api_out(
            true,
            class_exists('Lang')
                ? Lang::T($id > 0 ? 'Coupon has been updated successfully' : 'Coupon has been added successfully')
                : ('Kupon ' . $code . ' berhasil disimpan.'),
            $saved_arr
        );
        break;

    case 'admin_coupon_status':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin', 'Sales']);
        if (strtolower((string) ($_app_stage ?? '')) === 'demo') {
            api_out(false, 'You cannot perform this action in Demo mode', null, 403);
        }
        ensure_custom_tables();

        $id          = (int) (_req('id') ?: _req('coupon_id'));
        $status      = (_req('status') === 'inactive') ? 'inactive' : 'active';
        $coupon      = ORM::for_table('tbl_coupons')->find_one($id);
        $coupon_cols = get_table_columns_map('tbl_coupons');
        if (!$coupon) {
            api_out(false, class_exists('Lang') ? Lang::T('Coupon not found.') : 'Kupon tidak ditemukan.', null, 404);
        }
        $coupon->status = $status;
        if (empty($coupon_cols) || isset($coupon_cols['updated_at'])) {
            $coupon->updated_at = date('Y-m-d H:i:s');
        }
        $coupon->save();

        $saved_arr = $coupon->as_array();
        if (empty($saved_arr['expired_date']) && !empty($saved_arr['end_date'])) {
            $saved_arr['expired_date'] = $saved_arr['end_date'];
        }

        write_admin_log($admin, 'Mengubah status kupon ' . $coupon['code'] . ' menjadi ' . $status);
        api_out(true, class_exists('Lang') ? Lang::T('Coupon status updated successfully.') : 'Status kupon berhasil diperbarui.', $saved_arr);
        break;

    case 'admin_coupon_delete':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin', 'Sales']);
        if (strtolower((string) ($_app_stage ?? '')) === 'demo') {
            api_out(false, 'You cannot perform this action in Demo mode', null, 403);
        }
        ensure_custom_tables();

        $id      = (int) _req('id');
        $ids_arr = $_POST['coupon_ids'] ?? ($_POST['couponIds'] ?? null);
        if (is_string($ids_arr)) {
            $ids_arr = json_decode($ids_arr, true);
        }
        if (is_array($ids_arr) && !empty($ids_arr)) {
            $clean_ids = array_map('intval', $ids_arr);
            ORM::for_table('tbl_coupons')->where_in('id', $clean_ids)->delete_many();
            write_admin_log($admin, 'Menghapus ' . count($clean_ids) . ' kupon promo');
            api_out(true, class_exists('Lang') ? Lang::T('Coupons Deleted Successfully.') : (count($clean_ids) . ' Kupon berhasil dihapus.'));
        }
        $c = ORM::for_table('tbl_coupons')->find_one($id);
        if ($c) {
            $c_code = $c['code'];
            $c->delete();
            write_admin_log($admin, 'Menghapus kupon promo: ' . $c_code);
        }
        api_out(true, class_exists('Lang') ? Lang::T('Coupons Deleted Successfully.') : 'Kupon berhasil dihapus.');
        break;

    // =========================================================================
    // 3. MANAJEMEN ASET JARINGAN / INVENTARIS (tbl_assets)
    // =========================================================================
    case 'assets':
    case 'admin_assets':
        require_admin_session($api_secret, ['SuperAdmin', 'Admin']);
        ensure_custom_tables();
        $asset_cols    = get_table_columns_map('tbl_assets');
        $is_focuslinks = isset($asset_cols['purchase_cost']) || isset($asset_cols['category_id']);

        $normalized = [];
        $total_val  = 0.0;
        $meta       = ['categories' => [], 'brands' => [], 'models' => []];

        if ($is_focuslinks) {
            $rows = ORM::for_table('tbl_assets')
                ->select('tbl_assets.*')
                ->select('tbl_asset_categories.name', 'category_name')
                ->select('tbl_asset_brands.name', 'brand_name')
                ->select('tbl_asset_models.name', 'model_name')
                ->select('tbl_customers.fullname', 'assigned_to_name')
                ->left_outer_join('tbl_asset_categories', ['tbl_assets.category_id', '=', 'tbl_asset_categories.id'])
                ->left_outer_join('tbl_asset_brands', ['tbl_assets.brand_id', '=', 'tbl_asset_brands.id'])
                ->left_outer_join('tbl_asset_models', ['tbl_assets.model_id', '=', 'tbl_asset_models.id'])
                ->left_outer_join('tbl_customers', ['tbl_assets.assigned_to', '=', 'tbl_customers.id'])
                ->order_by_desc('tbl_assets.id')
                ->find_array();

            foreach ($rows as $r) {
                $costVal    = (float) ($r['purchase_cost'] ?? 0);
                $total_val += $costVal;
                $latStr     = (isset($r['latitude']) && $r['latitude'] !== '' && $r['latitude'] !== null) ? (string) $r['latitude'] : '';
                $lngStr     = (isset($r['longitude']) && $r['longitude'] !== '' && $r['longitude'] !== null) ? (string) $r['longitude'] : '';
                $coords     = ($latStr !== '' && $lngStr !== '') ? ($latStr . ', ' . $lngStr) : '';

                $normalized[] = [
                    'id'               => (int) $r['id'],
                    'asset_tag'        => (string) ($r['asset_tag'] ?? ''),
                    'name'             => (string) ($r['name'] ?? ''),
                    'category_id'      => (int) ($r['category_id'] ?? 0),
                    'category'         => (string) ($r['category_name'] ?? 'Uncategorized'),
                    'brand_id'         => (int) ($r['brand_id'] ?? 0),
                    'brand'            => (string) ($r['brand_name'] ?? ''),
                    'model_id'         => (int) ($r['model_id'] ?? 0),
                    'model_name'       => (string) ($r['model_name'] ?? ''),
                    'serial_number'    => (string) ($r['serial_number'] ?? ''),
                    'description'      => (string) ($r['description'] ?? ''),
                    'cost'             => $costVal,
                    'purchase_cost'    => $costVal,
                    'purchase_date'    => (string) ($r['purchase_date'] ?? ''),
                    'warranty_expiry'  => (string) ($r['warranty_expiry'] ?? ''),
                    'location'         => (string) ($r['location'] ?? ''),
                    'latitude'         => $latStr,
                    'longitude'        => $lngStr,
                    'coordinates'      => $coords,
                    'assigned_to'      => (int) ($r['assigned_to'] ?? 0),
                    'assigned_to_name' => (string) ($r['assigned_to_name'] ?? ''),
                    'status'           => (string) ($r['status'] ?? 'Active'),
                    'condition_status' => (string) ($r['condition_status'] ?? 'Good'),
                    'notes'            => (string) ($r['notes'] ?? '')
                ];
            }

            try {
                $meta['categories'] = ORM::for_table('tbl_asset_categories')->where('status', 'Active')->order_by_asc('name')->find_array();
                $meta['brands']     = ORM::for_table('tbl_asset_brands')->where('status', 'Active')->order_by_asc('name')->find_array();
                $meta['models']     = ORM::for_table('tbl_asset_models')->where('status', 'Active')->order_by_asc('name')->find_array();
            } catch (Throwable $e) {
            }
        } else {
            $rows = ORM::for_table('tbl_assets')->order_by_desc('id')->find_array();
            foreach ($rows as $r) {
                $costVal    = (float) ($r['cost'] ?? 0);
                $total_val += $costVal;
                $normalized[] = [
                    'id'               => (int) $r['id'],
                    'asset_tag'        => 'AST-' . $r['id'],
                    'name'             => (string) ($r['name'] ?? ''),
                    'category_id'      => 0,
                    'category'         => (string) ($r['category'] ?? 'ODP/ODC'),
                    'brand_id'         => 0,
                    'brand'            => (string) ($r['brand'] ?? ''),
                    'model_id'         => 0,
                    'model_name'       => '',
                    'serial_number'    => (string) ($r['serial_number'] ?? ''),
                    'description'      => '',
                    'cost'             => $costVal,
                    'purchase_cost'    => $costVal,
                    'purchase_date'    => (string) ($r['purchase_date'] ?? ''),
                    'warranty_expiry'  => '',
                    'location'         => (string) ($r['location'] ?? ''),
                    'latitude'         => '',
                    'longitude'        => '',
                    'coordinates'      => (string) ($r['coordinates'] ?? ''),
                    'assigned_to'      => 0,
                    'assigned_to_name' => '',
                    'status'           => 'Active',
                    'condition_status' => (string) ($r['condition_status'] ?? 'Good'),
                    'notes'            => (string) ($r['notes'] ?? '')
                ];
            }
        }

        api_out(true, 'Daftar aset dimuat', [
            'summary' => [
                'total_items' => count($normalized),
                'total_value' => (float) $total_val
            ],
            'schema'  => $is_focuslinks ? 'focuslinks' : 'simple',
            'meta'    => $meta,
            'assets'  => $normalized
        ]);
        break;

    case 'asset_save':
    case 'admin_asset_save':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin']);
        ensure_custom_tables();
        $id   = (int) _post('id');
        $name = trim((string) _post('name'));
        if ($name === '') {
            api_out(false, 'Nama aset wajib diisi.', null, 400);
        }

        $asset_cols    = get_table_columns_map('tbl_assets');
        $is_focuslinks = isset($asset_cols['purchase_cost']) || isset($asset_cols['category_id']);

        $a = ($id > 0) ? ORM::for_table('tbl_assets')->find_one($id) : ORM::for_table('tbl_assets')->create();
        if (!$a) {
            api_out(false, 'Data aset tidak ditemukan.', null, 404);
        }

        $rawCost = _post('purchase_cost');
        if ($rawCost === null || $rawCost === '') {
            $rawCost = _post('cost');
        }
        $costVal = (float) ($rawCost ?: 0);

        $rawCond = trim((string) (_post('condition_status') ?: 'Good'));
        if (strcasecmp($rawCond, 'Broken') === 0) {
            $rawCond = 'Poor';
        }
        if (!in_array($rawCond, ['Excellent', 'Good', 'Fair', 'Poor'], true)) {
            $rawCond = 'Good';
        }

        $rawStatus = trim((string) (_post('status') ?: 'Active'));
        if (!in_array($rawStatus, ['Active', 'Inactive', 'Under Maintenance', 'Disposed'], true)) {
            $rawStatus = 'Active';
        }

        if ($is_focuslinks) {
            list($cid, $bid, $mid) = resolve_asset_manager_fks(
                (int) _post('category_id'),
                trim((string) (_post('category') ?: 'Network Equipment')),
                (int) _post('brand_id'),
                trim((string) (_post('brand') ?: 'Generic')),
                (int) _post('model_id'),
                trim((string) (_post('model_name') ?: (_post('model') ?: 'Standard')))
            );

            $assetTag = trim((string) _post('asset_tag'));
            if ($assetTag === '') {
                $assetTag = ($id > 0 && !empty($a['asset_tag']))
                    ? (string) $a['asset_tag']
                    : ('AST-' . date('ymd') . '-' . rand(1000, 9999));
            }
            $dupTag = ORM::for_table('tbl_assets')->where('asset_tag', $assetTag);
            if ($id > 0) {
                $dupTag->where_not_equal('id', $id);
            }
            if ($dupTag->count() > 0) {
                api_out(false, 'Asset Tag "' . $assetTag . '" sudah digunakan aset lain.', null, 400);
            }

            $lat       = trim((string) _post('latitude'));
            $lng       = trim((string) _post('longitude'));
            $rawCoords = trim((string) _post('coordinates'));
            if (($lat === '' || $lng === '') && $rawCoords !== '') {
                $parts = array_values(array_filter(array_map('trim', explode(',', str_replace(';', ',', $rawCoords))), 'strlen'));
                if (count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                    $lat = $parts[0];
                    $lng = $parts[1];
                }
            }

            $pDate = trim((string) _post('purchase_date'));
            $wDate = trim((string) _post('warranty_expiry'));
            $assId = (int) _post('assigned_to');

            $a->category_id      = $cid;
            $a->brand_id         = $bid;
            $a->model_id         = $mid;
            $a->asset_tag        = $assetTag;
            $a->name             = $name;
            $a->serial_number    = trim((string) _post('serial_number'));
            $a->description      = trim((string) (_post('description') ?: ($a['description'] ?? '')));
            $a->purchase_cost    = $costVal;
            $a->purchase_date    = ($pDate !== '') ? $pDate : ($id === 0 ? date('Y-m-d') : ($a['purchase_date'] ?: null));
            $a->warranty_expiry  = ($wDate !== '') ? $wDate : null;
            $a->location         = trim((string) (_post('location') ?: ''));
            $a->latitude         = ($lat !== '' && is_numeric($lat)) ? (float) $lat : null;
            $a->longitude        = ($lng !== '' && is_numeric($lng)) ? (float) $lng : null;
            $a->assigned_to      = ($assId > 0) ? $assId : null;
            $a->status           = $rawStatus;
            $a->condition_status = $rawCond;
            $a->notes            = trim((string) (_post('notes') ?: ''));
            if ($id === 0) {
                $a->created_by = (int) $admin['id'];
            }
            $a->save();
        } else {
            $a->name             = $name;
            $a->category         = trim((string) (_post('category') ?: 'ODP/ODC'));
            $a->brand            = trim((string) (_post('brand') ?: ''));
            $a->serial_number    = trim((string) _post('serial_number'));
            $a->cost             = $costVal;
            $a->location         = trim((string) (_post('location') ?: ''));
            $a->coordinates      = trim((string) (_post('coordinates') ?: ''));
            $a->condition_status = $rawCond;
            $a->notes            = trim((string) (_post('notes') ?: ''));
            if ($id === 0) {
                $a->purchase_date = date('Y-m-d');
            }
            $a->save();
        }

        write_admin_log($admin, ($id > 0 ? 'Mengubah' : 'Menambah') . ' aset: ' . $name);
        api_out(true, 'Aset ' . $name . ' berhasil disimpan.', $a->as_array());
        break;

    case 'asset_delete':
    case 'admin_asset_delete':
        $admin = require_admin_session($api_secret, ['SuperAdmin', 'Admin']);
        ensure_custom_tables();
        $a = ORM::for_table('tbl_assets')->find_one((int) _req('id'));
        if ($a) {
            $aname = (string) ($a['name'] ?? ('#' . $a['id']));
            $a->delete();
            write_admin_log($admin, 'Menghapus aset: ' . $aname);
        }
        api_out(true, 'Aset berhasil dihapus.');
        break;

    // =========================================================================
    // 4. AUDIT & PELUNASAN MANUAL PAYMENT GATEWAY (tbl_payment_gateway)
    // =========================================================================
    case 'pg_action':
    case 'admin_payment_gateways':
    case 'admin_pg_action':
        $pg_dir       = !empty($PAYMENTGATEWAY_PATH) ? $PAYMENTGATEWAY_PATH : 'system/paymentgateway';
        $valid_pg_map = get_valid_payment_gateway_names($pg_dir, $config);
        $admin        = require_admin_session($api_secret);
        $sub          = trim((string) (_req('sub_action') ?: ($action === 'admin_payment_gateways' ? 'list' : 'check')));

        if ($sub === 'list') {
            $status    = _req('status');
            $gw_filter = strtolower(trim((string) _req('gateway')));
            $search    = trim((string) _req('search'));
            $limit     = max(20, min(150, (int) (_req('limit') ?: 80)));

            $q = ORM::for_table('tbl_payment_gateway');
            if ($status !== '' && $status !== null && strtolower((string) $status) !== 'all') {
                $q->where('status', (int) $status);
            }
            if ($gw_filter !== '' && $gw_filter !== 'all') {
                $q->where_raw('LOWER(gateway) = ?', [$gw_filter]);
            }
            if ($search !== '') {
                $like = '%' . $search . '%';
                $q->where_raw(
                    '(username LIKE ? OR plan_name LIKE ? OR gateway LIKE ? OR payment_method LIKE ? OR payment_channel LIKE ? OR trx_invoice LIKE ? OR gateway_trx_id LIKE ?)',
                    [$like, $like, $like, $like, $like, $like, $like]
                );
            }

            $rows         = $q->order_by_desc('id')->limit($limit)->find_many();
            $items        = [];
            $gw_stats     = [];
            $total_paid   = 0.0;
            $total_unpaid = 0;

            foreach ($rows as $r) {
                $raw_gw_lower = strtolower(trim((string) ($r['gateway'] ?? '')));
                // Abaikan baris yang kolom gateway-nya bukan modul Payment Gateway sah
                if ($raw_gw_lower === '' || !isset($valid_pg_map[$raw_gw_lower])) {
                    continue;
                }
                $parsed = parse_qris_trx($r, $config);
                if (!$parsed) {
                    continue;
                }
                $items[] = $parsed;

                $g_key = strtoupper($raw_gw_lower);
                if (!isset($gw_stats[$g_key])) {
                    $gw_stats[$g_key] = [
                        'gateway'      => $g_key,
                        'paid_count'   => 0,
                        'paid_total'   => 0.0,
                        'unpaid_count' => 0
                    ];
                }
                if ((int) $parsed['status'] === 2) {
                    $gw_stats[$g_key]['paid_count']++;
                    $gw_stats[$g_key]['paid_total'] += (float) $parsed['price'];
                    $total_paid                     += (float) $parsed['price'];
                } elseif ((int) $parsed['status'] === 1) {
                    $gw_stats[$g_key]['unpaid_count']++;
                    $total_unpaid++;
                }
            }

            $active_gws        = get_active_gateways($config);
            $raw_gw_candidates = array_unique(array_merge(
                ['viaqris', 'tripay', 'duitku', 'xendit', 'paypal'],
                array_map('strtolower', array_column($active_gws, 'id')),
                array_map('strtolower', array_keys($gw_stats))
            ));
            $gw_list = [];
            foreach ($raw_gw_candidates as $cand) {
                $c_clean = strtolower(trim((string) $cand));
                if ($c_clean !== '' && isset($valid_pg_map[$c_clean])) {
                    $gw_list[] = $c_clean;
                }
            }

            api_out(true, 'Daftar transaksi Payment Gateway dimuat', [
                'summary' => [
                    'total_paid_amount' => $total_paid,
                    'total_unpaid'      => $total_unpaid,
                    'by_gateway'        => array_values($gw_stats)
                ],
                'gateways'        => array_values($gw_list),
                'active_gateways' => $active_gws,
                'items'           => $items
            ]);
        }

        if (strtolower((string) ($_app_stage ?? '')) === 'demo') {
            api_out(false, 'You cannot perform this action in Demo mode', null, 403);
        }

        $trx_id    = (int) _req('id');
        $lock_file = sys_get_temp_dir() . '/phpnuxbill_paylock_' . $trx_id . '.lock';
        $lock_fp   = @fopen($lock_file, 'c+');
        if ($lock_fp) {
            @flock($lock_fp, LOCK_EX);
            $GLOBALS['API_LOCK_HANDLE'] = $lock_fp;
        }

        $trx = ORM::for_table('tbl_payment_gateway')->find_one($trx_id);
        if (!$trx) {
            api_out(false, 'Data tagihan tidak ditemukan.', null, 404);
        }
        $cust = ORM::for_table('tbl_customers')->where('username', $trx['username'])->find_one();

        if ($sub === 'cancel') {
            if (verify_already_recharged($trx)) {
                api_out(false, 'Tagihan sudah LUNAS.', null, 400);
            }
            $trx->pg_paid_response = '{}';
            $trx->status           = 4;
            $trx->paid_date        = date('Y-m-d H:i:s');
            $trx->save();
            write_admin_log($admin, '[' . $admin['username'] . ']: Membatalkan tagihan PG #' . $trx['id'] . ' (' . $trx['username'] . ')');
            api_out(true, 'Tagihan berhasil dibatalkan.', parse_qris_trx($trx, $config));
        }

        if ($sub === 'approve_manual') {
            if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'], true)) {
                api_out(false, 'Hanya SuperAdmin atau Admin yang dapat menyetujui pembayaran manual.', null, 403);
            }
            if (verify_already_recharged($trx)) {
                api_out(true, 'Tagihan sudah LUNAS sebelumnya.', parse_qris_trx($trx, $config));
            }
            $cur_notif = strtolower(trim((string) ($config['user_notification_payment'] ?? '')));
            if ($cur_notif === '' || $cur_notif === 'none') {
                if (!empty($config['wa_url'])) {
                    $config['user_notification_payment'] = 'wa';
                    $_c['user_notification_payment']     = 'wa';
                } elseif (!empty($config['sms_url'])) {
                    $config['user_notification_payment'] = 'sms';
                    $_c['user_notification_payment']     = 'sms';
                }
            }

            if ($cust && class_exists('Package') && Package::rechargeUser($cust['id'], $trx['routers'], $trx['plan_id'], $trx['gateway'], 'Manual Approve (' . $admin['username'] . ')')) {
                $latest_in = ORM::for_table('tbl_transactions')->where('username', $cust['username'])->order_by_desc('id')->find_one();
                if ($latest_in && !empty($latest_in['invoice']) && empty($trx['trx_invoice'])) {
                    $trx->trx_invoice = $latest_in['invoice'];
                }
                $trx->status    = 2;
                $trx->paid_date = date('Y-m-d H:i:s');
                $trx->save();

                write_admin_log($admin, '[' . $admin['username'] . ']: Manual Approve PG #' . $trx['id'] . ' (' . $trx['gateway'] . ') untuk ' . $cust['username']);
                unset($_SESSION['notify'], $_SESSION['ntype']);
                api_out(true, 'Tagihan berhasil dilunasi & paket/saldo aktif!', parse_qris_trx($trx, $config));
            }
            api_out(false, 'Gagal mengaktifkan paket ke Router.', null, 500);
        }

        // Default sub_action: check status langsung ke plugin Payment Gateway terkait
        check_and_expire_trx($trx);
        $gw_lower          = strtolower(trim((string) ($trx['gateway'] ?? '')));
        $can_query_gateway = ($gw_lower === 'viaqris') || !empty($trx['gateway_trx_id']);
        if (!verify_already_recharged($trx) && (int) $trx['status'] === 1 && !empty($trx['gateway']) && $cust && $can_query_gateway) {
            $gw_file = rtrim($pg_dir, '/\\') . DIRECTORY_SEPARATOR . $trx['gateway'] . '.php';
            if (file_exists($gw_file)) {
                include_once $gw_file;
                $status_fn = $trx['gateway'] . '_get_status';
                if (function_exists($status_fn)) {
                    if (session_status() !== PHP_SESSION_ACTIVE) {
                        @session_start();
                    }
                    $GLOBALS['API_INTERCEPT_MODE']   = 'check_payment';
                    $GLOBALS['API_INTERCEPT_TRX_ID'] = $trx['id'];
                    if (function_exists($trx['gateway'] . '_validate_config')) {
                        @call_user_func($trx['gateway'] . '_validate_config');
                    }
                    @$status_fn($trx, $cust);
                    $GLOBALS['API_INTERCEPT_TRX_ID'] = null;
                    $trx                             = ORM::for_table('tbl_payment_gateway')->find_one($trx_id);
                }
            }
        }

        $is_paid = verify_already_recharged($trx);
        api_out(true, $is_paid ? 'Pembayaran LUNAS!' : 'Pembayaran belum diterima.', [
            'paid' => $is_paid,
            'bill' => parse_qris_trx($trx, $config)
        ]);
        break;
}

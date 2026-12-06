<?php
defined('ABSPATH') || exit;

/**
 * Courier delivery success-rate check (Steadfast, Pathao, RedX) + own store history.
 *
 * Bangladeshi couriers do not publish an official "fraud check" API key. Their
 * merchant panels expose a customer delivery-history lookup to logged-in
 * merchants, which is what every BD fraud-checker plugin uses. This class logs
 * in with the merchant's OWN courier account, caches the session/token, and
 * caches each phone result so the courier is not called repeatedly.
 */
final class RHR_IOT_Courier {
    private static $instance;
    private $auto_mode = false;
    const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    public static function instance() {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('wp_ajax_rhr_iot_courier_check', array($this, 'ajax_check'));
        add_action('rhr_iot_courier_order_check', array($this, 'check_order'), 10, 1);
        add_action('woocommerce_checkout_order_processed', array($this, 'schedule_order_check'), 50, 1);
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'schedule_order_check_object'), 50, 1);
        add_action('woocommerce_new_order', array($this, 'schedule_order_check'), 50, 1);

        // Orders list column (legacy + HPOS) and order edit meta box.
        add_filter('manage_edit-shop_order_columns', array($this, 'add_column'), 20);
        add_action('manage_shop_order_posts_custom_column', array($this, 'render_column_legacy'), 20, 2);
        add_filter('manage_woocommerce_page_wc-orders_columns', array($this, 'add_column'), 20);
        add_action('manage_woocommerce_page_wc-orders_custom_column', array($this, 'render_column_hpos'), 20, 2);
        add_action('add_meta_boxes', array($this, 'meta_box'), 30);
    }

    /* ======================= Configuration ======================= */

    public static function providers() {
        return array(
            'steadfast' => 'Steadfast',
            'pathao' => 'Pathao',
            'redx' => 'RedX',
        );
    }

    public function sf_api_configured($s = null) {
        $s = $s ?: RHR_IOT_Security::settings();
        return !empty($s['steadfast_api_key']) && !empty($s['steadfast_secret_key']);
    }

    public function configured($provider, $s = null) {
        $s = $s ?: RHR_IOT_Security::settings();
        switch ($provider) {
            case 'steadfast': return ($s['steadfast_email'] !== '' && $s['steadfast_password'] !== '') || $this->sf_api_configured($s);
            case 'pathao': return $s['pathao_email'] !== '' && $s['pathao_password'] !== '';
            case 'redx': return ($s['redx_phone'] !== '' && $s['redx_password'] !== '') || !empty($s['redx_api_token']);
        }
        return false;
    }

    public function any_configured() {
        $s = RHR_IOT_Security::settings();
        foreach (array_keys(self::providers()) as $p) if ($this->configured($p, $s)) return true;
        return false;
    }

    /* ======================= Public API ======================= */

    /** Cached result or null. */
    public function cached($phone) {
        global $wpdb;
        $key = RHR_IOT_Security::phone_key($phone);
        if ($key === '') return null;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . RHR_IOT_DB::courier_table() . ' WHERE phone_key = %s', $key), ARRAY_A);
        if (!$row) return null;
        $data = json_decode((string) $row['data'], true);
        return is_array($data) ? $data : null;
    }

    /** Many cached results at once: phone_key => result. */
    public function cached_many($phone_keys) {
        global $wpdb;
        $phone_keys = array_values(array_unique(array_filter(array_map('strval', (array) $phone_keys))));
        if (!$phone_keys) return array();
        $ph = implode(',', array_fill(0, count($phone_keys), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT phone_key, data FROM ' . RHR_IOT_DB::courier_table() . " WHERE phone_key IN ($ph)", $phone_keys), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $r) { $d = json_decode((string) $r['data'], true); if (is_array($d)) $out[$r['phone_key']] = $d; }
        return $out;
    }

    public function check($phone, $force = false) {
        $local = RHR_IOT_Security::bd_local($phone);
        if ($local === '') return array('error' => 'সঠিক বাংলাদেশি মোবাইল নাম্বার দিন (01XXXXXXXXX)।');

        $s = RHR_IOT_Security::settings();
        $cache_hours = max(1, (int) $s['courier_cache_hours']);
        if (!$force) {
            $cached = $this->cached($local);
            $ttl = !empty($cached['errors']) ? 30 * MINUTE_IN_SECONDS : $cache_hours * HOUR_IN_SECONDS;
            if ($cached && !empty($cached['checked_ts']) && (time() - (int) $cached['checked_ts']) < $ttl) {
                $cached['from_cache'] = true;
                return $cached;
            }
        }

        $couriers = array();
        $source = 'accounts';
        foreach (self::providers() as $id => $label) {
            $row = array('label' => $label, 'configured' => $this->configured($id, $s), 'success' => 0, 'cancel' => 0, 'total' => 0, 'ratio' => 0, 'error' => '');
            if ($row['configured']) {
                $res = call_user_func(array($this, 'check_' . $id), $local, $s);
                $row = array_merge($row, $res);
            }
            $couriers[$id] = $row;
        }

        $store = $this->store_history($local);

        $success = 0; $cancel = 0; $total = 0; $ok_sources = 0;
        foreach ($couriers as $c) {
            if (!$c['configured'] || $c['error'] !== '' || !empty($c['hidden_in_sum'])) continue;
            $success += (int) $c['success']; $cancel += (int) $c['cancel']; $total += (int) $c['total']; $ok_sources++;
        }
        $basis = 'courier';
        $configured = 0; $errors = array();
        foreach ($couriers as $c) { if ($c['configured'] && empty($c['hidden_in_sum'])) { $configured++; if ($c['error'] !== '') $errors[] = $c['label']; } }
        if ($ok_sources === 0) { // no courier data: fall back to this store's own order history
            $success = $store['success']; $cancel = $store['cancel']; $total = $store['success'] + $store['cancel']; $basis = 'store';
        }
        $ratio = $total > 0 ? round($success / $total * 100, 1) : 0;

        $result = array(
            'phone' => $local,
            'couriers' => $couriers,
            'store' => $store,
            'success' => $success,
            'cancel' => $cancel,
            'total' => $total,
            'ratio' => $ratio,
            'risk' => ($configured && $ok_sources === 0 && $total === 0) ? 'unknown' : $this->risk($ratio, $total),
            'basis' => ($configured && $ok_sources === 0) ? 'error' : $basis,
            'errors' => $errors,
            'source' => $source,
            'checked_ts' => time(),
        );

        global $wpdb;
        $wpdb->replace(RHR_IOT_DB::courier_table(), array(
            'phone_key' => RHR_IOT_Security::phone_key($local),
            'success' => $success, 'cancel' => $cancel, 'total' => $total, 'ratio' => $ratio,
            'data' => wp_json_encode($result),
            'checked_at' => current_time('mysql', true),
        ), array('%s', '%d', '%d', '%d', '%f', '%s', '%s'));

        return $result;
    }

    public function risk($ratio, $total) {
        if ((int) $total === 0) return 'new';
        if ($ratio >= 80) return 'safe';
        if ($ratio >= 50) return 'medium';
        return 'risky';
    }

    /** This WooCommerce store's own history for the phone. */
    public function store_history($local) {
        $out = array('orders' => 0, 'success' => 0, 'cancel' => 0, 'pending' => 0);
        if (!function_exists('wc_get_orders')) return $out;
        $ids = array();
        try {
            foreach (RHR_IOT_Security::phone_variants($local) as $v) {
                $ids = array_merge($ids, (array) wc_get_orders(array('limit' => 200, 'return' => 'ids', 'billing_phone' => $v, 'status' => RHR_IOT_Tracker::instance()->real_statuses())));
            }
            $key = RHR_IOT_Security::phone_key($local);
            $ids = array_merge($ids, (array) wc_get_orders(array('limit' => 200, 'return' => 'ids', 'status' => RHR_IOT_Tracker::instance()->real_statuses(), 'meta_query' => array(array('key' => '_rhr_iot_phone_key', 'value' => $key)))));
        } catch (Throwable $e) {}
        $ids = array_unique(array_map('intval', $ids));
        foreach ($ids as $id) {
            $o = wc_get_order($id);
            if (!$o) continue;
            $out['orders']++;
            $st = $o->get_status();
            if (in_array($st, array('completed', 'delivered'), true)) $out['success']++;
            elseif (in_array($st, array('cancelled', 'failed', 'refunded', 'returned', 'rto'), true)) $out['cancel']++;
            else $out['pending']++;
        }
        return $out;
    }

    /* ======================= Providers ======================= */

    private function http_error($res) {
        return is_wp_error($res) ? $res->get_error_message() : '';
    }

    private function cookies_from($res, $jar = array()) {
        foreach ((array) wp_remote_retrieve_cookies($res) as $c) {
            if (is_object($c) && isset($c->name)) $jar[$c->name] = $c->value;
        }
        return $jar;
    }

    /** Seconds until the next local midnight (Steadfast daily search limit resets). */
    private function until_midnight() {
        try {
            $now = new DateTime('now', wp_timezone());
            $mid = new DateTime('tomorrow', wp_timezone());
            return max(600, $mid->getTimestamp() - $now->getTimestamp());
        } catch (Exception $e) { return 6 * HOUR_IN_SECONDS; }
    }

    /** Steadfast allows only a few fraud searches per day; keep count to protect manual checks. */
    private function steadfast_used_today() {
        return (int) get_transient('rhr_iot_sf_used_' . wp_date('Ymd'));
    }


    /* ---------- Steadfast official API (portal.packzy.com) ---------- */
    private function check_steadfast_api($local, $s) {
        $res = wp_remote_get('https://portal.packzy.com/api/v1/fraud_check/score/' . rawurlencode($local), array(
            'timeout' => 20,
            'headers' => array('Api-Key' => $s['steadfast_api_key'], 'Secret-Key' => RHR_IOT_Security::decrypt($s['steadfast_secret_key']), 'Accept' => 'application/json', 'Content-Type' => 'application/json'),
        ));
        if ($err = $this->http_error($res)) return array('error' => 'Steadfast API: ' . $err);
        $code = (int) wp_remote_retrieve_response_code($res);
        $d = json_decode(wp_remote_retrieve_body($res), true);
        if ($code === 401) return array('error' => 'Steadfast API Key / Secret Key ভুল।');
        if ($code === 403) return array('error' => 'Steadfast API: এই অ্যাকাউন্টে fraud check চালু নেই (403)।');
        if ($code === 429) return array('error' => 'Steadfast API লিমিট, একটু পরে আবার চেক হবে।');
        if (!is_array($d) || $code >= 400) return array('error' => 'Steadfast API থেকে ডাটা আসেনি (HTTP ' . $code . ')।');
        $delivered = $d['delivered_count'] ?? ($d['total_delivered'] ?? null);
        $cancelled = $d['cancelled_count'] ?? ($d['total_cancelled'] ?? null);
        $reports = (int) ($d['total_reports'] ?? 0);
        if (is_numeric($delivered) && is_numeric($cancelled)) {
            $success = (int) $delivered; $cancel = (int) $cancelled; $total = $success + $cancel;
            return array('success' => $success, 'cancel' => $cancel, 'total' => $total, 'ratio' => $total ? round($success / $total * 100, 1) : 0, 'reports' => $reports, 'via' => 'api');
        }
        if (!array_key_exists('delivery_ratio', $d) && !array_key_exists('volume_band', $d)) return array('error' => 'Steadfast API এর উত্তর বোঝা যায়নি।');
        // The score endpoint gives a percentage and a parcel-volume band, not exact counts.
        $band = (string) ($d['volume_band'] ?? 'none');
        $est = array('none' => 0, 'low' => 3, 'medium' => 12, 'high' => 40, 'very_high' => 200);
        $total = $est[$band] ?? 0;
        $ratio = $d['delivery_ratio'] === null ? 0 : (float) $d['delivery_ratio'];
        if ($d['delivery_ratio'] === null) $total = 0;
        $success = (int) round($total * $ratio / 100);
        $ranges = array('low' => '1-5', 'medium' => '6-20', 'high' => '21-200', 'very_high' => '200+');
        return array('success' => $success, 'cancel' => max(0, $total - $success), 'total' => $total, 'ratio' => round($ratio, 1), 'reports' => $reports, 'via' => 'api', 'approx' => 1, 'range' => $ranges[$band] ?? '0');
    }

    /** Logged-in JSON GET on steadfast.com.bd; returns array(code, data) or array('relogin'=>1). */
    private function sf_get($path, $jar) {
        $res = wp_remote_get('https://steadfast.com.bd' . $path, array(
            'timeout' => 20, 'redirection' => 0, 'cookies' => $jar,
            'headers' => array('User-Agent' => self::UA, 'Accept' => 'application/json, text/plain, */*', 'X-Requested-With' => 'XMLHttpRequest', 'Referer' => 'https://steadfast.com.bd/'),
        ));
        if ($err = $this->http_error($res)) return array('error' => 'Steadfast: ' . $err);
        $code = (int) wp_remote_retrieve_response_code($res);
        $location = (string) wp_remote_retrieve_header($res, 'location');
        if (($code >= 300 && $code < 400 && stripos($location, 'login') !== false) || $code === 401 || $code === 419) return array('relogin' => 1);
        return array('code' => $code, 'data' => json_decode(wp_remote_retrieve_body($res), true));
    }

    private function check_steadfast($local, $s, $retry = true) {
        $has_login = $s['steadfast_email'] !== '' && $s['steadfast_password'] !== '';
        $api_err = '';
        // a) Official API key (no daily search limit of the merchant panel).
        if ($this->sf_api_configured($s)) {
            $r = $this->check_steadfast_api($local, $s);
            if (empty($r['error'])) return $r;
            $api_err = $r['error'];
            if (!$has_login) return $r;
        }
        // b) Merchant login: consignment phone lookup (same numbers, not counted as a fraud search).
        $jar = get_transient('rhr_iot_steadfast_cookies');
        if (!is_array($jar) || !$jar) {
            $jar = $this->steadfast_login($s);
            if (isset($jar['error'])) return array('error' => $jar['error'] . ($api_err ? ' | ' . $api_err : ''));
        }
        $g = $this->sf_get('/user/consignment/getbyphone/' . rawurlencode($local), $jar);
        if (!empty($g['relogin'])) {
            delete_transient('rhr_iot_steadfast_cookies');
            if ($retry) return $this->check_steadfast($local, $s, false);
            return array('error' => 'Steadfast লগইন সেশন টিকছে না। ইমেইল/পাসওয়ার্ড আবার দিন।');
        }
        if (isset($g['data']) && is_array($g['data']) && array_key_exists('total_delivered', $g['data'])) {
            $success = (int) $g['data']['total_delivered'];
            $cancel = (int) ($g['data']['total_cancelled'] ?? 0);
            $total = $success + $cancel;
            return array('success' => $success, 'cancel' => $cancel, 'total' => $total, 'ratio' => $total ? round($success / $total * 100, 1) : 0, 'via' => 'panel');
        }
        // c) Old fraud-check page (limited searches per day).
        return $this->check_steadfast_fraudpage($local, $s, $jar, $retry);
    }

    private function check_steadfast_fraudpage($local, $s, $jar, $retry) {
        $limited = get_transient('rhr_iot_sf_limited');
        if ($limited) return array('error' => is_string($limited) ? $limited : 'Steadfast এর আজকের সার্চ লিমিট শেষ। আগামীকাল আবার চেক হবে।', 'limit' => 1);
        if ($this->auto_mode && $this->steadfast_used_today() >= 7) {
            return array('error' => 'Steadfast এর দৈনিক লিমিট বাঁচাতে অটো চেক বন্ধ (ম্যানুয়াল চেক করা যাবে)।', 'limit' => 1);
        }
        $res = wp_remote_get('https://steadfast.com.bd/user/frauds/check/' . rawurlencode($local), array(
            'timeout' => 20, 'redirection' => 0, 'cookies' => $jar,
            'headers' => array('User-Agent' => self::UA, 'Accept' => 'application/json, text/plain, */*', 'X-Requested-With' => 'XMLHttpRequest', 'Referer' => 'https://steadfast.com.bd/user/frauds/check'),
        ));
        if ($err = $this->http_error($res)) return array('error' => 'Steadfast: ' . $err);
        $code = (int) wp_remote_retrieve_response_code($res);
        $location = (string) wp_remote_retrieve_header($res, 'location');
        $data = json_decode(wp_remote_retrieve_body($res), true);

        // Daily search limit reached (HTTP 429 or {"error":"Rate limit exceeded..."}).
        if ($code === 429 || (is_array($data) && !empty($data['error']) && stripos((string) $data['error'], 'limit') !== false)) {
            $max = is_array($data) && isset($data['limit']) ? (int) $data['limit'] : 0;
            $msg = 'Steadfast আজকের ফ্রড-চেক লিমিট' . ($max ? ' (' . $max . 'টি সার্চ)' : '') . ' শেষ। আগামীকাল আবার চেক হবে।';
            set_transient('rhr_iot_sf_limited', $msg, $this->until_midnight());
            return array('error' => $msg, 'limit' => 1);
        }
        // Session expired: Steadfast redirects to the login page.
        if (($code >= 300 && $code < 400 && stripos($location, 'login') !== false) || $code === 401 || $code === 419) {
            delete_transient('rhr_iot_steadfast_cookies');
            if ($retry) return $this->check_steadfast($local, $s, false);
            return array('error' => 'Steadfast লগইন সেশন টিকছে না। ইমেইল/পাসওয়ার্ড আবার দিন।');
        }
        if (!is_array($data) || !array_key_exists('total_delivered', $data)) {
            $hint = is_array($data) && !empty($data['error']) ? (string) $data['error'] : 'HTTP ' . $code;
            return array('error' => 'Steadfast থেকে ডাটা পাওয়া যায়নি (' . sanitize_text_field($hint) . ')।');
        }
        $key = 'rhr_iot_sf_used_' . wp_date('Ymd');
        set_transient($key, $this->steadfast_used_today() + 1, DAY_IN_SECONDS);
        $success = (int) $data['total_delivered'];
        $cancel = (int) ($data['total_cancelled'] ?? 0);
        $total = $success + $cancel;
        $frauds = isset($data['frauds']) && is_array($data['frauds']) ? count($data['frauds']) : (int) ($data['total_fraud_reports'] ?? 0);
        return array('success' => $success, 'cancel' => $cancel, 'total' => $total, 'ratio' => $total ? round($success / $total * 100, 1) : 0, 'reports' => $frauds);
    }

    private function steadfast_login($s) {
        $page = wp_remote_get('https://steadfast.com.bd/login', array('timeout' => 20, 'headers' => array('User-Agent' => self::UA)));
        if ($err = $this->http_error($page)) return array('error' => 'Steadfast: ' . $err);
        $jar = $this->cookies_from($page);
        if (!preg_match('/name="_token"\s+value="([^"]+)"/', wp_remote_retrieve_body($page), $m)) {
            return array('error' => 'Steadfast লগইন পেজ পড়া যায়নি (CSRF token নেই)।');
        }
        $login = wp_remote_post('https://steadfast.com.bd/login', array(
            'timeout' => 20, 'redirection' => 0, 'cookies' => $jar,
            'headers' => array('User-Agent' => self::UA, 'Referer' => 'https://steadfast.com.bd/login'),
            'body' => array('_token' => $m[1], 'email' => $s['steadfast_email'], 'password' => RHR_IOT_Security::decrypt($s['steadfast_password'])),
        ));
        if ($err = $this->http_error($login)) return array('error' => 'Steadfast: ' . $err);
        $location = (string) wp_remote_retrieve_header($login, 'location');
        if ((int) wp_remote_retrieve_response_code($login) >= 400 || $location === '' || preg_match('#/login/?(\?.*)?$#', $location)) {
            return array('error' => 'Steadfast লগইন ব্যর্থ: steadfast.com.bd এই ইমেইল/পাসওয়ার্ড নিচ্ছে না। ব্রাউজারে একই লগইন দিয়ে ঢুকে দেখুন, পাসওয়ার্ড বদলে থাকলে এখানে নতুনটা দিন।');
        }
        $jar = $this->cookies_from($login, $jar);
        // Steadfast may ask the merchant to change the password; the session still works.
        if (stripos($location, 'password/change') !== false) update_option('rhr_iot_sf_password_notice', 1, false);
        else delete_option('rhr_iot_sf_password_notice');
        set_transient('rhr_iot_steadfast_cookies', $jar, 2 * HOUR_IN_SECONDS);
        return $jar;
    }

    /** Pathao merchant API token (client id + secret + merchant login), cached. */
    private function pathao_api_token($s, $fresh = false) {
        $token = $fresh ? '' : get_transient('rhr_iot_pathao_api_token');
        if ($token) return $token;
        $res = wp_remote_post('https://api-hermes.pathao.com/aladdin/api/v1/issue-token', array(
            'timeout' => 20,
            'headers' => array('Content-Type' => 'application/json', 'Accept' => 'application/json'),
            'body' => wp_json_encode(array('client_id' => $s['pathao_client_id'], 'client_secret' => RHR_IOT_Security::decrypt($s['pathao_client_secret']), 'username' => $s['pathao_email'], 'password' => RHR_IOT_Security::decrypt($s['pathao_password']), 'grant_type' => 'password')),
        ));
        if ($err = $this->http_error($res)) return new WP_Error('pathao', 'Pathao API: ' . $err);
        $data = json_decode(wp_remote_retrieve_body($res), true);
        $token = is_array($data) ? trim((string) ($data['access_token'] ?? '')) : '';
        if ($token === '') return new WP_Error('pathao', 'Pathao API: Client ID / Client Secret / লগইন মিলছে না।');
        $ttl = isset($data['expires_in']) ? max(300, min(5 * DAY_IN_SECONDS, (int) $data['expires_in'] - 300)) : DAY_IN_SECONDS;
        set_transient('rhr_iot_pathao_api_token', $token, $ttl);
        return $token;
    }

    private function pathao_token($s, $fresh = false) {
        if (!empty($s['pathao_client_id']) && !empty($s['pathao_client_secret'])) {
            $api = $this->pathao_api_token($s, $fresh);
            if (!is_wp_error($api)) return $api;
        }
        $token = $fresh ? '' : get_transient('rhr_iot_pathao_token');
        if ($token) return $token;
        $res = wp_remote_post('https://merchant.pathao.com/api/v1/login', array(
            'timeout' => 20,
            'headers' => array('Content-Type' => 'application/json', 'Accept' => 'application/json', 'User-Agent' => self::UA),
            'body' => wp_json_encode(array('username' => $s['pathao_email'], 'password' => RHR_IOT_Security::decrypt($s['pathao_password']))),
        ));
        if ($err = $this->http_error($res)) return new WP_Error('pathao', 'Pathao: ' . $err);
        $data = json_decode(wp_remote_retrieve_body($res), true);
        $token = is_array($data) ? trim((string) ($data['access_token'] ?? '')) : '';
        if ($token === '') return new WP_Error('pathao', 'Pathao লগইন ব্যর্থ। ইমেইল/পাসওয়ার্ড চেক করুন।');
        $ttl = isset($data['expires_in']) ? max(300, min(DAY_IN_SECONDS, (int) $data['expires_in'] - 120)) : 50 * MINUTE_IN_SECONDS;
        set_transient('rhr_iot_pathao_token', $token, $ttl);
        return $token;
    }

    private function check_pathao($local, $s, $retry = true) {
        $token = $this->pathao_token($s, !$retry);
        if (is_wp_error($token)) return array('error' => $token->get_error_message());
        $res = wp_remote_post('https://merchant.pathao.com/api/v1/user/success', array(
            'timeout' => 20,
            'headers' => array('Content-Type' => 'application/json', 'Accept' => 'application/json', 'Authorization' => 'Bearer ' . $token, 'User-Agent' => self::UA),
            'body' => wp_json_encode(array('phone' => $local)),
        ));
        if ($err = $this->http_error($res)) return array('error' => 'Pathao: ' . $err);
        $code = (int) wp_remote_retrieve_response_code($res);
        if ($code === 401 || $code === 403) {
            delete_transient('rhr_iot_pathao_token');
            delete_transient('rhr_iot_pathao_api_token');
            if ($retry) return $this->check_pathao($local, $s, false);
            return array('error' => 'Pathao টোকেন বাতিল হয়েছে। আবার চেষ্টা করুন।');
        }
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($data) || !isset($data['data'])) return array('error' => 'Pathao থেকে ডাটা পাওয়া যায়নি (HTTP ' . $code . ')।');
        $c = isset($data['data']['customer']) ? $data['data']['customer'] : $data['data'];
        $success = (int) ($c['successful_delivery'] ?? 0);
        $total = (int) ($c['total_delivery'] ?? 0);
        $cancel = max(0, $total - $success);
        return array('success' => $success, 'cancel' => $cancel, 'total' => $total, 'ratio' => $total ? round($success / $total * 100, 1) : 0);
    }

    private function redx_token($s, $fresh = false) {
        $token = $fresh ? '' : get_transient('rhr_iot_redx_token');
        if ($token) return $token;
        $login_phone = RHR_IOT_Security::bd_local($s['redx_phone']);
        if ($login_phone === '') return new WP_Error('redx', 'RedX লগইন নাম্বার সঠিক নয় (01XXXXXXXXX)।');
        $res = wp_remote_post('https://api.redx.com.bd/v4/auth/login', array(
            'timeout' => 20,
            'headers' => array('Content-Type' => 'application/json', 'Accept' => 'application/json, text/plain, */*', 'User-Agent' => self::UA),
            'body' => wp_json_encode(array('phone' => '88' . $login_phone, 'password' => RHR_IOT_Security::decrypt($s['redx_password']))),
        ));
        if ($err = $this->http_error($res)) return new WP_Error('redx', 'RedX: ' . $err);
        $data = json_decode(wp_remote_retrieve_body($res), true);
        $token = is_array($data) ? (string) ($data['data']['accessToken'] ?? '') : '';
        if ($token === '') return new WP_Error('redx', 'RedX লগইন ব্যর্থ। নাম্বার/পাসওয়ার্ড চেক করুন।');
        set_transient('rhr_iot_redx_token', $token, 50 * MINUTE_IN_SECONDS);
        return $token;
    }

    private function check_redx($local, $s, $retry = true) {
        $has_login = $s['redx_phone'] !== '' && $s['redx_password'] !== '';
        if ($retry && !empty($s['redx_api_token'])) {
            $r = $this->redx_rate($local, RHR_IOT_Security::decrypt($s['redx_api_token']));
            if (empty($r['error']) || !$has_login) return $r;
        }
        if (!$has_login) return array('error' => 'RedX লগইন দেওয়া নেই।');
        $token = $this->redx_token($s, !$retry);
        if (is_wp_error($token)) return array('error' => $token->get_error_message());
        $res = wp_remote_get(add_query_arg('phoneNumber', '88' . $local, 'https://redx.com.bd/api/redx_se/admin/parcel/customer-success-return-rate'), array(
            'timeout' => 20,
            'headers' => array('Accept' => 'application/json, text/plain, */*', 'Authorization' => 'Bearer ' . $token, 'User-Agent' => self::UA),
        ));
        if ($err = $this->http_error($res)) return array('error' => 'RedX: ' . $err);
        $code = (int) wp_remote_retrieve_response_code($res);
        if ($code === 401) {
            delete_transient('rhr_iot_redx_token');
            if ($retry) return $this->check_redx($local, $s, false);
            return array('error' => 'RedX টোকেন বাতিল হয়েছে।');
        }
        if ($code === 429) return array('error' => 'RedX লিমিট হিট করেছে, ১ মিনিট পর চেষ্টা করুন।');
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($data) || !isset($data['data'])) return array('error' => 'RedX থেকে ডাটা পাওয়া যায়নি (HTTP ' . $code . ')।');
        $success = (int) ($data['data']['deliveredParcels'] ?? 0);
        $total = (int) ($data['data']['totalParcels'] ?? 0);
        $cancel = max(0, $total - $success);
        return array('success' => $success, 'cancel' => $cancel, 'total' => $total, 'ratio' => $total ? round($success / $total * 100, 1) : 0);
    }

    /** RedX customer success rate with a given bearer token (API token or login token). */
    private function redx_rate($local, $token) {
        $res = wp_remote_get(add_query_arg('phoneNumber', '88' . $local, 'https://redx.com.bd/api/redx_se/admin/parcel/customer-success-return-rate'), array(
            'timeout' => 20,
            'headers' => array('Accept' => 'application/json, text/plain, */*', 'Authorization' => 'Bearer ' . $token, 'API-ACCESS-TOKEN' => 'Bearer ' . $token, 'User-Agent' => self::UA),
        ));
        if ($err = $this->http_error($res)) return array('error' => 'RedX: ' . $err);
        $code = (int) wp_remote_retrieve_response_code($res);
        if ($code === 401 || $code === 403) return array('error' => 'RedX API token দিয়ে সাকসেস রেট দেখা যাচ্ছে না (HTTP ' . $code . ')। RedX লগইন দিন।');
        if ($code === 429) return array('error' => 'RedX লিমিট হিট করেছে, ১ মিনিট পর চেষ্টা করুন।');
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($data) || !isset($data['data'])) return array('error' => 'RedX থেকে ডাটা পাওয়া যায়নি (HTTP ' . $code . ')।');
        $success = (int) ($data['data']['deliveredParcels'] ?? 0);
        $total = (int) ($data['data']['totalParcels'] ?? 0);
        return array('success' => $success, 'cancel' => max(0, $total - $success), 'total' => $total, 'ratio' => $total ? round($success / $total * 100, 1) : 0, 'via' => 'api');
    }

    /* ======================= Orders ======================= */

    public function schedule_order_check($order_id) {
        $s = RHR_IOT_Security::settings();
        if (empty($s['courier_enabled']) || empty($s['courier_auto_order']) || !$this->any_configured()) return;
        if (function_exists('as_enqueue_async_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('rhr_iot_courier_order_check', array((int) $order_id), 'rhr-iot')) {
                as_enqueue_async_action('rhr_iot_courier_order_check', array((int) $order_id), 'rhr-iot');
            }
        } elseif (!wp_next_scheduled('rhr_iot_courier_order_check', array((int) $order_id))) {
            wp_schedule_single_event(time() + 5, 'rhr_iot_courier_order_check', array((int) $order_id));
        }
    }

    public function schedule_order_check_object($order) {
        if ($order instanceof WC_Order) $this->schedule_order_check($order->get_id());
    }

    public function check_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) return;
        $this->auto_mode = true;
        $res = $this->check($order->get_billing_phone());
        $this->auto_mode = false;
        if (empty($res['error'])) $this->save_to_order($order, $res);
    }

    public function save_to_order($order, $res) {
        $order->update_meta_data('_rhr_iot_courier_ratio', (string) $res['ratio']);
        $order->update_meta_data('_rhr_iot_courier_total', (string) $res['total']);
        $order->update_meta_data('_rhr_iot_courier_risk', (string) $res['risk']);
        $order->save_meta_data();
    }

    public function add_column($columns) {
        if (empty(RHR_IOT_Security::settings()['courier_enabled'])) return $columns;
        $new = array();
        foreach ($columns as $k => $v) {
            $new[$k] = $v;
            if ($k === 'order_status') $new['rhr_courier'] = 'Courier Score';
        }
        if (!isset($new['rhr_courier'])) $new['rhr_courier'] = 'Courier Score';
        return $new;
    }

    public function render_column_legacy($column, $post_id) {
        if ($column !== 'rhr_courier') return;
        $order = wc_get_order($post_id);
        if ($order) echo $this->order_cell($order); // phpcs:ignore -- escaped inside.
    }

    public function render_column_hpos($column, $order) {
        if ($column !== 'rhr_courier') return;
        if (!$order instanceof WC_Order) $order = wc_get_order($order);
        if ($order) echo $this->order_cell($order); // phpcs:ignore -- escaped inside.
    }

    private function order_cell($order) {
        $phone = $order->get_billing_phone();
        if (RHR_IOT_Security::bd_local($phone) === '') return '<span class="rhr-muted">—</span>';
        $cached = $this->cached($phone);
        if ($cached) return '<div class="rhr-cell-courier">' . $this->badge_html($cached, true) . '</div>';
        $auto = !empty(RHR_IOT_Security::settings()['courier_auto_list']) && $this->any_configured();
        if ($auto) return '<div class="rhr-cell-courier rhr-courier-auto" data-phone="' . esc_attr($phone) . '" data-order="' . (int) $order->get_id() . '"><span class="rhr-score rhr-score-loading"><b><span class="rhr-spin"></span></b><small>Checking…</small></span></div>';
        return '<div class="rhr-cell-courier">' . $this->check_button($phone, $order->get_id()) . '</div>';
    }

    public function meta_box() {
        $screens = array('shop_order');
        if (function_exists('wc_get_page_screen_id')) $screens[] = wc_get_page_screen_id('shop-order');
        foreach (array_unique($screens) as $screen) {
            add_meta_box('rhr-iot-courier', 'Courier Success Rate (RHR)', array($this, 'render_meta_box'), $screen, 'side', 'high');
        }
    }

    public function render_meta_box($post_or_order) {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order(is_object($post_or_order) && isset($post_or_order->ID) ? $post_or_order->ID : 0);
        if (!$order) return;
        $phone = $order->get_billing_phone();
        echo '<div class="rhr-iot-metabox" id="rhr-courier-mb">';
        if (RHR_IOT_Security::bd_local($phone) === '') { echo '<p>বাংলাদেশি মোবাইল নাম্বার পাওয়া যায়নি।</p></div>'; return; }
        $cached = $this->cached($phone);
        if ($cached) echo $this->full_html($cached, true); // phpcs:ignore
        else echo '<p class="rhr-muted">এই নাম্বারের কুরিয়ার ডাটা এখনো চেক করা হয়নি।</p>';
        echo '<p><button type="button" class="button button-primary rhr-courier-check" data-phone="' . esc_attr($phone) . '" data-order="' . (int) $order->get_id() . '" data-mode="full" data-force="1" data-target="#rhr-courier-mb">' . ($cached ? 'Re-check now' : 'Check success rate') . '</button></p>';
        echo '</div>';
    }

    /* ======================= AJAX ======================= */

    public function ajax_check() {
        if (!RHR_IOT_Security::admin_can_manage()) wp_send_json_error(array('message' => 'Permission denied.'), 403);
        check_ajax_referer('rhr_iot_admin_ajax', 'nonce');
        $phone = isset($_POST['phone']) ? RHR_IOT_Security::clean_phone(wp_unslash($_POST['phone'])) : '';
        $force = !empty($_POST['force']);
        $mode = isset($_POST['mode']) && $_POST['mode'] === 'full' ? 'full' : 'badge';
        $this->auto_mode = !empty($_POST['auto']);
        $res = $this->check($phone, $force);
        $this->auto_mode = false;
        if (!empty($res['error'])) wp_send_json_error(array('message' => $res['error'], 'button' => $this->check_button($phone, isset($_POST['order']) ? absint($_POST['order']) : 0)));
        $order_id = isset($_POST['order']) ? absint($_POST['order']) : 0;
        if ($order_id && ($order = wc_get_order($order_id))) $this->save_to_order($order, $res);
        $html = $mode === 'full' ? $this->full_html($res, $order_id > 0) : $this->badge_html($res, true);
        if ($mode === 'full' && $order_id) {
            $html .= '<p><button type="button" class="button rhr-courier-check" data-phone="' . esc_attr($phone) . '" data-order="' . (int) $order_id . '" data-mode="full" data-force="1" data-target="#rhr-courier-mb">Re-check now</button></p>';
        }
        wp_send_json_success(array('html' => $html, 'ratio' => $res['ratio'], 'risk' => $res['risk']));
    }

    /* ======================= Rendering ======================= */

    public static function risk_label($risk) {
        $map = array('safe' => 'নিরাপদ', 'medium' => 'মাঝারি ঝুঁকি', 'risky' => 'উচ্চ ঝুঁকি', 'new' => 'নতুন কাস্টমার', 'unknown' => 'চেক করা যায়নি');
        return isset($map[$risk]) ? $map[$risk] : $risk;
    }

    public function check_button($phone, $order_id = 0, $label = 'Check') {
        return '<button type="button" class="rhr-btn-mini rhr-courier-check" data-phone="' . esc_attr($phone) . '" data-order="' . (int) $order_id . '" data-mode="badge">'
            . '<svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5l-8-3zm-1.2 14.2-3.5-3.5 1.4-1.4 2.1 2.1 4.9-4.9 1.4 1.4-6.3 6.3z"/></svg>'
            . esc_html($label) . '</button>';
    }

    public function badge_html($r, $with_recheck = false) {
        $risk = esc_attr($r['risk']);
        $txt = $r['total'] > 0 ? esc_html($r['ratio'] . '%') : ($r['risk'] === 'unknown' ? 'Error' : 'New');
        $approx = false; foreach ((array) ($r['couriers'] ?? array()) as $c) if (!empty($c['approx']) && empty($c['error'])) $approx = true;
        $sub = $r['total'] > 0 ? esc_html(($approx ? '≈' : '') . (int) $r['success'] . '/' . (int) $r['total'] . ' delivered') : ($r['risk'] === 'unknown' ? 'আবার চেক করুন' : esc_html('No parcel history'));
        $title = esc_attr(self::risk_label($r['risk']) . ($r['basis'] === 'store' ? ' (store history)' : '') . (!empty($r['errors']) ? ' — Error: ' . implode(', ', $r['errors']) : ''));
        $chips = '';
        $short = array('steadfast' => 'SF', 'pathao' => 'PT', 'redx' => 'RX', 'paperfly' => 'PF', 'carrybee' => 'CB', 'parceldex' => 'PD', 'courierfast' => 'CF');
        foreach ((array) ($r['couriers'] ?? array()) as $id => $c) {
            if (empty($c['configured']) || !empty($c['hidden_in_sum'])) continue;
            if (!in_array($id, array('steadfast', 'pathao', 'redx'), true) && empty($c['total'])) continue;
            $lab = $short[$id] ?? strtoupper(substr($id, 0, 2));
            if ($c['error'] !== '') { $chips .= '<i class="rhr-cc rhr-cc-err" title="' . esc_attr($c['label'] . ': ' . $c['error']) . '">' . esc_html($lab) . ' !</i>'; continue; }
            $v = $c['total'] ? (int) $c['success'] . '/' . (int) $c['total'] : '0';
            if (!empty($c['approx'])) $v = $c['total'] ? $c['ratio'] . '%' : '0';
            $cls = !$c['total'] ? 'zero' : ($c['ratio'] >= 80 ? 'ok' : ($c['ratio'] >= 50 ? 'mid' : 'bad'));
            $chips .= '<i class="rhr-cc rhr-cc-' . $cls . '" title="' . esc_attr($c['label'] . ': ' . ($c['total'] ? $c['ratio'] . '% (' . (int) $c['success'] . ' delivered, ' . (int) $c['cancel'] . ' return)' : 'কোনো পার্সেল নেই')) . '">' . esc_html($lab) . ' ' . esc_html($v) . '</i>';
        }
        $html = '<span class="rhr-score rhr-score-' . $risk . '" title="' . $title . '"><b>' . $txt . '</b><small>' . $sub . '</small>' . ($chips ? '<span class="rhr-cc-row">' . $chips . '</span>' : '') . '</span>';
        if ($with_recheck) {
            $html .= '<button type="button" class="rhr-recheck rhr-courier-check" data-phone="' . esc_attr($r['phone']) . '" data-mode="badge" data-force="1" title="Re-check" aria-label="Re-check">↻</button>';
        }
        return $html;
    }

    public function full_html($r, $compact = false) {
        $deg = $r['total'] > 0 ? round($r['ratio'] * 3.6) : 0;
        $risk = esc_attr($r['risk']);
        ob_start();
        ?>
        <div class="rhr-courier-result rhr-risk-<?php echo $risk; ?><?php echo $compact ? ' is-compact' : ''; ?>">
            <div class="rhr-courier-summary">
                <div class="rhr-ring" style="--deg:<?php echo (int) $deg; ?>deg"><div><b><?php echo $r['total'] > 0 ? esc_html($r['ratio']) . '%' : 'New'; ?></b><span>Success</span></div></div>
                <div class="rhr-courier-summary-text">
                    <span class="rhr-risk-pill rhr-score-<?php echo $risk; ?>"><?php echo esc_html(self::risk_label($r['risk'])); ?></span>
                    <h3><?php echo esc_html($r['phone']); ?></h3>
                    <div class="rhr-courier-mini">
                        <span><b><?php echo (int) $r['total']; ?></b> মোট পার্সেল</span>
                        <span class="ok"><b><?php echo (int) $r['success']; ?></b> ডেলিভারড</span>
                        <span class="bad"><b><?php echo (int) $r['cancel']; ?></b> ক্যান্সেল/রিটার্ন</span>
                    </div>
                    <small class="rhr-muted"><?php echo $r['basis'] === 'error' ? 'কানেক্ট করা কুরিয়ার থেকে ডাটা আনা যায়নি (নিচে কারণ দেখুন)।' : ($r['basis'] === 'store' ? 'কুরিয়ার কানেক্ট করা নেই, তাই আপনার স্টোরের অর্ডার হিস্টোরি দিয়ে হিসাব।' : 'Steadfast, Pathao ও RedX এর ডাটা মিলিয়ে হিসাব।'); ?>
                    <?php echo !empty($r['checked_ts']) ? ' · ' . esc_html(human_time_diff((int) $r['checked_ts']) . ' আগে চেক করা') : ''; ?></small>
                </div>
            </div>
            <div class="rhr-courier-grid">
                <?php foreach ($r['couriers'] as $id => $c) : ?>
                    <div class="rhr-courier-card rhr-c-<?php echo esc_attr($id); ?>">
                        <div class="rhr-courier-card-head"><strong><?php echo esc_html($c['label']); ?></strong>
                            <?php if (!$c['configured']) : ?><span class="rhr-muted">Not connected</span>
                            <?php elseif ($c['error'] !== '') : ?><span class="rhr-err">Error</span>
                            <?php else : ?><span class="rhr-pct"><?php echo $c['total'] ? esc_html($c['ratio']) . '%' : '—'; ?></span><?php endif; ?>
                        </div>
                        <?php if ($c['configured'] && $c['error'] === '') : ?>
                            <div class="rhr-bar"><i style="width:<?php echo $c['total'] ? (float) $c['ratio'] : 0; ?>%"></i></div>
                            <?php if (!empty($c['approx'])) : ?><div class="rhr-courier-nums"><span>Parcels <b><?php echo esc_html($c['range']); ?></b></span><span class="rhr-muted">Steadfast API (আনুমানিক সংখ্যা)</span></div><?php else : ?>
                            <div class="rhr-courier-nums"><span>Total <b><?php echo (int) $c['total']; ?></b></span><span class="ok">Success <b><?php echo (int) $c['success']; ?></b></span><span class="bad">Cancel <b><?php echo (int) $c['cancel']; ?></b></span></div><?php endif; ?>
                            <?php if (!empty($c['reports'])) : ?><div class="rhr-err">⚠ <?php echo (int) $c['reports']; ?> fraud report</div><?php endif; ?>
                        <?php elseif ($c['configured']) : ?>
                            <p class="rhr-err-text"><?php echo esc_html($c['error']); ?></p>
                        <?php else : ?>
                            <p class="rhr-muted">Courier Check ট্যাবে লগইন দিন।</p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <div class="rhr-courier-card rhr-c-store">
                    <div class="rhr-courier-card-head"><strong>আপনার স্টোর</strong><span class="rhr-pct"><?php echo (int) $r['store']['orders']; ?> অর্ডার</span></div>
                    <div class="rhr-courier-nums"><span class="ok">Completed <b><?php echo (int) $r['store']['success']; ?></b></span><span class="bad">Cancel <b><?php echo (int) $r['store']['cancel']; ?></b></span><span>Running <b><?php echo (int) $r['store']['pending']; ?></b></span></div>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}

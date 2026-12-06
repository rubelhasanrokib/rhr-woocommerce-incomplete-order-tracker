<?php
defined('ABSPATH') || exit;

final class RHR_IOT_Tracker {
    private static $instance;
    private $cookie_name = 'rhr_iot_visitor';

    /** Order statuses that mean "not a real order yet". */
    private $ignored_statuses = array('checkout-draft', 'auto-draft', 'trash');

    public static function instance() {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('wp_enqueue_scripts', array($this, 'enqueue'), 5);
        add_action('wp_ajax_rhr_iot_capture', array($this, 'capture'));
        add_action('wp_ajax_nopriv_rhr_iot_capture', array($this, 'capture'));
        add_action('wp_ajax_rhr_iot_check_block', array($this, 'check_block_ajax'));
        add_action('wp_ajax_nopriv_rhr_iot_check_block', array($this, 'check_block_ajax'));
        add_action('wp_ajax_rhr_iot_nonce', array($this, 'fresh_nonce'));
        add_action('wp_ajax_nopriv_rhr_iot_nonce', array($this, 'fresh_nonce'));

        add_action('woocommerce_checkout_create_order', array($this, 'save_order_identity'), 20, 2);
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'save_store_api_order_identity'), 20, 1);

        // Every way an order can be placed removes the matching incomplete lead.
        add_action('woocommerce_checkout_order_processed', array($this, 'order_placed_classic'), 30, 3);
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'order_placed_object'), 30, 1);
        add_action('woocommerce_new_order', array($this, 'order_placed_new'), 30, 2);
        add_action('woocommerce_thankyou', array($this, 'thankyou'), 5, 1);
        add_action('woocommerce_order_status_changed', array($this, 'order_status_changed'), 20, 4);
        add_action('woocommerce_payment_complete', array($this, 'payment_complete'), 20, 1);
    }

    public function enqueue() {
        $settings = RHR_IOT_Security::settings();
        if (empty($settings['tracker_enabled']) && empty($settings['blocker_enabled'])) return;
        $is_thankyou = (function_exists('is_order_received_page') && is_order_received_page()) || isset($_GET['wcf-order']) || isset($_GET['wcf-key']);
        if ($is_thankyou) {
            // Thank-you page: never capture, only clear the browser's lead state.
            wp_enqueue_script('rhr-iot-tracker', RHR_IOT_URL . 'assets/js/tracker.js', array(), RHR_IOT_VERSION, true);
            wp_localize_script('rhr-iot-tracker', 'RHR_IOT', array('ajaxUrl' => admin_url('admin-ajax.php'), 'orderReceived' => true));
            return;
        }

        wp_enqueue_script('rhr-iot-tracker', RHR_IOT_URL . 'assets/js/tracker.js', array(), RHR_IOT_VERSION, true);
        wp_localize_script('rhr-iot-tracker', 'RHR_IOT', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('rhr_iot_capture'),
            'blockerEnabled' => !empty($settings['blocker_enabled']),
            'trackerEnabled' => !empty($settings['tracker_enabled']),
            'bdPhoneOnly' => !empty($settings['valid_bd_phone']),
            // Deliberately do not inject a visitor token into cached HTML.
            // tracker.js creates/reads the token client-side so page caching cannot
            // accidentally share one browser identity between visitors.
        ));
        wp_enqueue_style('rhr-iot-frontend', RHR_IOT_URL . 'assets/css/frontend.css', array(), RHR_IOT_VERSION);
    }

    /** Uncached endpoint: lets cached pages fetch a fresh nonce. */
    public function fresh_nonce() {
        nocache_headers();
        wp_send_json_success(array('nonce' => wp_create_nonce('rhr_iot_capture')));
    }

    public function ensure_visitor_token() {
        if (!empty($_COOKIE[$this->cookie_name])) {
            $token = sanitize_text_field(wp_unslash($_COOKIE[$this->cookie_name]));
            if (preg_match('/^[a-f0-9]{64}$/', $token)) return $token;
        }
        try {
            $token = bin2hex(random_bytes(32));
        } catch (Throwable $e) {
            $token = substr(hash('sha256', wp_generate_uuid4() . wp_salt('auth')), 0, 64);
        }
        $this->set_visitor_cookie($token);
        return $token;
    }

    private function set_visitor_cookie($token) {
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || headers_sent()) return;
        setcookie($this->cookie_name, $token, array(
            'expires' => time() + YEAR_IN_SECONDS,
            'path' => '/',
            'domain' => defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '',
            'secure' => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ));
        $_COOKIE[$this->cookie_name] = $token;
    }

    private function post($key, $type = 'text') {
        if (!isset($_POST[$key])) return '';
        $v = wp_unslash($_POST[$key]);
        if (is_array($v)) return '';
        if ($type === 'textarea') return sanitize_textarea_field($v);
        if ($type === 'url') return esc_url_raw($v);
        return sanitize_text_field($v);
    }

    public function capture() {
        if (!RHR_IOT_Security::public_request_ok('rhr_iot_capture')) {
            wp_send_json_error(array('message' => 'Security check failed.', 'code' => 'nonce'), 403);
        }
        $s = RHR_IOT_Security::settings();
        if (empty($s['tracker_enabled'])) wp_send_json_success(array('saved' => false));
        if (!function_exists('WC')) wp_send_json_error(array('message' => 'WooCommerce unavailable.'), 400);
        if (!empty($s['ignore_admins']) && is_user_logged_in() && RHR_IOT_Security::admin_can_manage()) {
            wp_send_json_success(array('saved' => false, 'reason' => 'admin_ignored'));
        }
        if (RHR_IOT_Security::rate_limited('cap', 120, 600)) {
            wp_send_json_success(array('saved' => false, 'reason' => 'rate_limited'));
        }

        if (function_exists('wc_load_cart')) {
            try {
                if (!WC()->session || !WC()->cart) wc_load_cart();
            } catch (Throwable $e) {}
        }

        $name = $this->post('name');
        $phone = RHR_IOT_Security::clean_phone($this->post('phone'));
        $email = sanitize_email($this->post('email'));
        $billing = $this->post('billing_address', 'textarea');
        $shipping = $this->post('shipping_address', 'textarea');
        $address = $billing !== '' ? $billing : $shipping;

        // ---- Phone is the identity of a lead. Validate it first. ----
        $phone_key = RHR_IOT_Security::phone_key($phone);
        if (!empty($s['valid_bd_phone'])) {
            $local = RHR_IOT_Security::bd_local($phone);
            if ($local === '') wp_send_json_success(array('saved' => false, 'reason' => 'invalid_phone'));
            $phone = $local;
        } elseif (strlen(preg_replace('/\D+/', '', $phone)) < 8) {
            wp_send_json_success(array('saved' => false, 'reason' => 'invalid_phone'));
        }

        $rule = in_array($s['capture_rule'], array('phone', 'phone_name', 'phone_name_address'), true) ? $s['capture_rule'] : 'phone';
        if (($rule === 'phone_name' || $rule === 'phone_name_address') && $name === '') {
            wp_send_json_success(array('saved' => false, 'reason' => 'name_required'));
        }
        if ($rule === 'phone_name_address' && $address === '') {
            wp_send_json_success(array('saved' => false, 'reason' => 'address_required'));
        }

        $visitor = $this->post('visitor_token');
        if (!preg_match('/^[a-f0-9]{64}$/', $visitor)) $visitor = $this->ensure_visitor_token();
        else $this->set_visitor_cookie($visitor);
        $visitor_hash = RHR_IOT_Security::hash_value($visitor);

        // A purchase has just been made by this browser / phone: never re-create a lead.
        if ($this->recently_ordered($visitor_hash, $phone_key)) {
            wp_send_json_success(array('saved' => false, 'reason' => 'already_ordered'));
        }

        // Customers who already ordered are blocked from ordering again; they are not leads.
        if (!empty($s['blocker_enabled'])) {
            $fp = $this->post('device_fingerprint');
            if (RHR_IOT_Blocker::instance()->find_block_id($phone, $visitor, $fp, 0, null)) {
                wp_send_json_success(array('saved' => false, 'reason' => 'blocked_customer'));
            }
        }

        $session = $this->get_session_token($visitor);
        $cart = array();
        $cart_total = 0.0;
        if (WC()->cart && is_object(WC()->cart)) {
            try {
                foreach (WC()->cart->get_cart() as $item) {
                    $product = isset($item['data']) && is_object($item['data']) ? $item['data'] : false;
                    if (!$product || !method_exists($product, 'get_id')) continue;
                    $cart[] = array(
                        'product_id' => (int) $product->get_id(),
                        'name' => sanitize_text_field($product->get_name()),
                        'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                        'price' => (float) $product->get_price(),
                    );
                }
                $cart_total = (float) WC()->cart->get_total('edit');
            } catch (Throwable $e) {}
        }

        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        $dev = RHR_IOT_Security::device_info($ua);
        $referrer = $this->post('referrer', 'url');
        $utm_source = $this->post('utm_source');
        $click_ids = $this->post('click_ids');

        $now = current_time('mysql', true);
        $data = array(
            'session_token' => $session,
            'visitor_token_hash' => $visitor_hash,
            'visitor_token' => '',
            'name' => $name,
            'phone' => $phone,
            'phone_key' => $phone_key,
            'email' => $email,
            'billing_address' => $billing,
            'shipping_address' => $shipping,
            'cart_data' => wp_json_encode($cart),
            'total' => $cart_total,
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '',
            'checkout_url' => $this->post('checkout_url', 'url') ?: esc_url_raw(wp_get_referer() ?: home_url('/')),
            'source' => RHR_IOT_Security::classify_source($utm_source, $referrer, $click_ids),
            'utm_medium' => substr($this->post('utm_medium'), 0, 100),
            'utm_campaign' => substr($this->post('utm_campaign'), 0, 190),
            'referrer' => $referrer,
            'landing_url' => $this->post('landing_url', 'url'),
            'device' => $dev['device'],
            'browser' => $dev['browser'],
            'ip_address' => RHR_IOT_Security::client_ip(),
            'status' => 'incomplete',
            'last_activity' => $now,
            'updated_at' => $now,
        );

        $id = $this->upsert($data);
        if (!$id) wp_send_json_error(array('message' => 'Could not save checkout information.'), 500);
        // The order may have been placed while this request was running: never keep a buyer.
        if ($this->recently_ordered($visitor_hash, $phone_key)) {
            global $wpdb;
            $wpdb->delete(RHR_IOT_DB::incomplete_table(), array('id' => (int) $id, 'status' => 'incomplete'));
            wp_send_json_success(array('saved' => false, 'reason' => 'already_ordered'));
        }
        wp_send_json_success(array('saved' => true, 'id' => $id));
    }

    private function get_session_token($visitor) {
        try {
            if (function_exists('WC') && WC()->session && method_exists(WC()->session, 'get_customer_id')) {
                $customer_id = (string) WC()->session->get_customer_id();
                if ($customer_id !== '') return substr(hash('sha256', 'wc-session|' . $customer_id), 0, 64);
            }
        } catch (Throwable $e) {}
        return substr(hash('sha256', 'visitor-session|' . $visitor), 0, 64);
    }

    private function guard_key($value) {
        return 'rhr_iot_ord_' . substr(md5((string) $value), 0, 20);
    }

    private function remember_order($visitor_hash, $phone_key) {
        $ttl = 6 * HOUR_IN_SECONDS;
        if ($visitor_hash !== '') set_transient($this->guard_key('v' . $visitor_hash), 1, $ttl);
        if ($phone_key !== '') set_transient($this->guard_key('p' . $phone_key), 1, $ttl);
    }

    private function recently_ordered($visitor_hash, $phone_key) {
        if ($visitor_hash !== '' && get_transient($this->guard_key('v' . $visitor_hash))) return true;
        if ($phone_key !== '' && get_transient($this->guard_key('p' . $phone_key))) return true;
        return false;
    }

    private function upsert($data) {
        global $wpdb;
        $table = RHR_IOT_DB::incomplete_table();

        // Same browser first, then the same phone number (another browser/device).
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, source, phone_key FROM {$table} WHERE status = 'incomplete' AND visitor_token_hash = %s ORDER BY id DESC LIMIT 1",
            $data['visitor_token_hash']
        ), ARRAY_A);
        if (!$existing && $data['phone_key'] !== '') {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT id, source, phone_key FROM {$table} WHERE status = 'incomplete' AND phone_key = %s ORDER BY id DESC LIMIT 1",
                $data['phone_key']
            ), ARRAY_A);
        }

        $now = current_time('mysql', true);
        if ($existing) {
            $update = array();
            $always = array('cart_data', 'total', 'currency', 'last_activity', 'updated_at', 'device', 'browser', 'ip_address');
            foreach (array('session_token','name','phone','phone_key','email','billing_address','shipping_address','cart_data','total','currency','checkout_url','device','browser','ip_address','last_activity','updated_at') as $key) {
                if (!array_key_exists($key, $data)) continue;
                if ($data[$key] !== '' || in_array($key, $always, true)) $update[$key] = $data[$key];
            }
            // Keep empty carts from wiping a captured product list.
            if (isset($update['cart_data']) && $update['cart_data'] === '[]') { unset($update['cart_data'], $update['total']); }
            // First-touch attribution: keep the original source.
            if (empty($existing['source']) || $existing['source'] === 'Direct') {
                foreach (array('source','utm_medium','utm_campaign','referrer','landing_url') as $k) if (!empty($data[$k])) $update[$k] = $data[$k];
            }
            if ($data['phone_key'] !== '' && $data['phone_key'] !== $existing['phone_key']) {
                $update['prev_orders'] = $this->count_orders_by_phone($data['phone']);
            }
            if ($update) $wpdb->update($table, $update, array('id' => (int) $existing['id']));
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET capture_count = capture_count + 1 WHERE id = %d", (int) $existing['id']));
            return (int) $existing['id'];
        }

        $data['prev_orders'] = $this->count_orders_by_phone($data['phone']);
        $data['follow_status'] = 'new';
        $data['capture_count'] = 1;
        $data['created_at'] = $now;
        $data['updated_at'] = $now;
        $data['last_activity'] = $now;
        $ok = $wpdb->insert($table, $data);
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /** How many real orders this phone placed before (repeat customer signal). */
    public function count_orders_by_phone($phone) {
        if (!function_exists('wc_get_orders') || $phone === '') return 0;
        $ids = array();
        $key = RHR_IOT_Security::phone_key($phone);
        try {
            if ($key !== '') {
                $found = wc_get_orders(array('limit' => 50, 'return' => 'ids', 'status' => $this->real_statuses(),
                    'meta_query' => array(array('key' => '_rhr_iot_phone_key', 'value' => $key))));
                $ids = array_merge($ids, (array) $found);
            }
            foreach (RHR_IOT_Security::phone_variants($phone) as $variant) {
                $found = wc_get_orders(array('limit' => 50, 'return' => 'ids', 'status' => $this->real_statuses(), 'billing_phone' => $variant));
                $ids = array_merge($ids, (array) $found);
            }
        } catch (Throwable $e) {}
        return count(array_unique(array_map('intval', $ids)));
    }

    public function real_statuses() {
        $all = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : array('wc-pending','wc-processing','wc-on-hold','wc-completed','wc-cancelled','wc-refunded','wc-failed');
        return array_values(array_diff($all, array('wc-checkout-draft')));
    }

    public function save_order_identity($order, $data) {
        $this->save_identity_to_order($order);
    }

    public function save_store_api_order_identity($order) {
        if ($order instanceof WC_Order) {
            $this->save_identity_to_order($order);
            $order->save();
        }
    }

    private function save_identity_to_order($order) {
        if (!$order instanceof WC_Order) return;
        $visitor = isset($_COOKIE[$this->cookie_name]) ? sanitize_text_field(wp_unslash($_COOKIE[$this->cookie_name])) : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $visitor)) $visitor = $this->ensure_visitor_token();
        $visitor_hash = RHR_IOT_Security::hash_value($visitor);
        $order->update_meta_data('_rhr_iot_visitor_hash', $visitor_hash);
        $order->update_meta_data('_rhr_iot_created_by_plugin', '1');
        $phone = $order->get_billing_phone();
        if ($phone) $order->update_meta_data('_rhr_iot_phone_key', RHR_IOT_Security::phone_key($phone));

        // Store the browser/device fingerprint with the order so the blocker
        // can recognize the same browser even when a different phone is entered.
        $device_fp = RHR_IOT_Blocker::instance()->cookie_fingerprint();
        if (preg_match('/^[a-f0-9]{64}$/', $device_fp)) {
            $order->update_meta_data('_rhr_iot_device_fingerprint', $device_fp);
        }

        $session = $this->get_session_token($visitor);
        if ($session !== '') $order->update_meta_data('_rhr_iot_session_token', $session);

        // Protect against a capture request that lands after the order.
        $this->remember_order($visitor_hash, RHR_IOT_Security::phone_key($phone));
    }

    /* ---------- Purchase detection ---------- */

    public function order_placed_classic($order_id, $posted = array(), $order = null) {
        if (!$order instanceof WC_Order) $order = wc_get_order($order_id);
        if ($order instanceof WC_Order) { $this->handle_purchase($order); $this->block_after_order($order); }
    }

    public function order_placed_object($order) {
        if ($order instanceof WC_Order) { $this->handle_purchase($order); $this->block_after_order($order); }
    }

    /** Block a second order as soon as the first one is placed (any payment method / status). */
    private function block_after_order($order) {
        if (in_array($order->get_status(), array('failed', 'checkout-draft', 'auto-draft', 'trash'), true)) return;
        RHR_IOT_Blocker::instance()->create_block_from_order($order);
    }

    public function order_placed_new($order_id, $order = null) {
        $this->order_placed_id($order_id, $order);
    }

    public function order_placed_id($order_id, $order = null) {
        if (!$order instanceof WC_Order) $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if ($order instanceof WC_Order) $this->handle_purchase($order);
    }

    public function thankyou($order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if ($order instanceof WC_Order) { $this->handle_purchase($order); $this->block_after_order($order); }
    }

    public function order_status_changed($order_id, $old_status, $new_status, $order) {
        if (!$order instanceof WC_Order) return;
        $this->handle_purchase($order);
        // A failed online payment is not an order: let the customer try again.
        if ($new_status === 'failed') { RHR_IOT_Blocker::instance()->release_order($order->get_id()); return; }
        $accepted = array('processing', 'completed', 'on-hold', 'pending');
        if (in_array($new_status, $accepted, true) && $order->get_meta('_rhr_iot_manual_conversion', true) !== '1') RHR_IOT_Blocker::instance()->create_block_from_order($order);
    }

    public function payment_complete($order_id) {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) return;
        $this->handle_purchase($order);
        RHR_IOT_Blocker::instance()->create_block_from_order($order);
    }

    /**
     * A real order exists: every active incomplete lead of this customer leaves
     * the Incomplete list. Leads that were abandoned for longer than the
     * recovery window are kept as "Ordered later" (recovered) for reporting;
     * leads of a normal, uninterrupted checkout are simply removed.
     */
    public function handle_purchase($order) {
        if (!$order instanceof WC_Order) return;
        if (in_array($order->get_status(), $this->ignored_statuses, true)) return;
        if ($order->get_meta('_rhr_iot_manual_conversion', true) === '1') return;

        global $wpdb;
        $table = RHR_IOT_DB::incomplete_table();
        $visitor_hash = (string) $order->get_meta('_rhr_iot_visitor_hash', true);
        $session = (string) $order->get_meta('_rhr_iot_session_token', true);
        $phone_key = RHR_IOT_Security::phone_key($order->get_billing_phone());
        $email = sanitize_email($order->get_billing_email());

        $this->remember_order($visitor_hash, $phone_key);

        $where = array(); $vals = array();
        if ($visitor_hash !== '') { $where[] = 'visitor_token_hash = %s'; $vals[] = $visitor_hash; }
        if ($session !== '') { $where[] = 'session_token = %s'; $vals[] = $session; }
        if ($phone_key !== '') { $where[] = 'phone_key = %s'; $vals[] = $phone_key; }
        if ($email !== '' && $phone_key === '') { $where[] = 'LOWER(email) = LOWER(%s)'; $vals[] = $email; }
        if (!$where) return;

        $sql = "SELECT id, created_at, total FROM {$table} WHERE status = 'incomplete' AND (" . implode(' OR ', $where) . ')';
        $leads = $wpdb->get_results($wpdb->prepare($sql, $vals), ARRAY_A);
        if (!$leads) return;

        $created = $order->get_date_created();
        $order_ts = $created ? $created->getTimestamp() : time();
        $this->resolve_leads($leads, (int) $order->get_id(), $order_ts);
    }

    /**
     * Shared by live hooks and the background sync. A customer who purchased is
     * removed from the tracker completely (the order lives in WooCommerce > Orders).
     * Only a counter is kept so the dashboard can show "ordered later" recovery.
     */
    public function resolve_leads($leads, $order_id, $order_ts) {
        global $wpdb;
        $table = RHR_IOT_DB::incomplete_table();
        $window = max(0, (int) RHR_IOT_Security::settings()['recovery_window']) * MINUTE_IN_SECONDS;
        foreach ($leads as $lead) {
            $lead_ts = strtotime($lead['created_at'] . ' UTC');
            if ($window > 0 && $lead_ts && ($order_ts - $lead_ts) >= $window) {
                $total = isset($lead['total']) ? (float) $lead['total'] : (float) $wpdb->get_var($wpdb->prepare("SELECT total FROM {$table} WHERE id = %d", (int) $lead['id']));
                RHR_IOT_Security::add_stat('ordered', $total, $order_ts);
            }
            $wpdb->delete($table, array('id' => (int) $lead['id']), array('%d'));
        }
    }

    public function check_block_ajax() {
        if (!RHR_IOT_Security::public_request_ok('rhr_iot_capture')) wp_send_json_error(array('message' => 'Security check failed.', 'code' => 'nonce'), 403);
        if (empty(RHR_IOT_Security::settings()['blocker_enabled'])) wp_send_json_success(array('blocked' => false));
        $phone = RHR_IOT_Security::clean_phone($this->post('phone'));
        $visitor = $this->post('visitor_token');
        $device_fp = $this->post('device_fingerprint');
        if (!preg_match('/^[a-f0-9]{64}$/', $visitor) && !preg_match('/^[a-f0-9]{64}$/', $device_fp)) {
            wp_send_json_success(array('blocked' => false));
        }
        if (function_exists('wc_load_cart')) {
            try { if (!WC()->session || !WC()->cart) wc_load_cart(); } catch (Throwable $e) {}
        }
        $blocker = RHR_IOT_Blocker::instance();
        // Same person + same product (per Block scope) = blocked. Unblock in admin always wins.
        $id = $blocker->find_block_id($phone, $visitor, $device_fp, 0, null);
        if (!$id) wp_send_json_success(array('blocked' => false));
        // Informational only: attempts are counted when the order button is clicked.
        wp_send_json_success(array('blocked' => true, 'html' => $blocker->notice_html_public()));
    }
}

<?php
defined('ABSPATH') || exit;

/**
 * Repeat-order blocker.
 *
 * Every placed order creates one block row that remembers WHO ordered
 * (browser token, device fingerprint, phone, network) and WHAT was ordered
 * (products + categories). A new checkout is blocked only when the same
 * person tries to buy the same product again (or the same category / anything,
 * depending on the "Block scope" setting).
 */
final class RHR_IOT_Blocker {
    private static $instance;
    private $notified = false;
    private $matched_products = array();

    public static function instance() {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('wp_enqueue_scripts', array($this, 'enqueue'));
        // Classic WooCommerce / CartFlows checkout.
        add_action('woocommerce_checkout_process', array($this, 'classic_validate'), 1);
        add_action('woocommerce_after_checkout_validation', array($this, 'classic_after_validation'), 1, 2);
        // Hard guards: throwing here stops the order before payment.
        add_action('woocommerce_checkout_create_order', array($this, 'classic_order_guard'), 1, 2);
        add_action('woocommerce_checkout_order_processed', array($this, 'classic_processed_guard'), 1, 3);
        // WooCommerce Checkout Block / Store API.
        add_action('woocommerce_store_api_checkout_update_order_meta', array($this, 'blocks_order_guard'), 1, 1);
        add_filter('woocommerce_store_api_checkout_errors', array($this, 'blocks_validate'), 1, 2);
    }

    public function enqueue() {
        if (!empty(RHR_IOT_Security::settings()['blocker_enabled'])) {
            wp_enqueue_style('rhr-iot-frontend', RHR_IOT_URL . 'assets/css/frontend.css', array(), RHR_IOT_VERSION);
        }
    }

    /* ================================================================
     * Identity + product context
     * ================================================================ */

    private function cookie($name) {
        return isset($_COOKIE[$name]) ? sanitize_text_field(wp_unslash($_COOKIE[$name])) : '';
    }

    /** Raw device fingerprint from the request cookies (v2 strong, then legacy v1). */
    public function cookie_fingerprint() {
        foreach (array('rhr_iot_dfp2', 'rhr_iot_device_fp') as $c) {
            $v = $this->cookie($c);
            if (preg_match('/^[a-f0-9]{64}$/', $v)) return $v;
        }
        return '';
    }

    public static function ip_net($ip = null) {
        $ip = $ip === null ? RHR_IOT_Security::client_ip() : (string) $ip;
        if ($ip === '') return '';
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $p = explode('.', $ip);
            return $p[0] . '.' . $p[1] . '.' . $p[2];
        }
        $p = explode(':', $ip);
        return strtolower(implode(':', array_slice($p, 0, 3)));
    }

    /** Products + categories of one product id (variation aware). */
    private function product_terms($product_id, &$products, &$cats) {
        $product_id = (int) $product_id;
        if (!$product_id) return;
        $products[$product_id] = $product_id;
        $parent = (int) wp_get_post_parent_id($product_id);
        if ($parent && get_post_type($product_id) === 'product_variation') $products[$parent] = $parent;
        $base = ($parent && get_post_type($product_id) === 'product_variation') ? $parent : $product_id;
        $terms = wp_get_post_terms($base, 'product_cat', array('fields' => 'ids'));
        if (!is_wp_error($terms)) foreach ($terms as $t) $cats[(int) $t] = (int) $t;
    }

    public function cart_context() {
        $products = array(); $cats = array();
        try {
            if (function_exists('WC') && WC()->cart) {
                foreach (WC()->cart->get_cart() as $item) {
                    $this->product_terms($item['variation_id'] ?? 0, $products, $cats);
                    $this->product_terms($item['product_id'] ?? 0, $products, $cats);
                }
            }
        } catch (Throwable $e) {}
        return array('products' => array_values($products), 'cats' => array_values($cats));
    }

    public function order_context($order) {
        $products = array(); $cats = array(); $names = array();
        if ($order instanceof WC_Order) {
            foreach ($order->get_items() as $item) {
                if (!is_object($item) || !method_exists($item, 'get_product_id')) continue;
                $this->product_terms($item->get_variation_id(), $products, $cats);
                $this->product_terms($item->get_product_id(), $products, $cats);
                $names[] = $item->get_name();
            }
        }
        if (!$products) {
            $cart = $this->cart_context();
            $products = array_combine($cart['products'], $cart['products']) ?: array();
            $cats = array_combine($cart['cats'], $cart['cats']) ?: array();
        }
        return array('products' => array_values($products), 'cats' => array_values($cats), 'names' => $names);
    }

    private static function id_list($ids) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
        return $ids ? ',' . implode(',', $ids) . ',' : '';
    }

    private static function parse_list($str) {
        return array_values(array_filter(array_map('intval', explode(',', (string) $str))));
    }

    /* ================================================================
     * Matching
     * ================================================================ */

    /**
     * @param string $phone   Phone typed in checkout (any format).
     * @param string $visitor Raw browser token.
     * @param string $fp      Raw device fingerprint.
     * @param int    $exclude_order Order that is being placed right now.
     * @param array|null $ctx Products/categories in the current checkout; null = read the cart.
     * @return int|false Block row id.
     */
    public function find_block_id($phone = '', $visitor = '', $fp = '', $exclude_order = 0, $ctx = null) {
        global $wpdb;
        $s = RHR_IOT_Security::settings();
        if (empty($s['blocker_enabled'])) return false;
        if (!empty($s['ignore_admins']) && is_user_logged_in() && RHR_IOT_Security::admin_can_manage()) return false;

        $mode = in_array($s['block_mode'], array('browser', 'browser_phone', 'device'), true) ? $s['block_mode'] : 'device';
        $scope = in_array($s['block_scope'], array('product', 'category', 'all'), true) ? $s['block_scope'] : 'product';

        $conditions = array(); $values = array();
        $visitor = (string) $visitor;
        if (!preg_match('/^[a-f0-9]{64}$/', $visitor)) $visitor = $this->cookie('rhr_iot_visitor');
        if (preg_match('/^[a-f0-9]{64}$/', $visitor)) {
            $vh = RHR_IOT_Security::hash_value($visitor);
            $conditions[] = 'visitor_hash = %s'; $values[] = $vh;
            $conditions[] = 'device_hash = %s'; $values[] = $vh; // v2.0 records
        }
        if ($mode !== 'browser') {
            $key = RHR_IOT_Security::phone_key($phone);
            if (strlen($key) >= 10) { $conditions[] = 'phone_hash = %s'; $values[] = RHR_IOT_Security::hash_value($key); }
        }
        if ($mode === 'device') {
            $fp = (string) $fp;
            if (!preg_match('/^[a-f0-9]{64}$/', $fp)) $fp = $this->cookie_fingerprint();
            if (preg_match('/^[a-f0-9]{64}$/', $fp)) {
                if (!empty($s['block_same_network']) && ($net = self::ip_net()) !== '') {
                    $conditions[] = '(device_hash = %s AND ip_net = %s)';
                    $values[] = RHR_IOT_Security::hash_value($fp); $values[] = $net;
                } else {
                    $conditions[] = 'device_hash = %s'; $values[] = RHR_IOT_Security::hash_value($fp);
                }
            }
        }
        if (!$conditions) return false;

        $sql = 'SELECT id, products, categories FROM ' . RHR_IOT_DB::blocks_table() . ' WHERE active = 1 AND (' . implode(' OR ', $conditions) . ')';
        if ((int) $exclude_order > 0) { $sql .= ' AND order_id <> %d'; $values[] = (int) $exclude_order; }
        $days = (int) $s['block_days'];
        if ($days > 0) { $sql .= ' AND created_at >= %s'; $values[] = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS); }
        $sql .= ' ORDER BY id DESC LIMIT 60';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $values), ARRAY_A);
        if (!$rows) return false;

        $this->matched_products = array();
        if ($scope === 'all') return (int) $rows[0]['id'];
        if ($ctx === null) $ctx = $this->cart_context();
        $want_p = array_map('intval', (array) ($ctx['products'] ?? array()));
        $want_c = array_map('intval', (array) ($ctx['cats'] ?? array()));
        if (!$want_p && !$want_c) return false; // Unknown cart: the place-order guard decides with real order items.

        $hit = false;
        foreach ($rows as $r) {
            $rp = self::parse_list($r['products']);
            if (!$rp) return (int) $r['id']; // Older record without product info = whole store.
            $same = array_intersect($want_p, $rp);
            if ($same) { $this->matched_products = array_merge($this->matched_products, $same); $hit = $hit ?: (int) $r['id']; continue; }
            if ($scope === 'category' && array_intersect($want_c, self::parse_list($r['categories']))) {
                $this->matched_products = array_merge($this->matched_products, $want_p);
                $hit = $hit ?: (int) $r['id'];
            }
        }
        $this->matched_products = array_values(array_unique(array_map('intval', $this->matched_products)));
        return $hit;
    }

    private function blocked_match($phone, $exclude_order = 0, $ctx = null) {
        return $this->find_block_id($phone, $this->cookie('rhr_iot_visitor'), $this->cookie_fingerprint(), $exclude_order, $ctx);
    }

    /* ================================================================
     * Creating / releasing blocks
     * ================================================================ */

    public function create_block_from_order($order) {
        $s = RHR_IOT_Security::settings();
        if (empty($s['blocker_enabled']) || !$order instanceof WC_Order) return false;
        global $wpdb;
        $table = RHR_IOT_DB::blocks_table();

        $phone_key = RHR_IOT_Security::phone_key($order->get_billing_phone());
        $visitor_hash = (string) $order->get_meta('_rhr_iot_visitor_hash', true);
        $fp = (string) $order->get_meta('_rhr_iot_device_fingerprint', true);
        $device_hash = preg_match('/^[a-f0-9]{64}$/', $fp) ? RHR_IOT_Security::hash_value($fp) : '';
        if ($phone_key === '' && $visitor_hash === '' && $device_hash === '') return false;

        $ctx = $this->order_context($order);
        $data = array(
            'phone_hash' => $phone_key !== '' ? RHR_IOT_Security::hash_value($phone_key) : '',
            'device_hash' => $device_hash,
            'visitor_hash' => $visitor_hash,
            'ip_net' => self::ip_net($order->get_customer_ip_address() ?: null),
            'order_id' => (int) $order->get_id(),
            'products' => self::id_list($ctx['products']),
            'categories' => self::id_list($ctx['cats']),
            'product_names' => mb_substr(implode(', ', $ctx['names']), 0, 250),
            'display_phone' => RHR_IOT_Security::clean_phone($order->get_billing_phone()),
            'customer_name' => sanitize_text_field($order->get_formatted_billing_full_name()),
            'updated_at' => current_time('mysql', true),
        );
        $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE order_id = %d LIMIT 1", (int) $order->get_id()));
        if ($existing) {
            unset($data['order_id']);
            if ($data['ip_net'] === '') unset($data['ip_net']);
            $data['active'] = 1;
            $wpdb->update($table, $data, array('id' => $existing));
            return $existing;
        }
        $data['active'] = 1;
        $data['attempts'] = 0;
        $data['created_at'] = current_time('mysql', true);
        return $wpdb->insert($table, $data) ? (int) $wpdb->insert_id : false;
    }

    /** Payment failed: the order did not happen, so its block is released. */
    public function release_order($order_id) {
        global $wpdb;
        $wpdb->update(RHR_IOT_DB::blocks_table(), array('active' => 0, 'updated_at' => current_time('mysql', true)), array('order_id' => (int) $order_id, 'active' => 1), array('%d', '%s'), array('%d', '%d'));
    }

    public function increment_attempt_public($id) { $this->increment_attempt($id); }

    private function increment_attempt($id) {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE ' . RHR_IOT_DB::blocks_table() . ' SET attempts = attempts + 1, updated_at = %s WHERE id = %d', current_time('mysql', true), (int) $id));
    }

    /* ================================================================
     * Messages
     * ================================================================ */

    private function matched_names() {
        $names = array();
        foreach ($this->matched_products as $pid) {
            $p = function_exists('wc_get_product') ? wc_get_product($pid) : null;
            if ($p && $p->get_type() !== 'variation') $names[$p->get_id()] = $p->get_name();
        }
        return array_values($names);
    }

    public function message_text() {
        $s = RHR_IOT_Security::settings();
        $msg = wp_strip_all_tags(str_replace('{phone}', RHR_IOT_Security::contact_phone($s), $s['blocked_message']));
        $names = $this->matched_names();
        return $names ? $msg . ' (' . implode(', ', $names) . ')' : $msg;
    }

    /**
     * Normal shop cart: take the already-ordered product out of the cart so the
     * customer can still order the other products right away.
     */
    private function remove_blocked_from_cart() {
        if (!$this->matched_products || !function_exists('WC') || !WC()->cart) return;
        $removed = false;
        foreach (WC()->cart->get_cart() as $key => $item) {
            $ids = array((int) ($item['product_id'] ?? 0), (int) ($item['variation_id'] ?? 0));
            if (array_intersect($ids, $this->matched_products) && count(WC()->cart->get_cart()) > 1) {
                WC()->cart->remove_cart_item($key);
                $removed = true;
            }
        }
        if ($removed) WC()->cart->calculate_totals();
    }

    public function notice_html_public() { return $this->notice_html(); }

    private function notice_html() {
        $s = RHR_IOT_Security::settings();
        $phone = RHR_IOT_Security::contact_phone($s);
        $message = str_replace('{phone}', '<strong class="rhr-iot-bn-phone">' . esc_html($phone) . '</strong>', esc_html($s['blocked_message']));
        $names = $this->matched_names();
        $tel = preg_replace('/[^0-9+]/', '', $phone);
        $wa = RHR_IOT_Security::phone_key($s['whatsapp_number'] ?: $phone);

        $html = '<div class="rhr-iot-bn" role="alert">';
        $html .= '<div class="rhr-iot-bn-head"><span class="rhr-iot-bn-icon">!</span><span class="rhr-iot-bn-title">' . esc_html($s['blocked_title']) . '</span></div>';
        if ($names) $html .= '<div class="rhr-iot-bn-product">🛍 ' . esc_html(implode(', ', $names)) . '</div>';
        $html .= '<p class="rhr-iot-bn-text">' . $message . '</p>';
        if ($tel !== '' || $wa !== '') {
            $html .= '<div class="rhr-iot-bn-actions">';
            if ($tel !== '') $html .= '<a class="rhr-iot-bn-btn rhr-iot-bn-call" href="tel:' . esc_attr($tel) . '"><span class="rhr-iot-bn-emoji">📞</span> ' . esc_html($s['call_button_text']) . '</a>';
            if ($wa !== '') $html .= '<a class="rhr-iot-bn-btn rhr-iot-bn-wa" target="_blank" rel="noopener" href="' . esc_url('https://wa.me/' . $wa) . '"><span class="rhr-iot-bn-emoji">💬</span> ' . esc_html($s['whatsapp_button_text']) . '</a>';
            $html .= '</div>';
        }
        return $html . '</div>';
    }

    private function phone_svg() { return '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M6.6 10.8c1.6 3.1 3.5 4.9 6.6 6.6l2.2-2.2c.3-.3.8-.4 1.2-.2 1 .3 2 .5 3 .5.6 0 1 .4 1 1V20c0 .6-.4 1-1 1C10.9 21 3 13.1 3 3.4c0-.6.4-1 1-1H7.5c.6 0 1 .4 1 1 0 1 .2 2 .5 3 .1.4 0 .9-.2 1.2l-2.2 2.2z"/></svg>'; }
    private function wa_svg() { return '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M20 3.9A10 10 0 0 0 3.8 16.1L3 21l4.9-1.3A10 10 0 1 0 20 3.9zm-8 16.2c-1.6 0-3.1-.4-4.4-1.2l-.3-.2-2.9.8.8-2.8-.2-.3a8.3 8.3 0 1 1 7 3.7zm4.6-6.2c-.3-.2-1.7-.8-1.9-.9-.3-.1-.4-.1-.6.2l-.9 1.1c-.2.2-.3.2-.6.1-1.6-.8-2.7-1.5-3.8-3.4-.3-.5.3-.5.8-1.7.1-.2 0-.4-.1-.6l-.9-2.1c-.2-.5-.5-.4-.7-.4h-.5c-.2 0-.6.1-.9.4-.3.3-1.1 1-1.1 2.5s1.1 2.9 1.2 3.1c.2.2 2.1 3.2 5.1 4.5 1.9.8 2.7.9 3.7.8.6-.1 1.7-.7 1.9-1.4.2-.7.2-1.3.1-1.4-.1-.1-.3-.2-.6-.3z"/></svg>'; }

    /* ================================================================
     * Checkout guards
     * ================================================================ */

    public function classic_validate() {
        if (empty(RHR_IOT_Security::settings()['blocker_enabled'])) return;
        $phone = isset($_POST['billing_phone']) ? RHR_IOT_Security::clean_phone(wp_unslash($_POST['billing_phone'])) : '';
        $blocked = $this->blocked_match($phone);
        if ($blocked) {
            $this->increment_attempt($blocked);
            $this->notified = true;
            wc_add_notice(wp_kses_post($this->notice_html()), 'error');
            $this->remove_blocked_from_cart();
        }
    }

    public function classic_after_validation($data, $errors) {
        if (empty(RHR_IOT_Security::settings()['blocker_enabled']) || !is_object($errors)) return;
        if ($this->notified) return; // classic_validate already showed the message with buttons.
        $phone = is_array($data) && isset($data['billing_phone']) ? RHR_IOT_Security::clean_phone($data['billing_phone']) : '';
        $blocked = $this->blocked_match($phone);
        if ($blocked && !in_array('rhr_iot_blocked', $errors->get_error_codes(), true)) {
            $errors->add('rhr_iot_blocked', $this->message_text());
        }
    }

    /** @throws Exception */
    public function classic_order_guard($order, $data = array()) {
        if (empty(RHR_IOT_Security::settings()['blocker_enabled']) || !$order instanceof WC_Order) return;
        $phone = $order->get_billing_phone();
        if ($phone === '' && is_array($data) && isset($data['billing_phone'])) $phone = $data['billing_phone'];
        $blocked = $this->blocked_match($phone, (int) $order->get_id(), $this->order_context($order));
        if (!$blocked) return;
        $this->increment_attempt($blocked);
        throw new Exception($this->message_text());
    }

    /** @throws Exception */
    public function classic_processed_guard($order_id, $posted_data = array(), $order = null) {
        if (empty(RHR_IOT_Security::settings()['blocker_enabled'])) return;
        if (!$order instanceof WC_Order) $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) return;
        $blocked = $this->blocked_match($order->get_billing_phone(), (int) $order->get_id(), $this->order_context($order));
        if (!$blocked) return;
        $this->increment_attempt($blocked);
        throw new Exception($this->message_text());
    }

    public function blocks_order_guard($order) {
        if (empty(RHR_IOT_Security::settings()['blocker_enabled']) || !$order instanceof WC_Order) return;
        $blocked = $this->blocked_match($order->get_billing_phone(), (int) $order->get_id(), $this->order_context($order));
        if (!$blocked) return;
        $this->increment_attempt($blocked);
        if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('rhr_iot_order_blocked', $this->message_text(), 409);
        }
        throw new Exception($this->message_text());
    }

    public function blocks_validate($errors, $request) {
        if (empty(RHR_IOT_Security::settings()['blocker_enabled']) || !is_object($errors)) return $errors;
        $phone = '';
        if (is_object($request) && method_exists($request, 'get_json_params')) {
            $params = $request->get_json_params();
            if (is_array($params) && isset($params['billing_address']['phone'])) $phone = RHR_IOT_Security::clean_phone($params['billing_address']['phone']);
        }
        $blocked = $this->blocked_match($phone);
        if ($blocked) {
            $this->increment_attempt($blocked);
            $errors->add('rhr_iot_blocked', $this->message_text());
        }
        return $errors;
    }
}

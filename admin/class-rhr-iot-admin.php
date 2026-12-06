<?php
defined('ABSPATH') || exit;

final class RHR_IOT_Admin {
    private static $instance;
    private $per_page = 25;

    public static function instance() { if (!self::$instance) self::$instance = new self(); return self::$instance; }

    private function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('admin_post_rhr_iot_save_tracker', array($this, 'save_tracker'));
        add_action('admin_post_rhr_iot_save_buttons', array($this, 'save_buttons'));
        add_action('admin_post_rhr_iot_save_blocker', array($this, 'save_blocker'));
        add_action('admin_post_rhr_iot_save_courier', array($this, 'save_courier'));
        add_action('admin_post_rhr_iot_lead_action', array($this, 'lead_action'));
        add_action('admin_post_rhr_iot_block_action', array($this, 'block_action'));
        add_action('admin_post_rhr_iot_bulk', array($this, 'bulk_action'));
        add_action('admin_post_rhr_iot_export', array($this, 'export_csv'));
        add_action('wp_ajax_rhr_iot_lead_update', array($this, 'ajax_lead_update'));
    }

    /* ================================================================
     * Menu & assets
     * ================================================================ */

    public function menu() {
        global $wpdb;
        $count = 0;
        if (RHR_IOT_Security::admin_can_manage()) {
            $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . RHR_IOT_DB::incomplete_table() . " WHERE status='incomplete' AND follow_status='new' AND created_at >= %s", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));
        }
        $bubble = $count ? ' <span class="awaiting-mod count-' . $count . '"><span class="pending-count">' . number_format_i18n($count) . '</span></span>' : '';
        $icon = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="#a7aaad"><path d="M7 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm10 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4zM5.2 4l.9 2H20a1 1 0 0 1 .9 1.4l-3.3 6.6a2 2 0 0 1-1.8 1H8.1l-.9 1.6H19v2H5l1.9-3.5L3.6 4H1V2h3.6z"/></svg>');
        add_menu_page('RHR Incomplete Orders', 'Incomplete Orders' . $bubble, 'manage_woocommerce', 'rhr-iot', array($this, 'page'), $icon, 56);
        add_submenu_page('rhr-iot', 'Dashboard', 'Dashboard', 'manage_woocommerce', 'rhr-iot', array($this, 'page'));
        // Shortcuts that open specific tabs.
        global $submenu;
        $base = 'admin.php?page=rhr-iot&tab=';
        $submenu['rhr-iot'][] = array('Incomplete Leads', 'manage_woocommerce', $base . 'incomplete');
        $submenu['rhr-iot'][] = array('Courier Check', 'manage_woocommerce', $base . 'courier');
        $submenu['rhr-iot'][] = array('Settings', 'manage_woocommerce', $base . 'settings');
    }

    public function assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $sid = $screen ? $screen->id : '';
        $is_plugin = strpos($hook, 'rhr-iot') !== false;
        $is_orders = in_array($sid, array('edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders'), true);
        if (!$is_plugin && !$is_orders) return;
        wp_enqueue_style('rhr-iot-admin', RHR_IOT_URL . 'assets/css/admin.css', array(), RHR_IOT_VERSION);
        wp_enqueue_script('rhr-iot-admin', RHR_IOT_URL . 'assets/js/admin.js', array(), RHR_IOT_VERSION, true);
        wp_localize_script('rhr-iot-admin', 'RHR_IOT_ADMIN', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('rhr_iot_admin_ajax'),
            'i18n' => array('checking' => 'Checking…', 'saved' => 'Saved', 'error' => 'Error', 'copied' => 'Copied!', 'confirmDelete' => 'এই লিডগুলো স্থায়ীভাবে ডিলিট হবে। নিশ্চিত?'),
        ));
    }

    /* ================================================================
     * Helpers
     * ================================================================ */

    private function guard() {
        if (!RHR_IOT_Security::admin_can_manage()) wp_die(esc_html__('You do not have permission to manage this plugin.', 'rhr-incomplete-order-tracker'));
        check_admin_referer('rhr_iot_admin');
    }

    private function url($args = array()) {
        return add_query_arg(array_merge(array('page' => 'rhr-iot'), $args), admin_url('admin.php'));
    }

    private function redirect($tab = 'incomplete', $message = 'saved', $extra = array()) {
        wp_safe_redirect($this->url(array_merge(array('tab' => $tab, 'rhr_msg' => $message), $extra)));
        exit;
    }

    private function action_url($action, $id, $rhr_action, $extra = array()) {
        return wp_nonce_url(add_query_arg(array_merge(array('action' => $action, 'id' => (int) $id, 'rhr_action' => $rhr_action), $extra), admin_url('admin-post.php')), 'rhr_iot_admin');
    }

    private function money($amount, $currency = '') {
        return function_exists('wc_price') ? wc_price((float) $amount, $currency ? array('currency' => $currency) : array()) : esc_html(number_format_i18n((float) $amount, 2));
    }

    private function gmt_from_local($modify) {
        try {
            $d = new DateTime('now', wp_timezone());
            $d->modify($modify);
            return gmdate('Y-m-d H:i:s', $d->getTimestamp());
        } catch (Exception $e) {
            return gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        }
    }

    private function ago($gmt) {
        if (!$gmt || $gmt === '0000-00-00 00:00:00') return '—';
        $ts = strtotime($gmt . ' UTC');
        return human_time_diff($ts, time()) . ' ago';
    }

    private function local_date($gmt) {
        if (!$gmt || $gmt === '0000-00-00 00:00:00') return '';
        return get_date_from_gmt($gmt, get_option('date_format') . ' ' . get_option('time_format'));
    }

    /** First letter for the avatar (works without the mbstring extension). */
    public static function initial($text, $start = 0, $len = 1) {
        $text = (string) $text;
        $first = function_exists('mb_substr') ? mb_substr($text, 0, 1) : substr($text, 0, 1);
        return function_exists('mb_strtoupper') ? mb_strtoupper($first) : strtoupper($first);
    }

    public static function follow_statuses() {
        return array(
            'new' => 'New',
            'called' => 'Called',
            'no_answer' => 'No answer',
            'follow_up' => 'Follow-up later',
            'confirmed' => 'Will order',
            'not_interested' => 'Not interested',
            'wrong_number' => 'Wrong number',
        );
    }

    private function icon($name) {
        $p = array(
            'phone' => '<path d="M6.6 10.8c1.6 3.1 3.5 4.9 6.6 6.6l2.2-2.2c.3-.3.8-.4 1.2-.2 1 .3 2 .5 3 .5.6 0 1 .4 1 1V20c0 .6-.4 1-1 1C10.9 21 3 13.1 3 3.4c0-.6.4-1 1-1H7.5c.6 0 1 .4 1 1 0 1 .2 2 .5 3 .1.4 0 .9-.2 1.2l-2.2 2.2z"/>',
            'wa' => '<path d="M20 3.9A10 10 0 0 0 3.8 16.1L3 21l4.9-1.3A10 10 0 1 0 20 3.9zm-8 16.2c-1.6 0-3.1-.4-4.4-1.2l-.3-.2-2.9.8.8-2.8-.2-.3a8.3 8.3 0 1 1 7 3.7zm4.6-6.2c-.3-.2-1.7-.8-1.9-.9-.3-.1-.4-.1-.6.2l-.9 1.1c-.2.2-.3.2-.6.1-1.6-.8-2.7-1.5-3.8-3.4-.3-.5.3-.5.8-1.7.1-.2 0-.4-.1-.6l-.9-2.1c-.2-.5-.5-.4-.7-.4h-.5c-.2 0-.6.1-.9.4-.3.3-1.1 1-1.1 2.5s1.1 2.9 1.2 3.1c.2.2 2.1 3.2 5.1 4.5 1.9.8 2.7.9 3.7.8.6-.1 1.7-.7 1.9-1.4.2-.7.2-1.3.1-1.4-.1-.1-.3-.2-.6-.3z"/>',
            'copy' => '<path d="M16 1H4a2 2 0 0 0-2 2v14h2V3h12V1zm3 4H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16H8V7h11v14z"/>',
            'cart' => '<path d="M7 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm10 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4zM5.2 4l.9 2H20a1 1 0 0 1 .9 1.4l-3.3 6.6a2 2 0 0 1-1.8 1H8.1l-.9 1.6H19v2H5l1.9-3.5L3.6 4H1V2h3.6z"/>',
            'money' => '<path d="M12 1a11 11 0 1 0 0 22 11 11 0 0 0 0-22zm1 17.9V20h-2v-1.1c-1.7-.3-3-1.3-3.1-3h2c.1.9.8 1.5 2.1 1.5 1.4 0 1.8-.7 1.8-1.2 0-.7-.4-1.3-2.2-1.7-2.1-.5-3.4-1.3-3.4-3 0-1.4 1.1-2.4 2.8-2.7V7.7h2v1.1c1.6.4 2.5 1.6 2.6 2.9h-2c0-.9-.6-1.5-1.8-1.5-1.1 0-1.7.5-1.7 1.2 0 .6.5 1 2.1 1.4 1.6.4 3.5 1.1 3.5 3.3 0 1.5-1.1 2.5-2.7 2.8z"/>',
            'check' => '<path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/>',
            'trend' => '<path d="m16 6 2.3 2.3-4.9 4.9-4-4L2 16.6 3.4 18l6-6 4 4 6.3-6.3L22 12V6z"/>',
            'shield' => '<path d="M12 1 3 5v6c0 5.6 3.8 10.7 9 12 5.2-1.3 9-6.4 9-12V5l-9-4zm-2 16-4-4 1.4-1.4L10 14.2l6.6-6.6L18 9l-8 8z"/>',
            'clock' => '<path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 11h-5v-2h3V6h2v7z"/>',
            'users' => '<path d="M16 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm-8 0a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm0 2c-2.3 0-7 1.2-7 3.5V19h14v-2.5C15 14.2 10.3 13 8 13zm8 0h-1.1c1.2.9 2.1 2 2.1 3.5V19h6v-2.5c0-2.3-4.7-3.5-7-3.5z"/>',
            'download' => '<path d="M5 20h14v-2H5v2zM19 9h-4V3H9v6H5l7 7 7-7z"/>',
            'search' => '<path d="M15.5 14h-.8l-.3-.3A6.5 6.5 0 1 0 14 15.5l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9z"/>',
        );
        return '<svg class="rhr-ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">' . (isset($p[$name]) ? $p[$name] : '') . '</svg>';
    }

    private function wa_link($phone, $text = '') {
        $key = RHR_IOT_Security::phone_key($phone);
        if ($key === '') return '';
        return 'https://wa.me/' . $key . ($text !== '' ? '?text=' . rawurlencode($text) : '');
    }

    private function lead_message($r, $s) {
        $items = json_decode((string) $r['cart_data'], true);
        $names = array();
        if (is_array($items)) foreach ($items as $i) $names[] = $i['name'] ?? '';
        $names = array_filter($names);
        $vars = array(
            '{name}' => $r['name'] !== '' ? $r['name'] : 'স্যার/ম্যাডাম',
            '{product}' => $names ? implode(', ', $names) : 'প্রোডাক্ট',
            '{total}' => trim(wp_strip_all_tags(html_entity_decode($this->money($r['total'], $r['currency'])))),
            '{site}' => get_bloginfo('name'),
            '{checkout_url}' => (string) $r['checkout_url'],
        );
        return strtr((string) $s['lead_wa_template'], $vars);
    }

    /* ================================================================
     * Save handlers
     * ================================================================ */

    public function save_tracker() {
        $this->guard();
        $s = RHR_IOT_Security::settings();
        $s['tracker_enabled'] = empty($_POST['tracker_enabled']) ? 0 : 1;
        $rule = sanitize_key($_POST['capture_rule'] ?? 'phone');
        $s['capture_rule'] = in_array($rule, array('phone', 'phone_name', 'phone_name_address'), true) ? $rule : 'phone';
        $s['valid_bd_phone'] = empty($_POST['valid_bd_phone']) ? 0 : 1;
        $s['ignore_admins'] = empty($_POST['ignore_admins']) ? 0 : 1;
        $s['recovery_window'] = max(0, min(1440, absint($_POST['recovery_window'] ?? 30)));
        $s['auto_delete_days'] = max(0, min(3650, absint($_POST['auto_delete_days'] ?? 0)));
        $status = sanitize_key($_POST['converted_status'] ?? 'completed');
        $statuses = function_exists('wc_get_order_statuses') ? array_map(function ($k) { return substr($k, 3); }, array_keys(wc_get_order_statuses())) : array('processing');
        $s['converted_status'] = in_array($status, $statuses, true) ? $status : 'completed';
        $s['lead_wa_template'] = sanitize_textarea_field(wp_unslash($_POST['lead_wa_template'] ?? ''));
        $s['delete_data_on_uninstall'] = empty($_POST['delete_data_on_uninstall']) ? 0 : 1;
        RHR_IOT_Security::update_settings($s);
        $this->redirect('settings');
    }

    public function save_buttons() {
        $this->guard();
        $s = RHR_IOT_Security::settings();
        $s['master_buttons'] = empty($_POST['master_buttons']) ? 0 : 1;
        $s['phone_enabled'] = empty($_POST['phone_enabled']) ? 0 : 1;
        $s['whatsapp_enabled'] = empty($_POST['whatsapp_enabled']) ? 0 : 1;
        $s['phone_number'] = RHR_IOT_Security::clean_phone(wp_unslash($_POST['phone_number'] ?? ''));
        $s['whatsapp_number'] = RHR_IOT_Security::clean_phone(wp_unslash($_POST['whatsapp_number'] ?? ''));
        $s['whatsapp_message'] = sanitize_textarea_field(wp_unslash($_POST['whatsapp_message'] ?? ''));
        $s['phone_position'] = in_array($_POST['phone_position'] ?? 'right', array('left','right'), true) ? sanitize_key($_POST['phone_position']) : 'right';
        $s['whatsapp_position'] = in_array($_POST['whatsapp_position'] ?? 'right', array('left','right'), true) ? sanitize_key($_POST['whatsapp_position']) : 'right';
        $s['phone_color'] = RHR_IOT_Security::valid_color($_POST['phone_color'] ?? '', '#0B1F3A');
        $s['whatsapp_color'] = RHR_IOT_Security::valid_color($_POST['whatsapp_color'] ?? '', '#25D366');
        foreach (array('icon_size','button_size','mobile_size','desktop_size') as $k) $s[$k] = max(16, min(120, absint($_POST[$k] ?? $s[$k])));
        $s['vibration_enabled'] = empty($_POST['vibration_enabled']) ? 0 : 1;
        $s['vibration_interval'] = max(2, min(120, (int)($_POST['vibration_interval'] ?? 8)));
        RHR_IOT_Security::update_settings($s);
        $this->redirect('buttons');
    }

    public function save_blocker() {
        $this->guard();
        $s = RHR_IOT_Security::settings();
        $s['blocker_enabled'] = empty($_POST['blocker_enabled']) ? 0 : 1;
        $mode = sanitize_key($_POST['block_mode'] ?? 'device');
        $s['block_mode'] = in_array($mode, array('browser', 'browser_phone', 'device'), true) ? $mode : 'device';
        $scope = sanitize_key($_POST['block_scope'] ?? 'product');
        $s['block_scope'] = in_array($scope, array('product', 'category', 'all'), true) ? $scope : 'product';
        $s['block_same_network'] = empty($_POST['block_same_network']) ? 0 : 1;
        $s['block_days'] = max(0, min(3650, absint($_POST['block_days'] ?? 0)));
        $s['contact_number'] = RHR_IOT_Security::clean_phone(wp_unslash($_POST['contact_number'] ?? ''));
        $s['blocked_message'] = sanitize_textarea_field(wp_unslash($_POST['blocked_message'] ?? ''));
        $s['blocked_title'] = sanitize_text_field(wp_unslash($_POST['blocked_title'] ?? ''));
        $s['call_button_text'] = sanitize_text_field(wp_unslash($_POST['call_button_text'] ?? 'Call'));
        $s['whatsapp_button_text'] = sanitize_text_field(wp_unslash($_POST['whatsapp_button_text'] ?? 'WhatsApp'));
        RHR_IOT_Security::update_settings($s);
        $this->redirect('blocker');
    }

    public function save_courier() {
        $this->guard();
        $s = RHR_IOT_Security::settings();
        $s['courier_enabled'] = empty($_POST['courier_enabled']) ? 0 : 1;
        $s['courier_auto_order'] = empty($_POST['courier_auto_order']) ? 0 : 1;
        $s['courier_auto_list'] = empty($_POST['courier_auto_list']) ? 0 : 1;
        $s['steadfast_api_key'] = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) wp_unslash($_POST['steadfast_api_key'] ?? ''));
        $s['pathao_client_id'] = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) wp_unslash($_POST['pathao_client_id'] ?? ''));
        foreach (array('steadfast_secret_key', 'pathao_client_secret', 'redx_api_token') as $k) {
            $new = isset($_POST[$k]) ? trim((string) wp_unslash($_POST[$k])) : '';
            if (!empty($_POST[$k . '_clear'])) $s[$k] = '';
            elseif ($new !== '') $s[$k] = RHR_IOT_Security::encrypt($new);
        }
        $s['courier_cache_hours'] = max(1, min(720, absint($_POST['courier_cache_hours'] ?? 24)));
        $s['steadfast_email'] = sanitize_text_field(wp_unslash($_POST['steadfast_email'] ?? ''));
        $s['pathao_email'] = sanitize_text_field(wp_unslash($_POST['pathao_email'] ?? ''));
        $s['redx_phone'] = RHR_IOT_Security::clean_phone(wp_unslash($_POST['redx_phone'] ?? ''));
        foreach (array('steadfast', 'pathao', 'redx') as $p) {
            $key = $p . '_password';
            $new = isset($_POST[$key]) ? (string) wp_unslash($_POST[$key]) : '';
            if (!empty($_POST[$p . '_clear'])) $s[$key] = '';
            elseif ($new !== '') $s[$key] = RHR_IOT_Security::encrypt($new);
        }
        delete_transient('rhr_iot_pathao_token');
        delete_transient('rhr_iot_pathao_api_token');
        delete_transient('rhr_iot_redx_token');
        delete_transient('rhr_iot_steadfast_cookies');
        RHR_IOT_Security::update_settings($s);
        $this->redirect('courier');
    }

    /* ================================================================
     * Lead actions
     * ================================================================ */

    public function lead_action() {
        $this->guard();
        global $wpdb;
        $id = absint($_GET['id'] ?? 0);
        $action = sanitize_key($_GET['rhr_action'] ?? '');
        $back = sanitize_key($_GET['back'] ?? 'incomplete');
        if (!$id || !in_array($action, array('cancel', 'delete', 'convert', 'restore'), true)) wp_die('Invalid action.');
        $t = RHR_IOT_DB::incomplete_table();
        $lead = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE id=%d LIMIT 1", $id), ARRAY_A);
        if (!$lead) $this->redirect($back, 'error');

        if ($action === 'delete') {
            $wpdb->delete($t, array('id' => $id), array('%d'));
            $this->redirect($back, 'deleted');
        }
        if ($action === 'cancel') {
            if ($lead['status'] === 'incomplete') $wpdb->update($t, array('status' => 'cancelled', 'updated_at' => current_time('mysql', true)), array('id' => $id), array('%s', '%s'), array('%d'));
            $this->redirect($back, 'cancelled');
        }
        if ($action === 'restore') {
            if ($lead['status'] === 'cancelled') $wpdb->update($t, array('status' => 'incomplete', 'updated_at' => current_time('mysql', true)), array('id' => $id), array('%s', '%s'), array('%d'));
            $this->redirect('cancelled', 'restored');
        }
        if ($lead['status'] !== 'incomplete') $this->redirect($back);

        /*
         * Mark the lead as manually converted BEFORE creating the WooCommerce
         * order. Creating the order fires WooCommerce's status hooks immediately;
         * those hooks only touch active (status=incomplete) leads.
         */
        $now = current_time('mysql', true);
        $marked = $wpdb->update($t, array('status' => 'converted', 'converted_order_id' => 0, 'updated_at' => $now), array('id' => $id, 'status' => 'incomplete'), array('%s', '%d', '%s'), array('%d', '%s'));
        if ($marked === false || (int) $wpdb->rows_affected !== 1) $this->redirect('incomplete', 'error');

        try {
            $order = $this->create_order($lead);
            if ($order instanceof WC_Order) {
                $wpdb->update($t, array('converted_order_id' => $order->get_id(), 'follow_status' => 'confirmed', 'updated_at' => current_time('mysql', true)), array('id' => $id), array('%d', '%s', '%s'), array('%d'));
                if (class_exists('RHR_IOT_Blocker')) RHR_IOT_Blocker::instance()->create_block_from_order($order);
                $this->redirect('converted', 'converted', array('order' => $order->get_id()));
            }
        } catch (Throwable $e) {
            error_log('RHR IOT conversion error: ' . $e->getMessage());
        }

        $wpdb->update($t, array('status' => 'incomplete', 'converted_order_id' => 0, 'updated_at' => current_time('mysql', true)), array('id' => $id), array('%s', '%d', '%s'), array('%d'));
        $this->redirect('incomplete', 'error');
    }

    private function create_order($lead) {
        if (!function_exists('wc_create_order')) return false;
        $s = RHR_IOT_Security::settings();
        $order = wc_create_order(array('created_via' => 'rhr-incomplete-recovery'));
        if (is_wp_error($order)) return false;
        $order->update_meta_data('_rhr_iot_manual_conversion', '1');
        $order->set_currency($lead['currency'] ?: get_woocommerce_currency());
        $parts = preg_split('/\s+/', trim((string) $lead['name']), 2);
        $order->set_billing_first_name($parts[0] ?? '');
        $order->set_billing_last_name($parts[1] ?? '');
        $order->set_shipping_first_name($parts[0] ?? '');
        $order->set_shipping_last_name($parts[1] ?? '');
        $order->set_billing_phone($lead['phone']);
        $order->set_billing_email($lead['email']);
        $this->address_from_text($order, 'billing', $lead['billing_address']);
        $this->address_from_text($order, 'shipping', $lead['shipping_address'] ?: $lead['billing_address']);
        if ($lead['visitor_token_hash'] !== '') $order->update_meta_data('_rhr_iot_visitor_hash', $lead['visitor_token_hash']);
        if ($lead['session_token'] !== '') $order->update_meta_data('_rhr_iot_session_token', $lead['session_token']);
        $order->update_meta_data('_rhr_iot_phone_key', RHR_IOT_Security::phone_key($lead['phone']));
        $order->update_meta_data('_rhr_iot_lead_id', (int) $lead['id']);
        $items = json_decode((string) $lead['cart_data'], true);
        if (is_array($items)) {
            foreach ($items as $item) {
                $product = wc_get_product(absint($item['product_id'] ?? 0));
                if (!$product || !$product->exists()) continue;
                $qty = max(1, absint($item['quantity'] ?? 1));
                $price = (float) ($item['price'] ?? $product->get_price());
                $order->add_product($product, $qty, array('subtotal' => $price * $qty, 'total' => $price * $qty));
            }
        }
        $order->calculate_totals(false);
        $order->add_order_note('Recovered from an incomplete checkout lead by RHR Incomplete Order Tracker.');
        $order->set_status($s['converted_status'] ?: 'completed');
        $order->save();
        return $order;
    }

    private function address_from_text($order, $type, $text) {
        if (!$text) return;
        $parts = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|,\s*/', $text))));
        $data = array('address_1' => $parts ? array_shift($parts) : '', 'address_2' => implode(', ', $parts), 'country' => 'BD');
        $order->set_address($data, $type === 'billing' ? 'billing' : 'shipping');
    }

    public function block_action() {
        $this->guard();
        $id = absint($_GET['id'] ?? 0);
        $action = sanitize_key($_GET['rhr_action'] ?? '');
        if (!$id || !in_array($action, array('unblock', 'block', 'delete'), true)) wp_die('Invalid action.');
        global $wpdb;
        if ($action === 'delete') $wpdb->delete(RHR_IOT_DB::blocks_table(), array('id' => $id), array('%d'));
        else $wpdb->update(RHR_IOT_DB::blocks_table(), array('active' => $action === 'block' ? 1 : 0, 'updated_at' => current_time('mysql', true)), array('id' => $id), array('%d', '%s'), array('%d'));
        $this->redirect('blocker');
    }

    public function bulk_action() {
        $this->guard();
        global $wpdb;
        $t = RHR_IOT_DB::incomplete_table();
        $ids = array_filter(array_map('absint', (array) ($_POST['ids'] ?? array())));
        $do = sanitize_key($_POST['bulk'] ?? '');
        $back = sanitize_key($_POST['tab'] ?? 'incomplete');
        if (!$ids || !$do) $this->redirect($back, 'nothing');
        $in = implode(',', $ids);
        $now = current_time('mysql', true);
        if ($do === 'delete') {
            $wpdb->query("DELETE FROM {$t} WHERE id IN ({$in})");
            $this->redirect($back, 'deleted');
        }
        if ($do === 'cancel') {
            $wpdb->query($wpdb->prepare("UPDATE {$t} SET status='cancelled', updated_at=%s WHERE status='incomplete' AND id IN ({$in})", $now));
            $this->redirect($back, 'cancelled');
        }
        if ($do === 'restore') {
            $wpdb->query($wpdb->prepare("UPDATE {$t} SET status='incomplete', updated_at=%s WHERE status='cancelled' AND id IN ({$in})", $now));
            $this->redirect($back, 'restored');
        }
        if (strpos($do, 'fs_') === 0) {
            $fs = substr($do, 3);
            if (isset(self::follow_statuses()[$fs])) $wpdb->query($wpdb->prepare("UPDATE {$t} SET follow_status=%s WHERE id IN ({$in})", $fs));
            $this->redirect($back, 'saved');
        }
        $this->redirect($back, 'nothing');
    }

    public function ajax_lead_update() {
        if (!RHR_IOT_Security::admin_can_manage()) wp_send_json_error(array('message' => 'Permission denied.'), 403);
        check_ajax_referer('rhr_iot_admin_ajax', 'nonce');
        global $wpdb;
        $id = absint($_POST['id'] ?? 0);
        if (!$id) wp_send_json_error(array('message' => 'Invalid lead.'));
        $update = array();
        if (isset($_POST['follow_status'])) {
            $fs = sanitize_key($_POST['follow_status']);
            if (isset(self::follow_statuses()[$fs])) $update['follow_status'] = $fs;
        }
        if (isset($_POST['note'])) $update['note'] = sanitize_textarea_field(wp_unslash($_POST['note']));
        if (!$update) wp_send_json_error(array('message' => 'Nothing to save.'));
        $wpdb->update(RHR_IOT_DB::incomplete_table(), $update, array('id' => $id));
        wp_send_json_success(array('saved' => true));
    }

    /* ================================================================
     * Queries
     * ================================================================ */

    private function filters() {
        $period = sanitize_key($_REQUEST['period'] ?? 'all');
        return array(
            's' => sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')),
            'period' => in_array($period, array('today', 'yesterday', '7d', '30d', 'all'), true) ? $period : 'all',
            'fs' => sanitize_key($_REQUEST['fs'] ?? ''),
            'src' => sanitize_text_field(wp_unslash($_REQUEST['src'] ?? '')),
            'paged' => max(1, absint($_REQUEST['paged'] ?? 1)),
        );
    }

    private function where_sql($tab, $f) {
        global $wpdb;
        $w = array($wpdb->prepare('status = %s', $tab));
        if ($f['s'] !== '') {
            $like = '%' . $wpdb->esc_like($f['s']) . '%';
            $key = RHR_IOT_Security::phone_key($f['s']);
            $w[] = $wpdb->prepare('(name LIKE %s OR phone LIKE %s OR email LIKE %s OR billing_address LIKE %s OR cart_data LIKE %s' . ($key !== '' && strlen($key) > 5 ? ' OR phone_key LIKE %s' : ' OR 0=%s') . ')', $like, $like, $like, $like, $like, $key !== '' && strlen($key) > 5 ? '%' . $wpdb->esc_like($key) . '%' : '1');
        }
        $col = $tab === 'incomplete' ? 'created_at' : 'updated_at';
        if ($f['period'] === 'today') $w[] = $wpdb->prepare("$col >= %s", $this->gmt_from_local('today'));
        if ($f['period'] === 'yesterday') $w[] = $wpdb->prepare("$col >= %s AND $col < %s", $this->gmt_from_local('yesterday'), $this->gmt_from_local('today'));
        if ($f['period'] === '7d') $w[] = $wpdb->prepare("$col >= %s", $this->gmt_from_local('-7 days'));
        if ($f['period'] === '30d') $w[] = $wpdb->prepare("$col >= %s", $this->gmt_from_local('-30 days'));
        if ($f['fs'] !== '' && isset(self::follow_statuses()[$f['fs']])) $w[] = $wpdb->prepare('follow_status = %s', $f['fs']);
        if ($f['src'] !== '') $w[] = $wpdb->prepare('source = %s', $f['src']);
        return implode(' AND ', $w);
    }

    private function counts() {
        global $wpdb;
        $t = RHR_IOT_DB::incomplete_table();
        $rows = $wpdb->get_results("SELECT status, COUNT(*) c FROM {$t} GROUP BY status", ARRAY_A);
        $c = array('incomplete' => 0, 'converted' => 0, 'cancelled' => 0);
        foreach ((array) $rows as $r) if (isset($c[$r['status']])) $c[$r['status']] = (int) $r['c'];
        return $c;
    }

    private function dashboard_data() {
        global $wpdb;
        $t = RHR_IOT_DB::incomplete_table();
        $today = $this->gmt_from_local('today');
        $d7 = $this->gmt_from_local('-7 days');
        $d30 = $this->gmt_from_local('-30 days');

        $d = array();
        $d['active'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status='incomplete'");
        $d['active_value'] = (float) $wpdb->get_var("SELECT COALESCE(SUM(total),0) FROM {$t} WHERE status='incomplete'");
        $d['today'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE created_at >= %s", $today));
        $d['week'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE created_at >= %s", $d7));
        $d['uncalled'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status='incomplete' AND follow_status='new'");

        // Manual recoveries are kept as rows; self-purchases are deleted and only counted.
        $rec = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(total),0) v FROM {$t} WHERE status = 'converted' AND updated_at >= %s", $d30), ARRAY_A);
        $stats = get_option('rhr_iot_stats', array());
        $stats = is_array($stats) ? $stats : array();
        $from30 = wp_date('Y-m-d', strtotime('-30 days'));
        $ord_c = 0; $ord_v = 0.0;
        foreach ($stats as $day => $st) if ($day >= $from30) { $ord_c += (int) ($st['ordered'] ?? 0); $ord_v += (float) ($st['ordered_value'] ?? 0); }
        $d['converted30'] = (int) $rec['c'];
        $d['ordered30'] = $ord_c;
        $d['recovered'] = (int) $rec['c'] + $ord_c;
        $d['recovered_value'] = (float) $rec['v'] + $ord_v;
        $all30 = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE created_at >= %s", $d30)) + $ord_c;
        $d['leads30'] = $all30;
        $d['rate'] = $all30 > 0 ? round(min(100, $d['recovered'] / $all30 * 100), 1) : 0;
        $d['avg_cart'] = (float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(AVG(NULLIF(total,0)),0) FROM {$t} WHERE created_at >= %s", $d30));
        $d['blocked_attempts'] = (int) $wpdb->get_var('SELECT COALESCE(SUM(attempts),0) FROM ' . RHR_IOT_DB::blocks_table());
        $d['repeat'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status='incomplete' AND prev_orders > 0");

        // 14 day series.
        $start = $this->gmt_from_local('today -13 days');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT status, created_at, updated_at FROM {$t} WHERE created_at >= %s OR (status = 'converted' AND updated_at >= %s)", $start, $start), ARRAY_A);
        $series = array();
        for ($i = 13; $i >= 0; $i--) {
            $key = wp_date('Y-m-d', strtotime("-{$i} days"));
            $series[$key] = array('label' => wp_date('d M', strtotime("-{$i} days")), 'leads' => 0, 'recovered' => 0);
        }
        foreach ((array) $rows as $r) {
            $k = wp_date('Y-m-d', strtotime($r['created_at'] . ' UTC'));
            if (isset($series[$k])) $series[$k]['leads']++;
            if ($r['status'] === 'converted') {
                $k2 = wp_date('Y-m-d', strtotime($r['updated_at'] . ' UTC'));
                if (isset($series[$k2])) $series[$k2]['recovered']++;
            }
        }
        foreach ($stats as $day => $st) {
            if (isset($series[$day])) { $series[$day]['recovered'] += (int) ($st['ordered'] ?? 0); $series[$day]['leads'] += (int) ($st['ordered'] ?? 0); }
        }
        $d['series'] = $series;

        $d['sources'] = $wpdb->get_results($wpdb->prepare("SELECT IF(source='','Unknown',source) s, COUNT(*) c FROM {$t} WHERE created_at >= %s GROUP BY s ORDER BY c DESC LIMIT 7", $d30), ARRAY_A);
        $d['devices'] = $wpdb->get_results($wpdb->prepare("SELECT IF(device='','Unknown',device) s, COUNT(*) c FROM {$t} WHERE created_at >= %s GROUP BY s ORDER BY c DESC", $d30), ARRAY_A);
        $d['follow'] = $wpdb->get_results("SELECT follow_status s, COUNT(*) c FROM {$t} WHERE status='incomplete' GROUP BY follow_status", ARRAY_A);

        // Hour of day.
        $hours = array_fill(0, 24, 0);
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT created_at FROM {$t} WHERE created_at >= %s", $d30)) as $c) {
            $hours[(int) wp_date('G', strtotime($c . ' UTC'))]++;
        }
        $d['hours'] = $hours;

        // Top abandoned products (active + cancelled in 30 days).
        $products = array();
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT cart_data FROM {$t} WHERE status IN ('incomplete','cancelled') AND created_at >= %s ORDER BY id DESC LIMIT 800", $d30)) as $json) {
            $items = json_decode((string) $json, true);
            if (!is_array($items)) continue;
            foreach ($items as $i) {
                $pid = (int) ($i['product_id'] ?? 0);
                $k = $pid ?: md5((string) ($i['name'] ?? ''));
                if (!isset($products[$k])) $products[$k] = array('id' => $pid, 'name' => (string) ($i['name'] ?? 'Product'), 'leads' => 0, 'qty' => 0, 'value' => 0);
                $products[$k]['leads']++;
                $products[$k]['qty'] += max(1, (int) ($i['quantity'] ?? 1));
                $products[$k]['value'] += (float) ($i['price'] ?? 0) * max(1, (int) ($i['quantity'] ?? 1));
            }
        }
        usort($products, function ($a, $b) { return $b['leads'] <=> $a['leads']; });
        $d['products'] = array_slice($products, 0, 6);

        $d['recent'] = $wpdb->get_results("SELECT * FROM {$t} WHERE status='incomplete' ORDER BY created_at DESC LIMIT 6", ARRAY_A);
        return $d;
    }

    /* ================================================================
     * CSV export
     * ================================================================ */

    public function export_csv() {
        if (!RHR_IOT_Security::admin_can_manage()) wp_die('Permission denied.');
        check_admin_referer('rhr_iot_admin');
        global $wpdb;
        $tab = sanitize_key($_GET['tab'] ?? 'incomplete');
        if (!in_array($tab, array('incomplete', 'converted', 'cancelled'), true)) $tab = 'incomplete';
        $where = $this->where_sql($tab, $this->filters());
        $rows = $wpdb->get_results('SELECT * FROM ' . RHR_IOT_DB::incomplete_table() . " WHERE {$where} ORDER BY id DESC LIMIT 20000", ARRAY_A);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=rhr-' . $tab . '-leads-' . wp_date('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Bangla correctly.
        fputcsv($out, array('ID', 'Date', 'Name', 'Phone', 'Email', 'Address', 'Products', 'Total', 'Source', 'Campaign', 'Device', 'Browser', 'IP', 'Follow-up', 'Note', 'Previous orders', 'Status', 'Order ID', 'Checkout URL'));
        $fs = self::follow_statuses();
        foreach ((array) $rows as $r) {
            $items = json_decode((string) $r['cart_data'], true);
            $p = array();
            if (is_array($items)) foreach ($items as $i) $p[] = ($i['name'] ?? '') . ' x' . (int) ($i['quantity'] ?? 1);
            $safe = function ($v) { $v = (string) $v; return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; };
            fputcsv($out, array_map($safe, array($r['id'], $this->local_date($r['created_at']), $r['name'], $r['phone'], $r['email'], str_replace(array("\r", "\n"), ' ', (string) $r['billing_address']), implode(' | ', $p), round((float) $r['total'], 2), $r['source'], $r['utm_campaign'], $r['device'], $r['browser'], $r['ip_address'], $fs[$r['follow_status']] ?? $r['follow_status'], $r['note'], $r['prev_orders'], $r['status'], $r['converted_order_id'] ?: '', $r['checkout_url'])));
        }
        fclose($out);
        exit;
    }

    /* ================================================================
     * Page
     * ================================================================ */

    public function page() {
        if (!RHR_IOT_Security::admin_can_manage()) return;
        $tab = sanitize_key($_GET['tab'] ?? 'dashboard');
        $allowed = array('dashboard', 'incomplete', 'converted', 'cancelled', 'courier', 'blocker', 'buttons', 'settings');
        if (!in_array($tab, $allowed, true)) $tab = 'dashboard';
        if (in_array($tab, array('dashboard', 'incomplete'), true) && class_exists('RHR_IOT_Sync')) RHR_IOT_Sync::instance()->maybe_quick_sync();

        $s = RHR_IOT_Security::settings();
        $c = $this->counts();
        echo '<div class="wrap rhr-app">';
        echo '<h1 class="screen-reader-text">RHR Incomplete Order Tracker</h1>';
        $this->header($s, $c);
        $this->notice();
        $this->nav($tab, $c);
        echo '<div class="rhr-body">';
        switch ($tab) {
            case 'dashboard': $this->dashboard_tab($s); break;
            case 'courier': $this->courier_tab($s); break;
            case 'blocker': $this->blocker_tab($s); break;
            case 'buttons': $this->buttons_tab($s); break;
            case 'settings': $this->settings_tab($s); break;
            default: $this->leads_tab($tab, $s);
        }
        echo '</div>';
        echo '<div class="rhr-footer">RHR WooCommerce Incomplete Order Tracker v' . esc_html(RHR_IOT_VERSION) . ' · By <a href="https://rubelhasanrokib.com/" target="_blank" rel="noopener">Rubel Hasan Rokib</a></div>';
        echo '</div>';
    }

    private function header($s, $c) {
        $chips = array(
            array(!empty($s['tracker_enabled']), 'Tracker'),
            array(!empty($s['blocker_enabled']), 'Order Blocker'),
            array(!empty($s['courier_enabled']) && RHR_IOT_Courier::instance()->any_configured(), 'Courier Check'),
        );
        ?>
        <header class="rhr-header">
            <div class="rhr-brand">
                <span class="rhr-logo"><?php echo $this->icon('cart'); // phpcs:ignore ?></span>
                <div>
                    <div class="rhr-eyebrow">WooCommerce Recovery &amp; Protection</div>
                    <h2>Incomplete Order Tracker <span class="rhr-ver">v<?php echo esc_html(RHR_IOT_VERSION); ?></span></h2>
                    <div class="rhr-chips">
                        <?php foreach ($chips as $ch) : ?>
                            <span class="rhr-chip <?php echo $ch[0] ? 'on' : 'off'; ?>"><i></i><?php echo esc_html($ch[1]); ?> <?php echo $ch[0] ? 'ON' : 'OFF'; ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="rhr-header-actions">
                <a class="rhr-btn rhr-btn-light" href="<?php echo esc_url($this->url(array('tab' => 'courier'))); ?>"><?php echo $this->icon('shield'); // phpcs:ignore ?>Courier Check</a>
                <a class="rhr-btn rhr-btn-accent" href="<?php echo esc_url($this->url(array('tab' => 'incomplete'))); ?>"><?php echo $this->icon('users'); // phpcs:ignore ?><?php echo (int) $c['incomplete']; ?> Active Leads</a>
            </div>
        </header>
        <?php
    }

    private function notice() {
        $msg = sanitize_key($_GET['rhr_msg'] ?? '');
        if (!$msg) return;
        $map = array(
            'saved' => array('ok', 'সেটিংস সেভ হয়েছে।'),
            'converted' => array('ok', 'লিড থেকে অর্ডার তৈরি হয়েছে।'),
            'cancelled' => array('ok', 'লিড Cancelled এ সরানো হয়েছে।'),
            'deleted' => array('ok', 'লিড ডিলিট হয়েছে।'),
            'restored' => array('ok', 'লিড আবার Incomplete এ ফিরিয়ে আনা হয়েছে।'),
            'nothing' => array('warn', 'কোনো লিড বা অ্যাকশন সিলেক্ট করা হয়নি।'),
            'error' => array('err', 'কাজটি সম্পন্ন করা যায়নি। আবার চেষ্টা করুন।'),
        );
        $m = $map[$msg] ?? $map['saved'];
        $extra = '';
        if ($msg === 'converted' && !empty($_GET['order'])) {
            $o = wc_get_order(absint($_GET['order']));
            if ($o) $extra = ' <a href="' . esc_url($o->get_edit_order_url()) . '">Order #' . esc_html($o->get_order_number()) . ' দেখুন →</a>';
        }
        echo '<div class="rhr-alert rhr-alert-' . esc_attr($m[0]) . '">' . esc_html($m[1]) . $extra . '</div>'; // phpcs:ignore
    }

    private function nav($tab, $c) {
        $tabs = array(
            'dashboard' => array('Dashboard', null),
            'incomplete' => array('Incomplete', $c['incomplete']),
            'converted' => array('Recovered', $c['converted']),
            'cancelled' => array('Cancelled', $c['cancelled']),
            'courier' => array('Courier Check', null),
            'blocker' => array('Order Blocker', null),
            'buttons' => array('Call + WhatsApp', null),
            'settings' => array('Settings', null),
        );
        echo '<nav class="rhr-nav" aria-label="Tracker navigation">';
        foreach ($tabs as $k => $v) {
            echo '<a class="' . ($tab === $k ? 'active' : '') . '" href="' . esc_url($this->url(array('tab' => $k))) . '">' . esc_html($v[0]) . ($v[1] !== null ? ' <span class="rhr-nav-count">' . number_format_i18n((int) $v[1]) . '</span>' : '') . '</a>';
        }
        echo '</nav>';
    }

    private function form_start($action, $class = 'rhr-form') {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="' . esc_attr($class) . '"><input type="hidden" name="action" value="' . esc_attr($action) . '">' . wp_nonce_field('rhr_iot_admin', '_wpnonce', true, false); // phpcs:ignore
    }

    private function toggle($name, $checked, $label, $desc = '') {
        return '<label class="rhr-switch"><input type="checkbox" name="' . esc_attr($name) . '" value="1" ' . checked($checked, 1, false) . '><span class="rhr-switch-ui"></span><span class="rhr-switch-text"><b>' . esc_html($label) . '</b>' . ($desc ? '<small>' . esc_html($desc) . '</small>' : '') . '</span></label>';
    }

    /* ================================================================
     * Dashboard tab
     * ================================================================ */

    private function kpi($icon, $label, $value, $sub = '', $tone = 'blue') {
        echo '<div class="rhr-kpi rhr-tone-' . esc_attr($tone) . '"><span class="rhr-kpi-ico">' . $this->icon($icon) . '</span><div class="rhr-kpi-body"><span class="rhr-kpi-label">' . esc_html($label) . '</span><b class="rhr-kpi-value">' . $value . '</b>' . ($sub ? '<span class="rhr-kpi-sub">' . $sub . '</span>' : '') . '</div></div>'; // phpcs:ignore -- value pre-escaped
    }

    private function dashboard_tab($s) {
        $d = $this->dashboard_data();
        echo '<div class="rhr-kpis">';
        $this->kpi('users', 'Active incomplete', esc_html(number_format_i18n($d['active'])), esc_html($d['uncalled'] . ' জনকে এখনো কল করা হয়নি'), 'orange');
        $this->kpi('money', 'Revenue waiting', $this->money($d['active_value']), 'Incomplete লিডের মোট কার্ট ভ্যালু', 'red');
        $this->kpi('check', 'Recovered (30 days)', esc_html(number_format_i18n($d['recovered'])), $this->money($d['recovered_value']) . ' উদ্ধার', 'green');
        $this->kpi('trend', 'Recovery rate', esc_html($d['rate'] . '%'), esc_html($d['converted30'] . ' কল করে · ' . $d['ordered30'] . ' পরে নিজে অর্ডার করেছে'), 'purple');
        $this->kpi('clock', 'Today', esc_html(number_format_i18n($d['today'])), esc_html('গত ৭ দিনে ' . number_format_i18n($d['week']) . ' টি লিড'), 'blue');
        $this->kpi('cart', 'Avg. cart value', $this->money($d['avg_cart']), 'গত ৩০ দিনের লিড', 'teal');
        $this->kpi('users', 'Returning customers', esc_html(number_format_i18n($d['repeat'])), 'আগে অর্ডার করেছে এমন Incomplete', 'indigo');
        $this->kpi('shield', 'Blocked attempts', esc_html(number_format_i18n($d['blocked_attempts'])), !empty($s['blocker_enabled']) ? 'Order Blocker চালু' : 'Order Blocker বন্ধ', 'slate');
        echo '</div>';

        echo '<div class="rhr-grid-2">';
        // Chart.
        echo '<section class="rhr-card rhr-span-2"><div class="rhr-card-head"><div><h3>Last 14 days</h3><p>নতুন Incomplete লিড বনাম উদ্ধার হওয়া অর্ডার</p></div><div class="rhr-legend"><span class="l1"></span>Leads <span class="l2"></span>Recovered</div></div>';
        echo $this->bar_chart($d['series']); // phpcs:ignore
        echo '</section>';

        // Sources.
        echo '<section class="rhr-card"><div class="rhr-card-head"><div><h3>Traffic source</h3><p>কোন বিজ্ঞাপন/চ্যানেল থেকে লিড আসছে (৩০ দিন)</p></div></div>';
        echo $this->hbars($d['sources'], 'source'); // phpcs:ignore
        echo '</section>';

        // Products.
        echo '<section class="rhr-card"><div class="rhr-card-head"><div><h3>Top abandoned products</h3><p>সবচেয়ে বেশি কার্টে রেখে চলে যাওয়া প্রোডাক্ট</p></div></div>';
        if (!$d['products']) echo '<div class="rhr-empty-sm">এখনো ডাটা নেই।</div>';
        else {
            echo '<ul class="rhr-product-rank">';
            foreach ($d['products'] as $i => $p) {
                $thumb = '';
                if ($p['id'] && ($prod = wc_get_product($p['id']))) $thumb = $prod->get_image(array(40, 40));
                echo '<li><span class="rhr-rank">' . ($i + 1) . '</span><span class="rhr-thumb">' . ($thumb ?: $this->icon('cart')) . '</span><span class="rhr-pname">' . esc_html($p['name']) . '<small>' . (int) $p['qty'] . ' pcs · ' . $this->money($p['value']) . '</small></span><b>' . (int) $p['leads'] . '</b></li>'; // phpcs:ignore
            }
            echo '</ul>';
        }
        echo '</section>';

        // Follow-up pipeline + device.
        $fs = self::follow_statuses();
        $fmap = array();
        foreach ((array) $d['follow'] as $f) $fmap[$f['s']] = (int) $f['c'];
        echo '<section class="rhr-card"><div class="rhr-card-head"><div><h3>Call follow-up pipeline</h3><p>Incomplete লিড কোন ধাপে আছে</p></div></div><div class="rhr-pipeline">';
        foreach ($fs as $k => $label) {
            echo '<a class="rhr-pipe rhr-fs-' . esc_attr($k) . '" href="' . esc_url($this->url(array('tab' => 'incomplete', 'fs' => $k))) . '"><b>' . (int) ($fmap[$k] ?? 0) . '</b><span>' . esc_html($label) . '</span></a>';
        }
        echo '</div></section>';

        echo '<section class="rhr-card"><div class="rhr-card-head"><div><h3>Device &amp; peak hours</h3><p>কোন সময়ে সবচেয়ে বেশি চেকআউট ছেড়ে যায়</p></div></div>';
        echo $this->hbars($d['devices'], 'device'); // phpcs:ignore
        echo $this->hour_chart($d['hours']); // phpcs:ignore
        echo '</section>';

        // Recent leads.
        echo '<section class="rhr-card rhr-span-2"><div class="rhr-card-head"><div><h3>Latest incomplete leads</h3><p>দ্রুত কল বা WhatsApp করে অর্ডার কনফার্ম করুন</p></div><a class="rhr-btn rhr-btn-ghost" href="' . esc_url($this->url(array('tab' => 'incomplete'))) . '">সব দেখুন →</a></div>';
        if (!$d['recent']) echo '<div class="rhr-empty"><strong>কোনো Incomplete লিড নেই</strong><span>চেকআউটে কেউ ফোন নাম্বার দিয়ে অর্ডার না করলে এখানে দেখাবে।</span></div>';
        else {
            echo '<div class="rhr-recent">';
            foreach ($d['recent'] as $r) {
                $items = json_decode((string) $r['cart_data'], true);
                $pname = is_array($items) && $items ? ($items[0]['name'] ?? '') . (count($items) > 1 ? ' +' . (count($items) - 1) : '') : '—';
                echo '<div class="rhr-recent-item"><span class="rhr-avatar">' . esc_html(self::initial($r['name'] ?: '?')) . '</span><div class="rhr-recent-main"><b>' . esc_html($r['name'] ?: 'Unknown') . '</b><span>' . esc_html($pname) . ' · ' . esc_html($this->ago($r['created_at'])) . '</span>' . ($r['billing_address'] ? '<span class="rhr-recent-addr">📍 ' . esc_html(preg_replace('/\s+/', ' ', $r['billing_address'])) . '</span>' : '') . '</div><span class="rhr-recent-total">' . $this->money($r['total'], $r['currency']) . '</span><div class="rhr-recent-actions">' . $this->contact_buttons($r, $s) . '</div></div>'; // phpcs:ignore
            }
            echo '</div>';
        }
        echo '</section>';
        echo '</div>';
    }

    private function bar_chart($series) {
        $max = 1;
        foreach ($series as $p) $max = max($max, $p['leads'], $p['recovered']);
        $w = 760; $h = 230; $pad = 28; $n = count($series);
        $slot = ($w - $pad) / max(1, $n);
        $bw = max(6, min(18, $slot / 3));
        $svg = '<div class="rhr-chart"><svg viewBox="0 0 ' . $w . ' ' . ($h + 30) . '" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Leads vs recovered chart">';
        for ($g = 0; $g <= 4; $g++) {
            $y = round($h - ($h - 10) * $g / 4, 1);
            $svg .= '<line x1="' . $pad . '" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '" class="grid"/><text x="0" y="' . ($y + 4) . '" class="ax">' . round($max * $g / 4) . '</text>';
        }
        $i = 0;
        foreach ($series as $p) {
            $x = $pad + $slot * $i + ($slot - $bw * 2 - 3) / 2;
            $h1 = round(($h - 10) * $p['leads'] / $max, 1);
            $h2 = round(($h - 10) * $p['recovered'] / $max, 1);
            $svg .= '<rect class="b1" x="' . round($x, 1) . '" y="' . ($h - $h1) . '" width="' . $bw . '" height="' . max(0, $h1) . '" rx="3"><title>' . esc_attr($p['label'] . ': ' . $p['leads'] . ' leads') . '</title></rect>';
            $svg .= '<rect class="b2" x="' . round($x + $bw + 3, 1) . '" y="' . ($h - $h2) . '" width="' . $bw . '" height="' . max(0, $h2) . '" rx="3"><title>' . esc_attr($p['label'] . ': ' . $p['recovered'] . ' recovered') . '</title></rect>';
            if ($i % 2 === 0 || $n <= 7) $svg .= '<text x="' . round($x + $bw, 1) . '" y="' . ($h + 20) . '" class="ax" text-anchor="middle">' . esc_html($p['label']) . '</text>';
            $i++;
        }
        return $svg . '</svg></div>';
    }

    private function hbars($rows, $kind) {
        if (!$rows) return '<div class="rhr-empty-sm">এখনো ডাটা নেই।</div>';
        $max = 1; $sum = 0;
        foreach ($rows as $r) { $max = max($max, (int) $r['c']); $sum += (int) $r['c']; }
        $out = '<ul class="rhr-hbars">';
        foreach ($rows as $r) {
            $pct = $sum ? round($r['c'] / $sum * 100) : 0;
            $slug = sanitize_html_class(strtolower($r['s']));
            $link = $kind === 'source' ? $this->url(array('tab' => 'incomplete', 'src' => $r['s'] === 'Unknown' ? '' : $r['s'])) : '';
            $label = esc_html($r['s']);
            $out .= '<li class="rhr-hb-' . $slug . '"><span class="rhr-hb-label">' . ($link ? '<a href="' . esc_url($link) . '">' . $label . '</a>' : $label) . '</span><span class="rhr-hb-track"><i style="width:' . round($r['c'] / $max * 100) . '%"></i></span><span class="rhr-hb-val">' . (int) $r['c'] . ' <small>' . $pct . '%</small></span></li>';
        }
        return $out . '</ul>';
    }

    private function hour_chart($hours) {
        $max = max(1, max($hours));
        $out = '<div class="rhr-hours" aria-label="Leads by hour">';
        foreach ($hours as $h => $c) {
            $label = ($h % 12 ?: 12) . ($h < 12 ? 'am' : 'pm');
            $out .= '<span title="' . esc_attr($label . ': ' . $c) . '" style="--v:' . round($c / $max * 100) . '%"><i></i>' . ($h % 3 === 0 ? '<em>' . esc_html($label) . '</em>' : '') . '</span>';
        }
        return $out . '</div>';
    }

    /* ================================================================
     * Leads tabs
     * ================================================================ */

    private function contact_buttons($r, $s) {
        $phone = RHR_IOT_Security::clean_phone($r['phone']);
        if ($phone === '') return '';
        $tel = preg_replace('/[^0-9+]/', '', $phone);
        $wa = $this->wa_link($phone, $this->lead_message($r, $s));
        return '<a class="rhr-icon-btn rhr-call" href="tel:' . esc_attr($tel) . '" title="Call">' . $this->icon('phone') . '<span>Call</span></a>'
            . ($wa ? '<a class="rhr-icon-btn rhr-wa" href="' . esc_url($wa) . '" target="_blank" rel="noopener" title="WhatsApp recovery message">' . $this->icon('wa') . '<span>WhatsApp</span></a>' : '');
    }

    private function leads_tab($tab, $s) {
        global $wpdb;
        $f = $this->filters();
        $t = RHR_IOT_DB::incomplete_table();
        $where = $this->where_sql($tab, $f);
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE {$where}");
        $pages = max(1, (int) ceil($total / $this->per_page));
        $paged = min($f['paged'], $pages);
        $offset = ($paged - 1) * $this->per_page;
        $order_col = $tab === 'incomplete' ? 'created_at' : 'updated_at';
        $rows = $wpdb->get_results("SELECT * FROM {$t} WHERE {$where} ORDER BY {$order_col} DESC, id DESC LIMIT {$offset}, {$this->per_page}", ARRAY_A);
        $value = (float) $wpdb->get_var("SELECT COALESCE(SUM(total),0) FROM {$t} WHERE {$where}");

        $titles = array(
            'incomplete' => array('Incomplete Leads', 'চেকআউটে ফোন নাম্বার দিয়েছে কিন্তু অর্ডার করেনি — শুধু এরাই এখানে থাকে। অর্ডার করলে সাথে সাথে এখান থেকে সরে যায়।'),
            'converted' => array('Recovered by you', 'কল/WhatsApp করে আপনি নিজে অর্ডার তৈরি করেছেন।'),
            'cancelled' => array('Cancelled Leads', 'আগ্রহী নয়/ভুল নাম্বার — চাইলে আবার Incomplete এ ফিরিয়ে আনতে পারবেন।'),
        );
        $sources = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT source FROM {$t} WHERE status=%s AND source<>'' ORDER BY source", $tab));
        $fsl = self::follow_statuses();
        $export = wp_nonce_url(add_query_arg(array('action' => 'rhr_iot_export', 'tab' => $tab, 's' => $f['s'], 'period' => $f['period'], 'fs' => $f['fs'], 'src' => $f['src']), admin_url('admin-post.php')), 'rhr_iot_admin');
        ?>
        <section class="rhr-card rhr-leads-card">
            <div class="rhr-card-head">
                <div><h3><?php echo esc_html($titles[$tab][0]); ?></h3><p><?php echo esc_html($titles[$tab][1]); ?></p></div>
                <div class="rhr-head-stats"><span><b><?php echo number_format_i18n($total); ?></b> leads</span><span><b><?php echo $this->money($value); // phpcs:ignore ?></b> value</span></div>
            </div>

            <form class="rhr-toolbar" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="rhr-iot"><input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
                <label class="rhr-search"><?php echo $this->icon('search'); // phpcs:ignore ?><input type="search" name="s" value="<?php echo esc_attr($f['s']); ?>" placeholder="নাম, ফোন, প্রোডাক্ট খুঁজুন…"></label>
                <select name="period">
                    <?php foreach (array('all' => 'All time', 'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days') as $k => $v) echo '<option value="' . esc_attr($k) . '" ' . selected($f['period'], $k, false) . '>' . esc_html($v) . '</option>'; ?>
                </select>
                <?php if ($tab === 'incomplete') : ?>
                <select name="fs"><option value="">All follow-up</option><?php foreach ($fsl as $k => $v) echo '<option value="' . esc_attr($k) . '" ' . selected($f['fs'], $k, false) . '>' . esc_html($v) . '</option>'; ?></select>
                <?php endif; ?>
                <select name="src"><option value="">All sources</option><?php foreach ((array) $sources as $src) echo '<option value="' . esc_attr($src) . '" ' . selected($f['src'], $src, false) . '>' . esc_html($src) . '</option>'; ?></select>
                <button class="rhr-btn rhr-btn-primary" type="submit">Filter</button>
                <?php if ($f['s'] !== '' || $f['period'] !== 'all' || $f['fs'] !== '' || $f['src'] !== '') : ?><a class="rhr-btn rhr-btn-ghost" href="<?php echo esc_url($this->url(array('tab' => $tab))); ?>">Reset</a><?php endif; ?>
                <a class="rhr-btn rhr-btn-ghost rhr-ml-auto" href="<?php echo esc_url($export); ?>"><?php echo $this->icon('download'); // phpcs:ignore ?>Export CSV</a>
            </form>

            <?php $this->form_start('rhr_iot_bulk', 'rhr-bulk-form'); ?>
                <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
                <div class="rhr-bulkbar">
                    <label class="rhr-check-all"><input type="checkbox" class="rhr-select-all"> Select all</label>
                    <select name="bulk">
                        <option value="">Bulk action</option>
                        <?php if ($tab === 'incomplete') : ?>
                            <option value="cancel">Move to Cancelled</option>
                            <?php foreach ($fsl as $k => $v) echo '<option value="fs_' . esc_attr($k) . '">Mark: ' . esc_html($v) . '</option>'; ?>
                        <?php endif; ?>
                        <?php if ($tab === 'cancelled') : ?><option value="restore">Restore to Incomplete</option><?php endif; ?>
                        <option value="delete">Delete permanently</option>
                    </select>
                    <button type="submit" class="rhr-btn rhr-btn-light rhr-bulk-apply">Apply</button>
                </div>

                <div class="rhr-table-wrap">
                <table class="rhr-table">
                    <thead><tr><th class="rhr-col-cb"></th><th>Customer</th><th>Phone</th><th>Courier Score</th><th>Products</th><th>Total</th><th><?php echo $tab === 'incomplete' ? 'Follow-up' : 'Result'; ?></th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php
                    if (!$rows) {
                        echo '<tr><td colspan="8"><div class="rhr-empty"><strong>কোনো লিড পাওয়া যায়নি</strong><span>' . ($tab === 'incomplete' ? 'চেকআউটে কেউ ফোন নাম্বার দিয়ে অর্ডার না করলে এখানে অটোমেটিক দেখাবে।' : 'এই তালিকা এখনো খালি।') . '</span></div></td></tr>';
                    }
                    $cached = RHR_IOT_Courier::instance()->cached_many(wp_list_pluck((array) $rows, 'phone_key'));
                    foreach ((array) $rows as $r) $this->lead_row($r, $tab, $s, $cached);
                    ?>
                    </tbody>
                </table>
                </div>
            </form>
            <?php $this->pagination($tab, $f, $paged, $pages, $total); ?>
        </section>
        <?php
    }

    private function lead_row($r, $tab, $s, $cached) {
        $items = json_decode((string) $r['cart_data'], true);
        $fsl = self::follow_statuses();
        $name = $r['name'] !== '' ? $r['name'] : 'Unknown';
        $initial = self::initial($name);
        $phone = RHR_IOT_Security::clean_phone($r['phone']);
        $src = $r['source'] ?: '';
        ?>
        <tr class="rhr-row rhr-fsrow-<?php echo esc_attr($r['follow_status']); ?>">
            <td class="rhr-col-cb" data-label=""><input type="checkbox" name="ids[]" value="<?php echo (int) $r['id']; ?>" class="rhr-cb"></td>
            <td data-label="Customer" class="rhr-col-customer">
                <div class="rhr-cust">
                    <span class="rhr-avatar"><?php echo esc_html($initial); ?></span>
                    <div>
                        <b><?php echo esc_html($name); ?></b>
                        <span class="rhr-time" title="<?php echo esc_attr($this->local_date($r['created_at'])); ?>"><?php echo esc_html($this->ago($tab === 'incomplete' ? $r['created_at'] : $r['updated_at'])); ?></span>
                        <div class="rhr-tags">
                            <?php if ($src) : ?><span class="rhr-tag rhr-src-<?php echo esc_attr(sanitize_html_class(strtolower($src))); ?>" title="<?php echo esc_attr(trim($r['utm_campaign'] . ' ' . $r['referrer'])); ?>"><?php echo esc_html($src); ?></span><?php endif; ?>
                            <?php if ($r['device']) : ?><span class="rhr-tag"><?php echo esc_html($r['device'] . ($r['browser'] ? ' · ' . $r['browser'] : '')); ?></span><?php endif; ?>
                            <?php if ((int) $r['prev_orders'] > 0) : ?><span class="rhr-tag rhr-tag-repeat" title="এই নাম্বারে আগে অর্ডার হয়েছে"><?php echo (int) $r['prev_orders']; ?>× ordered before</span><?php endif; ?>
                            <?php if ((int) $r['capture_count'] > 3) : ?><span class="rhr-tag rhr-tag-hot" title="চেকআউটে অনেকবার এসেছে">🔥 Hot</span><?php endif; ?>
                        </div>
                        <?php if ($r['billing_address']) : ?><div class="rhr-addr" title="Address">📍 <?php echo esc_html(preg_replace('/\s+/', ' ', $r['billing_address'])); ?></div><?php endif; ?>
                        <?php if ($r['ip_address']) : ?><small class="rhr-muted rhr-ip">IP: <?php echo esc_html($r['ip_address']); ?></small><?php endif; ?>
                    </div>
                </div>
            </td>
            <td data-label="Phone">
                <?php if ($phone) : ?>
                <div class="rhr-phone">
                    <a class="rhr-phone-num" href="tel:<?php echo esc_attr(preg_replace('/[^0-9+]/', '', $phone)); ?>"><?php echo esc_html($phone); ?></a>
                    <button type="button" class="rhr-copy" data-copy="<?php echo esc_attr($phone); ?>" title="Copy"><?php echo $this->icon('copy'); // phpcs:ignore ?></button>
                </div>
                <div class="rhr-contact"><?php echo $this->contact_buttons($r, $s); // phpcs:ignore ?></div>
                <?php else : ?>—<?php endif; ?>
                <?php if ($r['email']) : ?><small class="rhr-muted rhr-email"><?php echo esc_html($r['email']); ?></small><?php endif; ?>
            </td>
            <td data-label="Courier Score" class="rhr-col-courier">
                <div class="rhr-cell-courier">
                <?php
                $c = isset($cached[$r['phone_key']]) ? $cached[$r['phone_key']] : null;
                if (RHR_IOT_Security::bd_local($phone) === '') echo '<span class="rhr-muted">—</span>';
                elseif ($c) echo RHR_IOT_Courier::instance()->badge_html($c, true); // phpcs:ignore
                else echo RHR_IOT_Courier::instance()->check_button($phone); // phpcs:ignore
                ?>
                </div>
            </td>
            <td data-label="Products" class="rhr-col-products">
                <?php
                if (is_array($items) && $items) {
                    foreach ($items as $i) {
                        $thumb = '';
                        $pid = (int) ($i['product_id'] ?? 0);
                        if ($pid && ($p = wc_get_product($pid))) $thumb = $p->get_image(array(36, 36));
                        echo '<div class="rhr-item"><span class="rhr-thumb">' . ($thumb ?: $this->icon('cart')) . '</span><span>' . esc_html($i['name'] ?? 'Product') . ' <em>× ' . absint($i['quantity'] ?? 1) . '</em></span></div>'; // phpcs:ignore
                    }
                } else echo '<span class="rhr-muted">কার্ট খালি</span>';
                ?>
            </td>
            <td data-label="Total" class="rhr-col-total"><b><?php echo $this->money($r['total'], $r['currency']); // phpcs:ignore ?></b></td>
            <td data-label="<?php echo $tab === 'incomplete' ? 'Follow-up' : 'Result'; ?>" class="rhr-col-follow">
                <?php if ($tab === 'incomplete') : ?>
                    <select class="rhr-follow" data-id="<?php echo (int) $r['id']; ?>">
                        <?php foreach ($fsl as $k => $v) echo '<option value="' . esc_attr($k) . '" ' . selected($r['follow_status'], $k, false) . '>' . esc_html($v) . '</option>'; ?>
                    </select>
                    <details class="rhr-note" <?php echo $r['note'] ? 'open' : ''; ?>><summary>Note</summary>
                        <textarea rows="2" data-id="<?php echo (int) $r['id']; ?>" placeholder="কলের নোট লিখুন…"><?php echo esc_textarea((string) $r['note']); ?></textarea>
                        <button type="button" class="rhr-btn-mini rhr-save-note" data-id="<?php echo (int) $r['id']; ?>">Save note</button>
                    </details>
                <?php else :
                    $oid = (int) $r['converted_order_id'];
                    $o = $oid ? wc_get_order($oid) : null;
                    if ($o) echo '<a class="rhr-order-link" href="' . esc_url($o->get_edit_order_url()) . '">Order #' . esc_html($o->get_order_number()) . '</a><span class="rhr-status-pill">' . esc_html(wc_get_order_status_name($o->get_status())) . '</span>';
                    else echo '<span class="rhr-status-pill">' . esc_html(ucfirst($r['status'])) . '</span>';
                    if ($r['note']) echo '<small class="rhr-muted">' . esc_html($r['note']) . '</small>';
                endif; ?>
            </td>
            <td data-label="Actions" class="rhr-col-actions"><div class="rhr-actions">
                <?php if ($tab === 'incomplete') : ?>
                    <a class="rhr-btn rhr-btn-primary rhr-btn-sm" href="<?php echo esc_url($this->action_url('rhr_iot_lead_action', $r['id'], 'convert')); ?>" onclick="return confirm('এই লিড থেকে একটি অর্ডার তৈরি হবে। নিশ্চিত?');">Create Order</a>
                    <a class="rhr-btn rhr-btn-light rhr-btn-sm" href="<?php echo esc_url($this->action_url('rhr_iot_lead_action', $r['id'], 'cancel')); ?>">Cancel</a>
                <?php elseif ($tab === 'cancelled') : ?>
                    <a class="rhr-btn rhr-btn-light rhr-btn-sm" href="<?php echo esc_url($this->action_url('rhr_iot_lead_action', $r['id'], 'restore')); ?>">Restore</a>
                <?php endif; ?>
                <a class="rhr-btn rhr-btn-danger rhr-btn-sm" data-confirm="1" href="<?php echo esc_url($this->action_url('rhr_iot_lead_action', $r['id'], 'delete', array('back' => $tab))); ?>">Delete</a>
            </div></td>
        </tr>
        <?php
    }

    private function pagination($tab, $f, $paged, $pages, $total) {
        if ($pages <= 1) return;
        $base = array('tab' => $tab, 's' => $f['s'], 'period' => $f['period'], 'fs' => $f['fs'], 'src' => $f['src']);
        echo '<div class="rhr-pagination"><span>Page ' . (int) $paged . ' of ' . (int) $pages . ' · ' . number_format_i18n($total) . ' leads</span><div>';
        if ($paged > 1) echo '<a class="rhr-btn rhr-btn-light rhr-btn-sm" href="' . esc_url($this->url(array_merge($base, array('paged' => $paged - 1)))) . '">← Prev</a>';
        $start = max(1, $paged - 2); $end = min($pages, $paged + 2);
        for ($i = $start; $i <= $end; $i++) echo '<a class="rhr-btn rhr-btn-sm ' . ($i === $paged ? 'rhr-btn-primary' : 'rhr-btn-light') . '" href="' . esc_url($this->url(array_merge($base, array('paged' => $i)))) . '">' . (int) $i . '</a>';
        if ($paged < $pages) echo '<a class="rhr-btn rhr-btn-light rhr-btn-sm" href="' . esc_url($this->url(array_merge($base, array('paged' => $paged + 1)))) . '">Next →</a>';
        echo '</div></div>';
    }

    /* ================================================================
     * Courier tab
     * ================================================================ */

    private function secret_input($name, $label, $s) {
        $has = !empty($s[$name]);
        return '<label>' . esc_html($label) . '<input type="password" name="' . esc_attr($name) . '" value="" autocomplete="new-password" placeholder="' . ($has ? '•••••••• (saved — change only if needed)' : esc_attr($label)) . '"></label>'
            . ($has ? '<label class="rhr-inline-check"><input type="checkbox" name="' . esc_attr($name) . '_clear" value="1"> Remove saved</label>' : '');
    }

    private function courier_tab($s) {
        $courier = RHR_IOT_Courier::instance();
        ?>
        <div class="rhr-grid-2">
        <section class="rhr-card rhr-span-2 rhr-checker">
            <div class="rhr-card-head"><div><h3>Courier Success Rate Check</h3><p>কাস্টমারের ফোন নাম্বার দিয়ে Steadfast, Pathao ও RedX এ তার আগের ডেলিভারি সাকসেস রেট দেখুন — ফেক অর্ডার থেকে বাঁচুন।</p></div></div>
            <form class="rhr-check-form" id="rhr-check-form">
                <label class="rhr-search rhr-search-lg"><?php echo $this->icon('phone'); // phpcs:ignore ?><input type="tel" id="rhr-check-phone" placeholder="01XXXXXXXXX" required></label>
                <label class="rhr-inline-check"><input type="checkbox" id="rhr-check-force" value="1"> ক্যাশ ছাড়া নতুন করে চেক</label>
                <button class="rhr-btn rhr-btn-primary rhr-btn-lg" type="submit"><?php echo $this->icon('shield'); // phpcs:ignore ?>Check Now</button>
            </form>
            <div id="rhr-check-result" class="rhr-check-result"></div>
            <?php
            $sf_limited = get_transient('rhr_iot_sf_limited');
            $sf_used = (int) get_transient('rhr_iot_sf_used_' . wp_date('Ymd'));
            if ($courier->configured('steadfast', $s)) {
                echo '<div class="rhr-alert ' . ($sf_limited ? 'rhr-alert-warn' : 'rhr-alert-ok') . '">Steadfast আজ ' . (int) $sf_used . 'টি নাম্বার চেক করা হয়েছে। ' . ($sf_limited ? esc_html($sf_limited) : 'Steadfast দিনে সীমিত সংখ্যক (সাধারণত ১০টি) ফ্রড-চেক করতে দেয়, তাই অটো চেক ৭টির পর থামে আর বাকিগুলো আপনার ম্যানুয়াল চেকের জন্য থাকে। একই নাম্বার ২৪ ঘণ্টা ক্যাশ থেকে দেখায়।') . '</div>';
                if (get_option('rhr_iot_sf_password_notice')) echo '<div class="rhr-alert rhr-alert-warn">Steadfast আপনার অ্যাকাউন্টের পাসওয়ার্ড পরিবর্তন করতে বলছে। steadfast.com.bd তে লগইন করে পাসওয়ার্ড বদলে এখানে নতুন পাসওয়ার্ড দিন।</div>';
            }
            ?>
            <?php if (!$courier->any_configured()) : ?>
                <div class="rhr-alert rhr-alert-warn">এখনো কোনো কুরিয়ার কানেক্ট করা নেই। নিচে আপনার মার্চেন্ট অ্যাকাউন্টের লগইন দিন। কানেক্ট না থাকলেও আপনার নিজের স্টোরের অর্ডার হিস্টোরি দিয়ে রেট দেখাবে।</div>
            <?php endif; ?>
        </section>

        <section class="rhr-card rhr-span-2">
            <?php $this->form_start('rhr_iot_save_courier'); ?>
            <div class="rhr-card-head"><div><h3>Courier accounts</h3><p>আপনার নিজের মার্চেন্ট প্যানেলের লগইন। পাসওয়ার্ড এনক্রিপ্ট করে সেভ হয়, কাউকে দেখানো হয় না।</p></div></div>
            <div class="rhr-setting-grid">
                <?php echo $this->toggle('courier_enabled', $s['courier_enabled'], 'Courier Score চালু', 'Incomplete লিস্ট ও WooCommerce Orders পেজে Courier Score কলাম'); // phpcs:ignore ?>
                <?php echo $this->toggle('courier_auto_order', $s['courier_auto_order'], 'নতুন অর্ডারে অটো চেক', 'অর্ডার আসার সাথে সাথে ব্যাকগ্রাউন্ডে স্কোর চেক হয়ে সেভ হবে'); // phpcs:ignore ?>
                <?php echo $this->toggle('courier_auto_list', $s['courier_auto_list'], 'Orders পেজে অটো স্কোর', 'যেসব অর্ডারের স্কোর নেই, Orders পেজ খুললেই নিজে থেকে চেক হয়ে দেখাবে, Check চাপতে হবে না'); // phpcs:ignore ?>
            </div>

            <div class="rhr-courier-accounts">
                <?php
                $acc = array(
                    'steadfast' => array('Steadfast', 'steadfast.com.bd → মার্চেন্ট প্যানেল → API সেকশন থেকে Api Key ও Secret Key। লগইনও দিয়ে রাখুন, API কাজ না করলে লগইন দিয়ে চেক হবে।',
                        array(array('steadfast_api_key', 'Api Key', 'text'), array('steadfast_secret_key', 'Secret Key', 'secret'), array('steadfast_email', 'Login email', 'text'), array('steadfast_password', 'Login password', 'password'))),
                    'pathao' => array('Pathao', 'merchant.pathao.com → Developers API থেকে Client ID ও Client Secret। Pathao এর API তে লগইন ইমেইল ও পাসওয়ার্ডও লাগে।',
                        array(array('pathao_client_id', 'Client ID', 'text'), array('pathao_client_secret', 'Client Secret', 'secret'), array('pathao_email', 'Login email', 'text'), array('pathao_password', 'Login password', 'password'))),
                    'redx' => array('RedX', 'redx.com.bd মার্চেন্ট প্যানেল → API থেকে API Token। লগইন ফোন ও পাসওয়ার্ডও দিয়ে রাখুন, token দিয়ে না হলে লগইন দিয়ে চেক হবে।',
                        array(array('redx_api_token', 'API Token', 'secret'), array('redx_phone', 'Login phone', 'text'), array('redx_password', 'Login password', 'password'))),
                );
                foreach ($acc as $id => $a) :
                    $ok = $courier->configured($id, $s);
                    ?>
                    <div class="rhr-acc rhr-c-<?php echo esc_attr($id); ?>">
                        <div class="rhr-acc-head"><strong><?php echo esc_html($a[0]); ?></strong><span class="rhr-chip <?php echo $ok ? 'on' : 'off'; ?>"><i></i><?php echo $ok ? 'Connected' : 'Not connected'; ?></span></div>
                        <small class="rhr-muted"><?php echo esc_html($a[1]); ?></small>
                        <?php foreach ($a[2] as $f) :
                            if ($f[2] === 'text') : ?>
                                <label><?php echo esc_html($f[1]); ?><input type="text" name="<?php echo esc_attr($f[0]); ?>" value="<?php echo esc_attr($s[$f[0]]); ?>" autocomplete="off"></label>
                            <?php elseif ($f[2] === 'secret') :
                                echo $this->secret_input($f[0], $f[1], $s); // phpcs:ignore
                            else : ?>
                                <label><?php echo esc_html($f[1]); ?><input type="password" name="<?php echo esc_attr($id); ?>_password" value="" autocomplete="new-password" placeholder="<?php echo $s[$id . '_password'] !== '' ? '•••••••• (saved — change only if needed)' : 'Password'; ?>"></label>
                                <?php if ($s[$id . '_password'] !== '') : ?><label class="rhr-inline-check"><input type="checkbox" name="<?php echo esc_attr($id); ?>_clear" value="1"> Remove saved password</label><?php endif; ?>
                            <?php endif;
                        endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="rhr-setting-grid">
                <label>Result cache (hours)<input type="number" min="1" max="720" name="courier_cache_hours" value="<?php echo (int) $s['courier_cache_hours']; ?>"><small>একই নাম্বার বারবার কুরিয়ারে না পাঠিয়ে এই সময় পর্যন্ত সেভ রেজাল্ট দেখাবে।</small></label>
            </div>
            <div class="rhr-info">
                <strong>কীভাবে কাজ করে?</strong>
                <span>প্রতিটি কুরিয়ারে আগে API Key দিয়ে চেক হয়, কাজ না করলে লগইন দিয়ে। স্কোর হলো Steadfast, Pathao ও RedX এর ডেলিভারি মিলিয়ে মোট সাকসেস রেট, পাশে প্রতিটির আলাদা হিসাব (SF = Steadfast, PT = Pathao, RX = RedX)। সব Key ও পাসওয়ার্ড এনক্রিপ্ট করে সেভ হয়।</span>
            </div>
            <button class="rhr-btn rhr-btn-primary rhr-save">Save courier settings</button>
            </form>
        </section>
        </div>
        <?php
    }

    /* ================================================================
     * Blocker / buttons / settings
     * ================================================================ */

    private function blocker_tab($s) {
        global $wpdb;
        // Only people who actually tried to order the same product again are listed.
        // Normal completed orders are kept as hidden protection history.
        $rows = $wpdb->get_results('SELECT * FROM ' . RHR_IOT_DB::blocks_table() . ' WHERE attempts > 0 ORDER BY updated_at DESC LIMIT 300', ARRAY_A);
        $protected = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . RHR_IOT_DB::blocks_table() . ' WHERE active = 1');
        echo '<section class="rhr-card">';
        $this->form_start('rhr_iot_save_blocker');
        if (RHR_IOT_Security::clean_phone($s['contact_number']) === '') {
            $fallback = RHR_IOT_Security::contact_phone($s);
            echo '<div class="rhr-alert rhr-alert-warn">Contact Number দেওয়া নেই। ' . ($fallback !== '' ? 'আপাতত Call + WhatsApp ট্যাবের নাম্বার (' . esc_html($fallback) . ') দেখানো হচ্ছে।' : 'ব্লক হওয়া কাস্টমার কোনো নাম্বার দেখবে না — নিচে আপনার নাম্বার দিন।') . '</div>';
        }
        echo '<div class="rhr-card-head"><div><h3>Order Blocker</h3><p>প্রথম অর্ডার সবসময় স্বাভাবিকভাবে হয়। একই ব্যক্তি (একই ব্রাউজার, একই ফোন নাম্বার বা একই ডিভাইস) <b>একই প্রোডাক্ট</b> আবার অর্ডার করতে "অর্ডার" বাটনে ক্লিক করলে তখনই অর্ডার আটকে যাবে আর আপনার নাম্বারে যোগাযোগ করার মেসেজ দেখাবে। অন্য ল্যান্ডিং পেজের অন্য প্রোডাক্ট কিনতে পারবে। পেজে আগে থেকে কোনো বাটন বন্ধ হয় না।</p></div></div><div class="rhr-setting-grid">';
        echo $this->toggle('blocker_enabled', $s['blocker_enabled'], 'Enable Order Blocker', 'একই প্রোডাক্টের দ্বিতীয় অর্ডার আটকাবে'); // phpcs:ignore
        echo '<label>Contact Number<input type="text" name="contact_number" value="' . esc_attr($s['contact_number']) . '" placeholder="01XXXXXXXXX"><small>ব্লক মেসেজে এই নাম্বার দেখাবে ও Call বাটনে যাবে।</small></label>';
        echo '<label class="rhr-full">Blocked message title<input type="text" name="blocked_title" value="' . esc_attr($s['blocked_title']) . '"></label>';
        echo '<label class="rhr-full">Blocked Customer Message<textarea name="blocked_message" rows="3">' . esc_textarea($s['blocked_message']) . '</textarea><small>{phone} লিখলে আপনার নাম্বার বসে যাবে।</small></label>';
        echo '<label>Call Button Text<input type="text" name="call_button_text" value="' . esc_attr($s['call_button_text']) . '"></label>';
        echo '<label>WhatsApp Button Text<input type="text" name="whatsapp_button_text" value="' . esc_attr($s['whatsapp_button_text']) . '"></label>';
        echo '</div>';

        echo '<div class="rhr-field-group"><b>কোন অর্ডার আটকাবে?</b><div class="rhr-radios">';
        foreach (array(
            'product' => array('একই প্রোডাক্ট আবার অর্ডার করলে', 'Recommended — টি-শার্ট কিনলে আবার টি-শার্ট পারবে না, কিন্তু প্যান্ট কিনতে পারবে'),
            'category' => array('একই ক্যাটাগরির প্রোডাক্ট অর্ডার করলে', 'যেমন "T-Shirt" ক্যাটাগরির যেকোনো টি-শার্ট আর কেনা যাবে না'),
            'all' => array('যেকোনো প্রোডাক্ট (পুরো স্টোর)', 'একবার অর্ডার করলে আর কিছুই অর্ডার করতে পারবে না'),
        ) as $k => $v) {
            echo '<label class="rhr-radio"><input type="radio" name="block_scope" value="' . esc_attr($k) . '" ' . checked($s['block_scope'], $k, false) . '><span><b>' . esc_html($v[0]) . '</b><small>' . esc_html($v[1]) . '</small></span></label>';
        }
        echo '</div></div>';

        echo '<div class="rhr-field-group"><b>একই মানুষ কীভাবে চিনবে?</b><div class="rhr-radios">';
        foreach (array(
            'device' => array('ডিভাইস ফিঙ্গারপ্রিন্ট + ব্রাউজার + ফোন নাম্বার', 'Recommended — অন্য নাম/নাম্বার দিলে, কুকি মুছলে বা Incognito তেও একই ফোন/পিসি ধরা পড়বে'),
            'browser_phone' => array('একই ব্রাউজার অথবা একই ফোন নাম্বার', 'নরম — নাম্বার বদলালে ধরবে না'),
            'browser' => array('শুধু একই ব্রাউজার', 'সবচেয়ে নরম'),
        ) as $k => $v) {
            echo '<label class="rhr-radio"><input type="radio" name="block_mode" value="' . esc_attr($k) . '" ' . checked($s['block_mode'], $k, false) . '><span><b>' . esc_html($v[0]) . '</b><small>' . esc_html($v[1]) . '</small></span></label>';
        }
        echo '</div></div>';

        echo '<div class="rhr-setting-grid">';
        echo $this->toggle('block_same_network', $s['block_same_network'], 'ডিভাইস মিলের সাথে একই নেটওয়ার্ক (IP) ও লাগবে', 'চালু করলে ভুল করে অন্য কাস্টমার ব্লক হওয়ার সম্ভাবনা আরো কমে, তবে মোবাইল ডাটা বদলে আসা ফেক অর্ডার কম ধরবে'); // phpcs:ignore
        echo '<label>ব্লক কত দিন থাকবে (দিন)<input type="number" min="0" max="3650" name="block_days" value="' . (int) $s['block_days'] . '"><small>0 = সবসময়। যেমন 30 দিলে ৩০ দিন পর একই প্রোডাক্ট আবার কিনতে পারবে (রিপিট কাস্টমারের জন্য ভালো)।</small></label>';
        echo '</div><button class="rhr-btn rhr-btn-primary rhr-save">Save Order Blocker</button></form></section>';

        echo '<section class="rhr-card"><div class="rhr-card-head"><div><h3>Blocked customers</h3><p>শুধু যারা একই প্রোডাক্ট দ্বিতীয়বার অর্ডার করার চেষ্টা করে আটকে গেছে তারা এখানে আসবে। সাধারণ অর্ডার এখানে দেখায় না। Unblock করলে সে আবার সেই প্রোডাক্ট অর্ডার করতে পারবে।</p></div><span class="rhr-count">' . count((array) $rows) . ' blocked · ' . number_format_i18n($protected) . ' orders protected</span></div>';
        echo '<div class="rhr-table-wrap"><table class="rhr-table rhr-block-table"><thead><tr><th>Customer (first order)</th><th>Blocked product</th><th>Caught by</th><th>Last attempt</th><th>Attempts</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="7"><div class="rhr-empty"><strong>এখনো কেউ দ্বিতীয়বার অর্ডার করার চেষ্টা করেনি</strong><span>কেউ একই প্রোডাক্ট আবার অর্ডার করতে গেলে এখানে দেখাবে।</span></div></td></tr>';
        foreach ((array) $rows as $r) {
            $toggle = $this->action_url('rhr_iot_block_action', $r['id'], $r['active'] ? 'unblock' : 'block');
            $ids = array();
            if ($r['device_hash'] !== '') $ids[] = 'Device';
            if ($r['visitor_hash'] !== '') $ids[] = 'Browser';
            if ($r['phone_hash'] !== '') $ids[] = 'Phone';
            $order = $r['order_id'] ? wc_get_order((int) $r['order_id']) : null;
            echo '<tr><td data-label="Customer"><b>' . esc_html($r['customer_name'] ?: 'Unknown') . '</b><br><span class="rhr-muted">' . esc_html($r['display_phone']) . '</span>' . ($order ? '<br><a href="' . esc_url($order->get_edit_order_url()) . '">Order #' . esc_html($order->get_order_number()) . '</a>' : '') . '</td>'
                . '<td data-label="Product">' . ($r['product_names'] !== '' ? esc_html($r['product_names']) : '<span class="rhr-muted">সব প্রোডাক্ট</span>') . '</td>'
                . '<td data-label="Identified by"><div class="rhr-tags">' . implode('', array_map(function ($x) { return '<span class="rhr-tag">' . esc_html($x) . '</span>'; }, $ids)) . '</div></td>'
                . '<td data-label="Last attempt">' . esc_html($this->local_date($r['updated_at'])) . '</td><td data-label="Attempts"><b>' . absint($r['attempts']) . '</b></td>'
                . '<td data-label="Status"><span class="rhr-status-pill ' . ($r['active'] ? 'is-red' : 'is-green') . '">' . ($r['active'] ? 'Blocked' : 'Unblocked') . '</span></td>'
                . '<td data-label="Actions"><div class="rhr-actions"><a class="rhr-btn rhr-btn-light rhr-btn-sm" href="' . esc_url($toggle) . '">' . ($r['active'] ? 'Unblock' : 'Block') . '</a><a class="rhr-btn rhr-btn-danger rhr-btn-sm" data-confirm="1" href="' . esc_url($this->action_url('rhr_iot_block_action', $r['id'], 'delete')) . '">Delete</a></div></td></tr>';
        }
        echo '</tbody></table></div></section>';
    }

    private function buttons_tab($s) {
        echo '<section class="rhr-card">';
        $this->form_start('rhr_iot_save_buttons');
        echo '<div class="rhr-card-head"><div><h3>Floating Call + WhatsApp</h3><p>ওয়েবসাইটে ভাসমান কল ও WhatsApp বাটন। Order Blocker এর সাথে এর কোনো সম্পর্ক নেই।</p></div></div><div class="rhr-setting-grid">';
        echo $this->toggle('master_buttons', $s['master_buttons'], 'Enable floating buttons'); // phpcs:ignore
        echo $this->toggle('vibration_enabled', $s['vibration_enabled'], 'Vibration animation'); // phpcs:ignore
        echo $this->toggle('phone_enabled', $s['phone_enabled'], 'Enable Phone'); // phpcs:ignore
        echo $this->toggle('whatsapp_enabled', $s['whatsapp_enabled'], 'Enable WhatsApp'); // phpcs:ignore
        echo '<label>Phone number<input type="text" name="phone_number" value="' . esc_attr($s['phone_number']) . '"></label>';
        echo '<label>WhatsApp number<input type="text" name="whatsapp_number" value="' . esc_attr($s['whatsapp_number']) . '"></label>';
        echo '<label class="rhr-full">WhatsApp pre-filled message<textarea name="whatsapp_message" rows="2">' . esc_textarea($s['whatsapp_message']) . '</textarea><small>কাস্টমার WhatsApp বাটনে চাপলে এই মেসেজ লেখা অবস্থায় খুলবে। খালি রাখলে কোনো মেসেজ থাকবে না।</small></label>';
        echo '<label>Phone color<input type="color" name="phone_color" value="' . esc_attr($s['phone_color']) . '"></label>';
        echo '<label>WhatsApp color<input type="color" name="whatsapp_color" value="' . esc_attr($s['whatsapp_color']) . '"></label>';
        echo '<label>Icon size<input type="number" min="16" max="60" name="icon_size" value="' . absint($s['icon_size']) . '"></label>';
        echo '<label>Button size<input type="number" min="36" max="100" name="button_size" value="' . absint($s['button_size']) . '"></label>';
        echo '<label>Mobile size<input type="number" min="36" max="90" name="mobile_size" value="' . absint($s['mobile_size']) . '"></label>';
        echo '<label>Desktop size<input type="number" min="36" max="100" name="desktop_size" value="' . absint($s['desktop_size']) . '"></label>';
        echo '<label>Vibration interval (seconds)<input type="number" min="2" max="120" name="vibration_interval" value="' . absint($s['vibration_interval']) . '"></label>';
        echo '<label>Phone position<select name="phone_position"><option value="left" ' . selected($s['phone_position'], 'left', false) . '>Left</option><option value="right" ' . selected($s['phone_position'], 'right', false) . '>Right</option></select></label>';
        echo '<label>WhatsApp position<select name="whatsapp_position"><option value="left" ' . selected($s['whatsapp_position'], 'left', false) . '>Left</option><option value="right" ' . selected($s['whatsapp_position'], 'right', false) . '>Right</option></select></label>';
        echo '</div><button class="rhr-btn rhr-btn-primary rhr-save">Save Button Settings</button></form></section>';
    }

    private function settings_tab($s) {
        $statuses = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : array('wc-processing' => 'Processing');
        unset($statuses['wc-checkout-draft']);
        echo '<section class="rhr-card">';
        $this->form_start('rhr_iot_save_tracker');
        echo '<div class="rhr-card-head"><div><h3>Incomplete checkout tracker</h3><p>সব চেকআউট (WooCommerce, CartFlows, কাস্টম ল্যান্ডিং পেজ) অটোমেটিক ডিটেক্ট করে।</p></div></div>';
        echo '<div class="rhr-setting-grid">';
        echo $this->toggle('tracker_enabled', $s['tracker_enabled'], 'Enable incomplete checkout capture'); // phpcs:ignore
        echo $this->toggle('valid_bd_phone', $s['valid_bd_phone'], 'শুধু সঠিক বাংলাদেশি নাম্বার সেভ', '01XXXXXXXXX ফরম্যাট (১১ ডিজিট)। ভুল/অর্ধেক নাম্বার লিডে আসবে না'); // phpcs:ignore
        echo $this->toggle('ignore_admins', $s['ignore_admins'], 'Admin/Shop manager কে ট্র্যাক ও ব্লক করবে না', 'বন্ধ রাখুন — তাহলে আপনি নিজে লগইন অবস্থায় টেস্ট করলেও Incomplete ও Blocker কাজ করবে'); // phpcs:ignore
        echo $this->toggle('delete_data_on_uninstall', $s['delete_data_on_uninstall'], 'Plugin ডিলিট করলে সব ডাটা মুছে ফেলুন', 'বন্ধ থাকলে আপডেট/রি-ইন্সটলে লিড ও ব্লক রেকর্ড নিরাপদ থাকবে'); // phpcs:ignore
        echo '</div>';

        echo '<div class="rhr-field-group"><b>কখন লিড সেভ হবে?</b><div class="rhr-radios">';
        foreach (array('phone' => array('শুধু ফোন নাম্বার দিলেই', 'Recommended — সবচেয়ে বেশি লিড পাবেন'), 'phone_name' => array('ফোন + নাম দিলে', 'একটু কম কিন্তু পরিষ্কার লিড'), 'phone_name_address' => array('ফোন + নাম + ঠিকানা দিলে', 'শুধু সম্পূর্ণ তথ্যওয়ালা লিড')) as $k => $v) {
            echo '<label class="rhr-radio"><input type="radio" name="capture_rule" value="' . esc_attr($k) . '" ' . checked($s['capture_rule'], $k, false) . '><span><b>' . esc_html($v[0]) . '</b><small>' . esc_html($v[1]) . '</small></span></label>';
        }
        echo '</div></div>';

        echo '<div class="rhr-setting-grid">';
        echo '<label>Recovery window (minutes)<input type="number" min="0" max="1440" name="recovery_window" value="' . (int) $s['recovery_window'] . '"><small>অর্ডার করলে লিড সবসময় সাথে সাথে মুছে যায়। শুধু ড্যাশবোর্ডের হিসাবে: এত মিনিটের পরে অর্ডার করলে "উদ্ধার হয়েছে" হিসেবে গণনা হবে।</small></label>';
        echo '<label>Auto-delete old leads (days)<input type="number" min="0" max="3650" name="auto_delete_days" value="' . (int) $s['auto_delete_days'] . '"><small>0 = কখনো ডিলিট হবে না। পুরনো Incomplete/Cancelled লিড অটো মুছবে।</small></label>';
        echo '<label>"Create order" এর স্ট্যাটাস<select name="converted_status">';
        foreach ($statuses as $k => $v) echo '<option value="' . esc_attr(substr($k, 3)) . '" ' . selected($s['converted_status'], substr($k, 3), false) . '>' . esc_html($v) . '</option>';
        echo '</select><small>লিড থেকে অর্ডার বানালে এই স্ট্যাটাস হবে।</small></label>';
        echo '<label class="rhr-full">WhatsApp recovery message template<textarea name="lead_wa_template" rows="4">' . esc_textarea($s['lead_wa_template']) . '</textarea><small>ব্যবহারযোগ্য: {name} {product} {total} {site} {checkout_url}। লিডের WhatsApp বাটনে চাপলে এই মেসেজ তৈরি হয়ে খুলবে।</small></label>';
        echo '</div>';
        echo '<div class="rhr-info"><strong>Accuracy rules</strong><span>✔ Incomplete এ শুধু তারাই থাকে যারা চেকআউটে ফোন নাম্বার দিয়ে অর্ডার না করে চলে গেছে। ✔ অর্ডার করে ফেললে (যেকোনো চেকআউট/CartFlows/Block checkout) লিড প্লাগইন থেকে সম্পূর্ণ মুছে যায় — অর্ডার শুধু WooCommerce > Orders এ থাকে। ✔ একবার অর্ডার করা কাস্টমার আবার চেকআউটে এলে তাকে লিড হিসেবে রাখা হয় না (সে ব্লক মেসেজ দেখে)। ✔ ফোন নাম্বার যেভাবেই লিখুক (01…, +880…, ৮৮০… বাংলা ডিজিট) একই কাস্টমার হিসেবে মিলানো হয়। ✔ প্রতি ঘণ্টায় ব্যাকগ্রাউন্ডে অর্ডার লিস্টের সাথে মিলিয়ে পুরনো লিড আপডেট হয়। ✔ অর্ডারের পরে দেরিতে আসা ট্র্যাকিং রিকোয়েস্ট নতুন লিড বানাতে পারে না। ✔ পেজ ক্যাশ (LiteSpeed ইত্যাদি) থাকলেও লিড হারায় না।</span></div>';
        echo '<button class="rhr-btn rhr-btn-primary rhr-save">Save Tracker Settings</button></form></section>';
    }
}

<?php
defined('ABSPATH') || exit;

final class RHR_IOT_Contact_Buttons {
    private static $instance;
    private static $rendered = false;
    public static function instance() { if (!self::$instance) self::$instance = new self(); return self::$instance; }
    private function __construct() { add_action('wp_enqueue_scripts', array($this, 'enqueue')); add_action('wp_body_open', array($this, 'render'), 20); add_action('wp_footer', array($this, 'render_fallback'), 999); }
    public function enqueue() {
        $s = RHR_IOT_Security::settings();
        if (empty($s['master_buttons'])) return;
        wp_enqueue_style('rhr-iot-frontend', RHR_IOT_URL . 'assets/css/frontend.css', array(), RHR_IOT_VERSION);
        wp_enqueue_script('rhr-iot-buttons', RHR_IOT_URL . 'assets/js/buttons.js', array(), RHR_IOT_VERSION, true);
    }
    private function phone_svg() { return '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M6.62 10.79a15.46 15.46 0 0 0 6.59 6.59l2.2-2.2a1.02 1.02 0 0 1 1.05-.24c1.12.37 2.33.57 3.54.57a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1C10.61 21 3 13.39 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.22.2 2.43.57 3.54a1 1 0 0 1-.25 1.05l-2.2 2.2z"/></svg>'; }
    private function wa_svg() { return '<svg viewBox="0 0 32 32" aria-hidden="true"><circle cx="16" cy="16" r="12.5" fill="#fff"/><path d="M7.2 24.4L4.1 28l5.1-1.9z" fill="#fff"/><path d="M12.2 10.5C11.4 10.8 10.9 11.6 11.1 12.5c1 4.3 4.1 7.4 8.4 8.4.9.2 1.7-.3 2-1.1l.7-1.9c.2-.6-.1-1.2-.7-1.5l-2.2-1c-.5-.2-1.1 0-1.4.4l-.7.9c-1.3-.7-2.2-1.6-2.9-2.9l.9-.7c.4-.3.6-.9.4-1.4l-1-2.2c-.3-.6-.9-.9-1.5-.7z" fill="#25D366"/></svg>'; }

    public function render() {
        if (self::$rendered) return;
        $s = RHR_IOT_Security::settings();
        if (empty($s['master_buttons'])) return;
        $phone = RHR_IOT_Security::clean_phone($s['phone_number']);
        $wa = RHR_IOT_Security::phone_key($s['whatsapp_number']);
        $phone_color = RHR_IOT_Security::valid_color($s['phone_color'], '#0B1F3A');
        $wa_color = RHR_IOT_Security::valid_color($s['whatsapp_color'], '#25D366');
        $desktop = max(36, min(120, (int)$s['desktop_size']));
        $mobile = max(36, min(90, (int)$s['mobile_size']));
        $icon = max(16, min(60, (int)$s['icon_size']));
        $delay = max(2, min(120, (float)$s['vibration_interval']));
        $phone_left = $s['phone_position'] === 'left';
        $wa_left = $s['whatsapp_position'] === 'left';
        $phone_style = '--rhr-color:' . esc_attr($phone_color) . ';--rhr-size:' . $desktop . 'px;--rhr-mobile:' . $mobile . 'px;--rhr-icon:' . $icon . 'px;--rhr-delay:' . $delay . 's;position:fixed!important;' . ($phone_left ? 'left:18px!important;right:auto!important;' : 'right:18px!important;left:auto!important;') . 'bottom:calc(24px + ' . $desktop . 'px + 14px)!important;';
        $wa_style = '--rhr-color:' . esc_attr($wa_color) . ';--rhr-size:' . $desktop . 'px;--rhr-mobile:' . $mobile . 'px;--rhr-icon:' . $icon . 'px;--rhr-delay:' . $delay . 's;position:fixed!important;' . ($wa_left ? 'left:18px!important;right:auto!important;' : 'right:18px!important;left:auto!important;') . 'bottom:24px!important;';
        $class = !empty($s['vibration_enabled']) ? ' rhr-iot-vibrate' : '';
        if (!empty($s['phone_enabled']) && $phone) {
            echo '<a class="rhr-iot-float rhr-iot-phone' . esc_attr($class) . '" data-rhr-position="' . ($phone_left ? 'left' : 'right') . '" style="' . $phone_style . '" href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '" aria-label="Call">' . $this->phone_svg() . '</a>';
        }
        if (!empty($s['whatsapp_enabled']) && $wa) {
            echo '<a class="rhr-iot-float rhr-iot-whatsapp' . esc_attr($class) . '" data-rhr-position="' . ($wa_left ? 'left' : 'right') . '" style="' . $wa_style . '" target="_blank" rel="noopener nofollow" href="https://wa.me/' . esc_attr($wa) . ( trim((string) $s['whatsapp_message']) !== '' ? '?text=' . rawurlencode((string) $s['whatsapp_message']) : '' ) . '" aria-label="WhatsApp">' . $this->wa_svg() . '</a>';
        }
        self::$rendered = true;
    }
    public function render_fallback() { $this->render(); }
}

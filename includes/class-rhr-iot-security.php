<?php
defined('ABSPATH') || exit;

final class RHR_IOT_Security {
    public static function defaults() {
        return array(
            // Tracker
            'tracker_enabled' => 1,
            'capture_rule' => 'phone',          // phone | phone_name | phone_name_address
            'valid_bd_phone' => 1,              // only save valid Bangladeshi mobile numbers
            'ignore_admins' => 0,               // 1 = admins/shop managers are not tracked or blocked
            'recovery_window' => 30,            // minutes; orders placed inside this window = not abandoned
            'auto_delete_days' => 0,            // 0 = keep forever
            'converted_status' => 'completed', // status for manually converted orders
            'lead_wa_template' => "আসসালামু আলাইকুম {name},\nআপনি আমাদের ওয়েবসাইটে {product} অর্ডার করতে চেয়েছিলেন কিন্তু অর্ডারটি সম্পন্ন হয়নি। অর্ডারটি কনফার্ম করতে চাইলে এই মেসেজের রিপ্লাই দিন।",
            'delete_data_on_uninstall' => 0,

            // Blocker
            'blocker_enabled' => 1,
            'block_mode' => 'device',            // browser | browser_phone | device
            'block_scope' => 'product',          // product | category | all
            'block_same_network' => 0,           // device match also needs the same network (fewer false blocks)
            'block_days' => 0,                   // 0 = block forever
            'contact_number' => '',
            'blocked_title' => 'এই প্রোডাক্টটি আপনি আগেই অর্ডার করেছেন',
            'blocked_message' => 'একই প্রোডাক্ট আবার অর্ডার করতে চাইলে আমাদের সাথে সরাসরি যোগাযোগ করুন: {phone}',
            'call_button_text' => 'কল করুন',
            'whatsapp_button_text' => 'WhatsApp',

            // Floating buttons
            'master_buttons' => 1,
            'phone_enabled' => 1,
            'whatsapp_enabled' => 1,
            'phone_number' => '',
            'whatsapp_number' => '',
            'whatsapp_message' => 'আসসালামু আলাইকুম, আমি একটি প্রোডাক্ট সম্পর্কে জানতে চাই।',
            'phone_position' => 'right',
            'whatsapp_position' => 'right',
            'phone_color' => '#0B1F3A',
            'whatsapp_color' => '#25D366',
            'icon_size' => 25,
            'button_size' => 56,
            'vibration_enabled' => 1,
            'vibration_interval' => 8,
            'mobile_size' => 50,
            'desktop_size' => 56,

            // Courier success-rate check
            'courier_enabled' => 1,
            'courier_auto_order' => 1,
            'courier_cache_hours' => 24,
            'steadfast_email' => '',
            'steadfast_password' => '',
            'pathao_email' => '',
            'pathao_password' => '',
            'redx_phone' => '',
            'redx_password' => '',
            'steadfast_api_key' => '',    // Steadfast official API (portal.packzy.com) fraud_check/score
            'steadfast_secret_key' => '', // encrypted
            'pathao_client_id' => '',     // Pathao merchant API (api-hermes.pathao.com)
            'pathao_client_secret' => '', // encrypted
            'redx_api_token' => '',       // RedX merchant API token (encrypted)
            'courier_auto_list' => 1,     // load missing scores automatically on the Orders list
        );
    }

    public static function settings() {
        $saved = get_option('rhr_iot_settings', array());
        return wp_parse_args(is_array($saved) ? $saved : array(), self::defaults());
    }

    public static function update_settings($settings) {
        update_option('rhr_iot_settings', $settings, false);
    }

    public static function clean_phone($phone) {
        $phone = trim((string) $phone);
        // Convert Bangla digits (০-৯) to English digits.
        $phone = strtr($phone, array('০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9'));
        $phone = preg_replace('/[^0-9+]/', '', $phone);
        if (strpos($phone, '00') === 0) $phone = '+' . substr($phone, 2);
        return substr($phone, 0, 40);
    }

    /** Normalized digits-only key. 01712345678 / +8801712345678 / 8801712345678 => 8801712345678 */
    public static function phone_key($phone) {
        $phone = self::clean_phone($phone);
        if ($phone === '') return '';
        $digits = preg_replace('/\D+/', '', $phone);
        if (strpos($digits, '880') === 0) {
            $digits = '880' . ltrim(substr($digits, 3), '0');
        } elseif (strlen($digits) === 11 && strpos($digits, '0') === 0) {
            $digits = '880' . substr($digits, 1);
        } elseif (strlen($digits) === 10 && strpos($digits, '1') === 0) {
            $digits = '880' . $digits;
        }
        return substr($digits, 0, 20);
    }

    /** Local 11 digit Bangladeshi mobile (01XXXXXXXXX) or '' when not a valid BD mobile. */
    public static function bd_local($phone) {
        $key = self::phone_key($phone);
        if (strpos($key, '880') === 0 && strlen($key) === 13) {
            $local = '0' . substr($key, 3);
            if (preg_match('/^01[3-9]\d{8}$/', $local)) return $local;
        }
        return '';
    }

    /** All common spellings of one phone number, used to match WooCommerce billing_phone. */
    public static function phone_variants($phone) {
        $out = array();
        $clean = self::clean_phone($phone);
        if ($clean !== '') $out[] = $clean;
        $local = self::bd_local($phone);
        if ($local !== '') {
            $out[] = $local;
            $out[] = '+88' . $local;
            $out[] = '88' . $local;
            $out[] = substr($local, 1);
            $out[] = '+880 ' . substr($local, 1);
            $out[] = '+880 ' . substr($local, 1, 4) . '-' . substr($local, 5);
            $out[] = substr($local, 0, 5) . '-' . substr($local, 5);
            $out[] = '+88 ' . $local;
        }
        return array_values(array_unique(array_filter($out)));
    }

    /** Number shown to blocked customers: Blocker contact -> floating phone -> WhatsApp. */
    public static function contact_phone($s = null) {
        $s = $s ?: self::settings();
        foreach (array('contact_number', 'phone_number', 'whatsapp_number') as $k) {
            $v = self::clean_phone($s[$k] ?? '');
            if ($v !== '') return $v;
        }
        return '';
    }

    /** Daily counters for leads that were later purchased (rows themselves are deleted). */
    public static function add_stat($type, $value = 0.0, $ts = null) {
        $stats = get_option('rhr_iot_stats', array());
        if (!is_array($stats)) $stats = array();
        $day = wp_date('Y-m-d', $ts ?: time());
        if (!isset($stats[$day])) $stats[$day] = array('ordered' => 0, 'ordered_value' => 0);
        $stats[$day][$type] = ($stats[$day][$type] ?? 0) + 1;
        $stats[$day][$type . '_value'] = ($stats[$day][$type . '_value'] ?? 0) + (float) $value;
        ksort($stats);
        $stats = array_slice($stats, -120, null, true);
        update_option('rhr_iot_stats', $stats, false);
    }

    public static function hash_value($value) {
        return hash_hmac('sha256', (string) $value, wp_salt('auth'));
    }

    public static function valid_color($value, $fallback) {
        $value = sanitize_hex_color($value);
        return $value ? $value : $fallback;
    }

    public static function admin_can_manage() {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /* ---------- Credential encryption (courier logins) ---------- */

    private static function crypt_key() {
        return hash('sha256', wp_salt('secure_auth') . '|rhr-iot', true);
    }

    public static function encrypt($plain) {
        $plain = (string) $plain;
        if ($plain === '') return '';
        if (!function_exists('openssl_encrypt')) return 'b64:' . base64_encode($plain);
        $iv = function_exists('random_bytes') ? random_bytes(16) : substr(hash('sha256', wp_generate_password(32, true, true), true), 0, 16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', self::crypt_key(), OPENSSL_RAW_DATA, $iv);
        return 'enc:' . base64_encode($iv . $cipher);
    }

    public static function decrypt($stored) {
        $stored = (string) $stored;
        if ($stored === '') return '';
        if (strpos($stored, 'b64:') === 0) return (string) base64_decode(substr($stored, 4));
        if (strpos($stored, 'enc:') !== 0 || !function_exists('openssl_decrypt')) return $stored;
        $raw = base64_decode(substr($stored, 4));
        if (!$raw || strlen($raw) < 17) return '';
        $plain = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', self::crypt_key(), OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return $plain === false ? '' : $plain;
    }

    /* ---------- Visitor context ---------- */

    public static function client_ip() {
        $keys = array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR');
        foreach ($keys as $k) {
            if (empty($_SERVER[$k])) continue;
            $parts = explode(',', sanitize_text_field(wp_unslash($_SERVER[$k])));
            $ip = trim($parts[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        return '';
    }

    public static function device_info($ua = null) {
        if ($ua === null) $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        $ua_l = strtolower($ua);
        $device = 'Desktop';
        if (preg_match('/ipad|tablet|(android(?!.*mobile))/', $ua_l)) $device = 'Tablet';
        elseif (preg_match('/mobile|iphone|ipod|android|blackberry|opera mini|iemobile/', $ua_l)) $device = 'Mobile';

        $browser = 'Other';
        $map = array(
            'FB In-App' => '/fban|fbav|fb_iab|fbios/',
            'Instagram' => '/instagram/',
            'TikTok' => '/tiktok|musical_ly|bytedance/',
            'Messenger' => '/messenger/',
            'Edge' => '/edg\//',
            'Opera' => '/opr\/|opera/',
            'Samsung' => '/samsungbrowser/',
            'UC Browser' => '/ucbrowser/',
            'Chrome' => '/chrome|crios/',
            'Firefox' => '/firefox|fxios/',
            'Safari' => '/safari/',
        );
        foreach ($map as $name => $re) { if (preg_match($re, $ua_l)) { $browser = $name; break; } }
        return array('device' => $device, 'browser' => $browser);
    }

    /** Decide a human friendly traffic source. */
    public static function classify_source($utm_source, $referrer, $click_ids = '') {
        $utm = strtolower(trim((string) $utm_source));
        $ref = strtolower((string) $referrer);
        $ids = strtolower((string) $click_ids);
        $home = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));

        if ($utm !== '') {
            if (preg_match('/fb|facebook|meta|instagram|ig/', $utm)) return 'Facebook';
            if (preg_match('/tiktok|tt/', $utm)) return 'TikTok';
            if (preg_match('/google|adwords|gads/', $utm)) return 'Google';
            if (preg_match('/youtube|yt/', $utm)) return 'YouTube';
            if (preg_match('/snap/', $utm)) return 'Snapchat';
            return ucfirst(substr(sanitize_text_field($utm_source), 0, 40));
        }
        if (strpos($ids, 'fbclid') !== false || preg_match('/facebook\.com|fb\.com|fb\.me|instagram\.com|messenger\.com|l\.facebook/', $ref)) return 'Facebook';
        if (strpos($ids, 'ttclid') !== false || strpos($ref, 'tiktok') !== false) return 'TikTok';
        if (strpos($ids, 'gclid') !== false || strpos($ids, 'gbraid') !== false || strpos($ids, 'wbraid') !== false || preg_match('/google\./', $ref)) return 'Google';
        if (strpos($ref, 'youtube') !== false) return 'YouTube';
        if (preg_match('/bing\.|yahoo\.|duckduckgo/', $ref)) return 'Search';
        if ($ref !== '') {
            $host = strtolower((string) wp_parse_url($ref, PHP_URL_HOST));
            if ($host && $host !== $home) return substr(preg_replace('/^www\./', '', $host), 0, 40);
        }
        return 'Direct';
    }

    /** Simple per-IP rate limit for public AJAX endpoints. */
    public static function rate_limited($bucket, $limit = 90, $window = 600) {
        $ip = self::client_ip();
        if ($ip === '') return false;
        $key = 'rhr_iot_rl_' . $bucket . '_' . md5($ip);
        $count = (int) get_transient($key);
        if ($count >= $limit) return true;
        set_transient($key, $count + 1, $window);
        return false;
    }

    /**
     * Public AJAX request check that survives full-page caching.
     * A valid nonce passes. When a cached page serves an expired nonce we accept
     * same-origin requests instead of silently losing the checkout lead.
     */
    public static function public_request_ok($action = 'rhr_iot_capture') {
        if (check_ajax_referer($action, 'nonce', false)) return true;
        $home = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $h) {
            if (empty($_SERVER[$h])) continue;
            $host = strtolower((string) wp_parse_url(esc_url_raw(wp_unslash($_SERVER[$h])), PHP_URL_HOST));
            if ($host !== '' && ($host === $home || preg_replace('/^www\./', '', $host) === preg_replace('/^www\./', '', $home))) return true;
        }
        return false;
    }
}

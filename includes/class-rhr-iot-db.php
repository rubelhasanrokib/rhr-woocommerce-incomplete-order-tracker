<?php
defined('ABSPATH') || exit;

final class RHR_IOT_DB {
    const SCHEMA_VERSION = '3.1.0';

    public static function incomplete_table() {
        global $wpdb;
        return $wpdb->prefix . 'rhr_iot_incomplete';
    }

    public static function blocks_table() {
        global $wpdb;
        return $wpdb->prefix . 'rhr_iot_blocks';
    }

    public static function courier_table() {
        global $wpdb;
        return $wpdb->prefix . 'rhr_iot_courier';
    }

    public static function activate() {
        self::create_tables();
        self::migrate_settings();
        self::backfill();
        update_option('rhr_iot_db_version', self::SCHEMA_VERSION, false);
        if (false === get_option('rhr_iot_settings')) {
            add_option('rhr_iot_settings', RHR_IOT_Security::defaults(), '', false);
        }
        if (!wp_next_scheduled('rhr_iot_hourly')) {
            wp_schedule_event(time() + 300, 'hourly', 'rhr_iot_hourly');
        }
    }

    /** One-time settings changes for existing installs. */
    private static function migrate_settings() {
        if (get_option('rhr_iot_settings_rev') === '3.1.0') return;
        $s = get_option('rhr_iot_settings', array());
        if (is_array($s)) {
            $s['ignore_admins'] = 0;          // admins can test checkout + blocker
            $s['block_mode'] = 'device';      // fingerprint + browser + phone
            $s['block_scope'] = 'product';    // same product only
            update_option('rhr_iot_settings', $s, false);
        }
        update_option('rhr_iot_settings_rev', '3.1.0', false);
    }

    /** v3.3: nicer default block texts (only replaces untouched old defaults). */
    private static function migrate_texts() {
        if (get_option('rhr_iot_settings_rev2') === '3.3.2') return;
        $s = get_option('rhr_iot_settings', array());
        if (is_array($s)) {
            $old = isset($s['blocked_message']) ? preg_replace('/\s+/u', ' ', trim((string) $s['blocked_message'])) : '';
            // Old default (any whitespace / punctuation variant) -> new default.
            if ($old === '' || (mb_strlen($old) < 160 && strpos($old, 'আমাদের সাথে যোগাযোগ করুন') !== false && strpos($old, 'একবার অর্ডার করেছেন') !== false)) {
                $s['blocked_message'] = 'একই প্রোডাক্ট আবার অর্ডার করতে চাইলে আমাদের সাথে সরাসরি যোগাযোগ করুন: {phone}';
            }
            if (!isset($s['call_button_text']) || $s['call_button_text'] === 'Call') $s['call_button_text'] = 'কল করুন';
            update_option('rhr_iot_settings', $s, false);
        }
        update_option('rhr_iot_settings_rev2', '3.3.2', false);
    }

    /** 3.3.1: orders created from a called-and-confirmed lead go to WooCommerce as Completed. */
    private static function migrate_converted_status() {
        if (get_option('rhr_iot_settings_rev3') === '3.3.1') return;
        $s = get_option('rhr_iot_settings', array());
        if (is_array($s) && (!isset($s['converted_status']) || $s['converted_status'] === 'processing')) {
            $s['converted_status'] = 'completed';
            update_option('rhr_iot_settings', $s, false);
        }
        update_option('rhr_iot_settings_rev3', '3.3.1', false);
    }

    public static function maybe_upgrade() {
        self::migrate_settings();
        self::migrate_texts();
        self::migrate_converted_status();
        if (get_option('rhr_iot_db_version') !== self::SCHEMA_VERSION) {
            self::create_tables();
            self::backfill();
            update_option('rhr_iot_db_version', self::SCHEMA_VERSION, false);
        }
        if (!wp_next_scheduled('rhr_iot_hourly')) {
            wp_schedule_event(time() + 300, 'hourly', 'rhr_iot_hourly');
        }
    }

    private static function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $incomplete = self::incomplete_table();
        $blocks = self::blocks_table();
        $courier = self::courier_table();

        $sql1 = "CREATE TABLE {$incomplete} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_token varchar(128) NOT NULL DEFAULT '',
            visitor_token_hash char(64) NOT NULL DEFAULT '',
            visitor_token varchar(128) NOT NULL DEFAULT '',
            name varchar(190) NOT NULL DEFAULT '',
            phone varchar(80) NOT NULL DEFAULT '',
            phone_key varchar(20) NOT NULL DEFAULT '',
            email varchar(190) NOT NULL DEFAULT '',
            billing_address longtext NULL,
            shipping_address longtext NULL,
            cart_data longtext NULL,
            total decimal(28,8) NOT NULL DEFAULT 0,
            currency varchar(10) NOT NULL DEFAULT '',
            checkout_url text NULL,
            source varchar(60) NOT NULL DEFAULT '',
            utm_medium varchar(100) NOT NULL DEFAULT '',
            utm_campaign varchar(190) NOT NULL DEFAULT '',
            referrer text NULL,
            landing_url text NULL,
            device varchar(20) NOT NULL DEFAULT '',
            browser varchar(40) NOT NULL DEFAULT '',
            ip_address varchar(45) NOT NULL DEFAULT '',
            capture_count int(10) unsigned NOT NULL DEFAULT 1,
            prev_orders int(10) unsigned NOT NULL DEFAULT 0,
            follow_status varchar(20) NOT NULL DEFAULT 'new',
            note text NULL,
            status varchar(20) NOT NULL DEFAULT 'incomplete',
            converted_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            last_activity datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY session_token (session_token),
            KEY visitor_token_hash (visitor_token_hash),
            KEY phone (phone(32)),
            KEY phone_key (phone_key),
            KEY email (email(100)),
            KEY status (status),
            KEY follow_status (follow_status),
            KEY created_at (created_at),
            KEY updated_at (updated_at)
        ) {$charset};";

        // v3.1: one block row per order (who + which products). Drop the old
        // one-row-per-person unique key so a customer can hold several orders.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $blocks)) === $blocks) {
            $idx = $wpdb->get_var("SHOW INDEX FROM {$blocks} WHERE Key_name = 'phone_device'");
            if ($idx) $wpdb->query("ALTER TABLE {$blocks} DROP INDEX phone_device");
        }
        $sql2 = "CREATE TABLE {$blocks} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            phone_hash char(64) NOT NULL DEFAULT '',
            device_hash char(64) NOT NULL DEFAULT '',
            visitor_hash char(64) NOT NULL DEFAULT '',
            ip_net varchar(64) NOT NULL DEFAULT '',
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            products text NULL,
            categories text NULL,
            product_names varchar(255) NOT NULL DEFAULT '',
            display_phone varchar(80) NOT NULL DEFAULT '',
            customer_name varchar(190) NOT NULL DEFAULT '',
            attempts bigint(20) unsigned NOT NULL DEFAULT 0,
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY phone_hash (phone_hash),
            KEY device_hash (device_hash),
            KEY visitor_hash (visitor_hash),
            KEY order_id (order_id),
            KEY active (active),
            KEY updated_at (updated_at)
        ) {$charset};";

        $sql3 = "CREATE TABLE {$courier} (
            phone_key varchar(20) NOT NULL,
            success int(10) unsigned NOT NULL DEFAULT 0,
            cancel int(10) unsigned NOT NULL DEFAULT 0,
            total int(10) unsigned NOT NULL DEFAULT 0,
            ratio decimal(5,2) NOT NULL DEFAULT 0,
            data longtext NULL,
            checked_at datetime NOT NULL,
            PRIMARY KEY  (phone_key),
            KEY checked_at (checked_at)
        ) {$charset};";

        dbDelta($sql1);
        dbDelta($sql2);
        dbDelta($sql3);
    }

    /** Fill phone_key for rows saved by older versions so purchase matching works. */
    private static function backfill() {
        global $wpdb;
        $t = self::incomplete_table();
        // Purchased customers never stay in the tracker (v3.0.0 kept them as "ordered").
        $wpdb->query("DELETE FROM {$t} WHERE status = 'ordered'");
        // After an upgrade, check every active lead against real orders once.
        if (!wp_next_scheduled('rhr_iot_full_sync')) wp_schedule_single_event(time() + 30, 'rhr_iot_full_sync');
        $rows = $wpdb->get_results("SELECT id, phone FROM {$t} WHERE phone_key = '' AND phone <> '' LIMIT 5000", ARRAY_A);
        if (!$rows) return;
        foreach ($rows as $r) {
            $key = RHR_IOT_Security::phone_key($r['phone']);
            if ($key !== '') $wpdb->update($t, array('phone_key' => $key), array('id' => (int) $r['id']), array('%s'), array('%d'));
        }
    }

    public static function delete_all_on_uninstall() {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS ' . self::incomplete_table());
        $wpdb->query('DROP TABLE IF EXISTS ' . self::blocks_table());
        $wpdb->query('DROP TABLE IF EXISTS ' . self::courier_table());
        delete_option('rhr_iot_settings');
        delete_option('rhr_iot_db_version');
        delete_transient('rhr_iot_pathao_token');
        delete_transient('rhr_iot_redx_token');
        delete_transient('rhr_iot_steadfast_cookies');
    }
}

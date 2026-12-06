<?php
/**
 * Plugin Name: RHR WooCommerce Incomplete Order Tracker
 * Description: Accurate incomplete checkout tracking, recovery dashboard, Steadfast / Pathao / RedX courier success-rate check, floating contact buttons and one-order-per-device protection for WooCommerce.
 * Version: 3.3.2
 * Plugin URI: https://rubelhasanrokib.com/rhr-incomplete-order-tracker/
 * Author URI: https://rubelhasanrokib.com/
 * Author: Rubel Hasan Rokib
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Text Domain: rhr-incomplete-order-tracker
 * WC requires at least: 7.0
 * WC tested up to: 10.1
 *
 * Version 3.3.2 | By Rubel Hasan Rokib
 */

defined('ABSPATH') || exit;

/**
 * Send this plugin's Plugins screen "View details" link to the official
 * product page instead of WordPress.org's plugin-information modal.
 * WordPress adds the default details link through plugin_row_meta when a slug
 * is available, so we replace only our own generated details link here.
 */
add_filter('plugin_row_meta', function ($plugin_meta, $plugin_file, $plugin_data, $status) {
    if (plugin_basename(__FILE__) !== $plugin_file) {
        return $plugin_meta;
    }

    $filtered = array();
    foreach ($plugin_meta as $meta) {
        if (is_string($meta) && false !== strpos($meta, 'open-plugin-details-modal')) {
            continue;
        }
        $filtered[] = $meta;
    }

    $filtered[] = '<a href="' . esc_url('https://rubelhasanrokib.com/rhr-incomplete-order-tracker/') . '">' . esc_html__('View details', 'rhr-incomplete-order-tracker') . '</a>';

    return $filtered;
}, 99, 4);

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=rhr-iot')) . '">Dashboard</a>');
    return $links;
});

/**
 * Declare compatibility with WooCommerce features before WooCommerce initializes.
 * This plugin uses WooCommerce CRUD APIs for orders and supports Checkout Blocks
 * validation, so it does not rely on the legacy posts/meta order datastore.
 */
add_action('before_woocommerce_init', function () {
    if (!class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        return;
    }

    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
        'custom_order_tables',
        __FILE__,
        true
    );

    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
        'cart_checkout_blocks',
        __FILE__,
        true
    );
}, 10);

define('RHR_IOT_VERSION', '3.3.2');
define('RHR_IOT_FILE', __FILE__);
define('RHR_IOT_DIR', plugin_dir_path(__FILE__));
define('RHR_IOT_URL', plugin_dir_url(__FILE__));

require_once RHR_IOT_DIR . 'includes/class-rhr-iot-db.php';
require_once RHR_IOT_DIR . 'includes/class-rhr-iot-security.php';
require_once RHR_IOT_DIR . 'includes/class-rhr-iot-blocker.php';
require_once RHR_IOT_DIR . 'includes/class-rhr-iot-tracker.php';
require_once RHR_IOT_DIR . 'includes/class-rhr-iot-contact-buttons.php';
require_once RHR_IOT_DIR . 'includes/class-rhr-iot-courier.php';
require_once RHR_IOT_DIR . 'includes/class-rhr-iot-sync.php';
require_once RHR_IOT_DIR . 'admin/class-rhr-iot-admin.php';

final class RHR_Incomplete_Order_Tracker {
    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        register_activation_hook(RHR_IOT_FILE, array('RHR_IOT_DB', 'activate'));
        register_deactivation_hook(RHR_IOT_FILE, array(__CLASS__, 'deactivate'));
        add_action('plugins_loaded', array($this, 'boot'), 20);
    }

    public function boot() {
        load_plugin_textdomain('rhr-incomplete-order-tracker', false, dirname(plugin_basename(RHR_IOT_FILE)) . '/languages');
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', array($this, 'woocommerce_notice'));
            return;
        }

        RHR_IOT_DB::maybe_upgrade();
        RHR_IOT_Tracker::instance();
        RHR_IOT_Blocker::instance();
        RHR_IOT_Contact_Buttons::instance();
        RHR_IOT_Courier::instance();
        RHR_IOT_Sync::instance();
        if (is_admin()) {
            RHR_IOT_Admin::instance();
        }
    }

    public function woocommerce_notice() {
        if (!current_user_can('activate_plugins')) return;
        echo '<div class="notice notice-warning"><p><strong>RHR WooCommerce Incomplete Order Tracker</strong> requires WooCommerce to be active. The plugin is safely disabled until WooCommerce is available.</p></div>';
    }

    public static function deactivate() {
        // Data is intentionally preserved on deactivation.
        wp_clear_scheduled_hook('rhr_iot_hourly');
    }
}

RHR_Incomplete_Order_Tracker::instance();

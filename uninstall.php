<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

wp_clear_scheduled_hook('rhr_iot_hourly');

// Data is kept by default so leads, block records and courier history survive
// a plugin re-install / update. Enable "Delete all data on uninstall" in
// Tracker Settings to remove everything.
$rhr_iot_settings = get_option('rhr_iot_settings', array());
if (is_array($rhr_iot_settings) && !empty($rhr_iot_settings['delete_data_on_uninstall'])) {
    require_once __DIR__ . '/includes/class-rhr-iot-security.php';
    require_once __DIR__ . '/includes/class-rhr-iot-db.php';
    RHR_IOT_DB::delete_all_on_uninstall();
}

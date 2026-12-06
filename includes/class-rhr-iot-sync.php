<?php
defined('ABSPATH') || exit;

/**
 * Background accuracy jobs:
 *  - finds incomplete leads whose customer placed an order later (by phone, any
 *    spelling) and moves them out of the Incomplete list;
 *  - purges old data according to the settings.
 */
final class RHR_IOT_Sync {
    private static $instance;

    public static function instance() {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('rhr_iot_hourly', array($this, 'run'));
        add_action('rhr_iot_full_sync', array($this, 'full_sync'));
    }

    public function full_sync() {
        $this->sync_orders(2000, 90);
    }

    public function run() {
        $this->sync_orders(150);
        $this->cleanup();
    }

    /** Light version run when the dashboard opens (throttled). */
    public function maybe_quick_sync() {
        if (get_transient('rhr_iot_quick_sync')) return;
        set_transient('rhr_iot_quick_sync', 1, 5 * MINUTE_IN_SECONDS);
        $this->sync_orders(40);
    }

    /**
     * Match incomplete leads against real orders by NORMALIZED phone, so any
     * spelling (01…, +880…, "+880 1711-22…", Bangla digits) is recognised.
     */
    public function sync_orders($limit = 100, $days = 30) {
        if (!function_exists('wc_get_orders')) return 0;
        global $wpdb;
        $table = RHR_IOT_DB::incomplete_table();
        $since = gmdate('Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS);
        $leads = $wpdb->get_results($wpdb->prepare(
            "SELECT id, phone, phone_key, created_at, total FROM {$table} WHERE status = 'incomplete' AND phone_key <> '' AND created_at >= %s ORDER BY updated_at DESC LIMIT %d",
            $since, (int) $limit
        ), ARRAY_A);
        if (!$leads) return 0;

        $earliest = time();
        foreach ($leads as $l) $earliest = min($earliest, strtotime($l['created_at'] . ' UTC'));
        $tracker = RHR_IOT_Tracker::instance();

        // phone_key => list of [order_id, created_ts]
        $map = array();
        $page = 1;
        do {
            try {
                $orders = wc_get_orders(array(
                    'limit' => 200, 'paged' => $page, 'orderby' => 'date', 'order' => 'ASC',
                    'status' => $tracker->real_statuses(),
                    'date_created' => '>=' . ($earliest - 10 * MINUTE_IN_SECONDS),
                ));
            } catch (Throwable $e) {
                break;
            }
            foreach ((array) $orders as $o) {
                if (!$o instanceof WC_Order || $o->get_meta('_rhr_iot_manual_conversion', true) === '1') continue;
                $key = RHR_IOT_Security::phone_key($o->get_billing_phone());
                if ($key === '') continue;
                $created = $o->get_date_created();
                $map[$key][] = array((int) $o->get_id(), $created ? $created->getTimestamp() : time());
            }
            $page++;
        } while (!empty($orders) && count($orders) === 200 && $page <= 50);

        $resolved = 0;
        foreach ($leads as $lead) {
            if (empty($map[$lead['phone_key']])) continue;
            $after = strtotime($lead['created_at'] . ' UTC') - 10 * MINUTE_IN_SECONDS;
            foreach ($map[$lead['phone_key']] as $hit) {
                if ($hit[1] < $after) continue;
                $tracker->resolve_leads(array($lead), $hit[0], $hit[1]);
                $resolved++;
                break;
            }
        }
        return $resolved;
    }

    public function cleanup() {
        global $wpdb;
        $table = RHR_IOT_DB::incomplete_table();
        $days = (int) RHR_IOT_Security::settings()['auto_delete_days'];
        if ($days > 0) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table} WHERE status IN ('incomplete','cancelled') AND updated_at < %s",
                gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
            ));
        }
        // Courier cache older than 90 days is useless.
        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . RHR_IOT_DB::courier_table() . ' WHERE checked_at < %s',
            gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS)
        ));
    }
}

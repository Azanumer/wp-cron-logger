<?php
/**
 * Uninstall WP Cron Logger — drop the runs table, remove settings,
 * and clear the daily cleanup cron.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'wcl_runs' );
delete_option( 'wcl_settings' );
wp_clear_scheduled_hook( 'wcl_daily_cleanup' );

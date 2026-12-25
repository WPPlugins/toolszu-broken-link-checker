<?php
// Runs only when the plugin is deleted from the Plugins screen.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

global $wpdb;

foreach ( array( 'tzbl_settings', 'tzbl_db_version', 'tzbl_scan', 'tzbl_redirect_map', 'tzbl_last_run', 'tzbl_report_sent' ) as $tzbl_option ) {
    delete_option( $tzbl_option );
}
foreach ( array( 'tzbl_counts', 'tzbl_broken_urls', 'tzbl_404_counts', 'tzbl_lock' ) as $tzbl_transient ) {
    delete_transient( $tzbl_transient );
}

wp_clear_scheduled_hook( 'tzbl_run' );
wp_clear_scheduled_hook( 'tzbl_daily' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own tables
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i, %i, %i', $wpdb->prefix . 'tzbl_links', $wpdb->prefix . 'tzbl_instances', $wpdb->prefix . 'tzbl_404', $wpdb->prefix . 'tzbl_redirects' ) );

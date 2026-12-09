<?php
/**
 * Optional full data cleanup on plugin uninstall.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$settings = get_option( 'kmbk_event_engine_settings', array() );
if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

// Drop indexed occurrences table.
$table = $wpdb->prefix . 'kmbkee_occurrences';
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

// Delete plugin options.
delete_option( 'kmbk_event_engine_settings' );
delete_option( 'kmbk_event_engine_version' );
delete_option( 'kmbk_event_engine_db_version' );

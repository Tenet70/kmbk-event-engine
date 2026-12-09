<?php
/**
 * Database schema for fast indexed event occurrence queries.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {

	public static function occurrences_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkee_occurrences';
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::occurrences_table();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			start_utc datetime NOT NULL,
			end_utc datetime NOT NULL,
			start_local datetime NOT NULL,
			end_local datetime NOT NULL,
			all_day tinyint(1) NOT NULL DEFAULT 0,
			timezone varchar(64) NOT NULL DEFAULT 'UTC',
			is_recurring tinyint(1) NOT NULL DEFAULT 0,
			occurrence_index int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY idx_event_id (event_id),
			KEY idx_range (start_utc, end_utc),
			KEY idx_end_start (end_utc, start_utc)
		) {$charset};";

		dbDelta( $sql );
		update_option( 'kmbk_event_engine_db_version', KMBK_EVENT_ENGINE_DB_VERSION );
	}

	public static function drop_tables(): void {
		global $wpdb;
		$table = self::occurrences_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}

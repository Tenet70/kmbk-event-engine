<?php
/**
 * Activation and deactivation lifecycle hooks.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine;

use KMBKEventEngine\Database\Schema;
use KMBKEventEngine\PostTypes\EventPostType;
use KMBKEventEngine\Sync\IcalExporter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {

	public static function activate(): void {
		Schema::create_tables();

		$existing = get_option( 'kmbk_event_engine_settings' );
		if ( ! is_array( $existing ) || empty( $existing ) ) {
			update_option( 'kmbk_event_engine_settings', Plugin::default_settings() );
		}
		update_option( 'kmbk_event_engine_version', KMBK_EVENT_ENGINE_VERSION );

		EventPostType::register_post_type_and_taxonomy();
		IcalExporter::register_rewrite_rules();

		if ( ! wp_next_scheduled( 'kmbk_event_engine_daily_horizon_refresh' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'kmbk_event_engine_daily_horizon_refresh' );
		}

		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'kmbk_event_engine_daily_horizon_refresh' );
		flush_rewrite_rules();
	}
}

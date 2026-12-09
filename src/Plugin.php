<?php
/**
 * Singleton plugin orchestrator for KMBK Event Engine.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine;

use KMBKEventEngine\Admin\SettingsPage;
use KMBKEventEngine\Api\EventsRestController;
use KMBKEventEngine\Blocks\BlocksRegistrar;
use KMBKEventEngine\Database\OccurrenceRepository;
use KMBKEventEngine\Database\Schema;
use KMBKEventEngine\Frontend\SingleEventRenderer;
use KMBKEventEngine\PostTypes\EventPostType;
use KMBKEventEngine\Sync\IcalExporter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	private static ?Plugin $instance = null;

	public OccurrenceRepository $occurrences;
	public EventPostType $post_type;
	public EventsRestController $rest;
	public BlocksRegistrar $blocks;
	public SingleEventRenderer $single;
	public IcalExporter $ical;
	public SettingsPage $settings_page;

	private bool $booted = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		$site_tz = wp_timezone_string();
		if ( '' === $site_tz || preg_match( '/^[+-]\d/', $site_tz ) ) {
			$site_tz = 'UTC';
		}

		return array(
			'default_timezone'          => $site_tz,
			'default_view'              => 'month',
			'week_start'                => (int) get_option( 'start_of_week', 0 ),
			'time_format'               => '12h',
			'auto_local_timezone'       => 1,
			'accent_color'              => '#2563eb',
			'recurrence_horizon_months' => 24,
			'archive_slug'              => 'events',
			'delete_data_on_uninstall'  => 0,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( 'kmbk_event_engine_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::default_settings(), $saved );
	}

	/**
	 * @param array<string, mixed> $settings Settings array.
	 */
	public function update_settings( array $settings ): void {
		update_option( 'kmbk_event_engine_settings', array_merge( self::default_settings(), $settings ) );
	}

	public function is_pro_active(): bool {
		return (bool) apply_filters( 'kmbk_event_engine_is_pro_active', false );
	}

	public function has_feature( string $feature ): bool {
		return (bool) apply_filters( 'kmbk_event_engine_has_feature', false, sanitize_key( $feature ) );
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		if ( get_option( 'kmbk_event_engine_db_version' ) !== KMBK_EVENT_ENGINE_DB_VERSION ) {
			Schema::create_tables();
		}

		$this->occurrences   = new OccurrenceRepository();
		$this->post_type     = new EventPostType( $this->occurrences );
		$this->rest          = new EventsRestController( $this->occurrences );
		$this->blocks        = new BlocksRegistrar( $this->occurrences );
		$this->single        = new SingleEventRenderer( $this->blocks );
		$this->ical          = new IcalExporter();
		$this->settings_page = new SettingsPage();

		$this->post_type->register_hooks();
		$this->rest->register_hooks();
		$this->blocks->register_hooks();
		$this->single->register_hooks();
		$this->ical->register_hooks();

		if ( is_admin() ) {
			$this->settings_page->register_hooks();
		}

		add_action( 'kmbk_event_engine_daily_horizon_refresh', array( $this->occurrences, 'refresh_recurring_horizons' ) );

		do_action( 'kmbk_event_engine_loaded', $this );
	}
}

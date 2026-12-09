<?php
/**
 * Event Custom Post Type, Category Taxonomy, Schedule/Recurrence Meta Box & Admin Columns.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\PostTypes;

use KMBKEventEngine\Calendar\RecurrenceEngine;
use KMBKEventEngine\Database\OccurrenceRepository;
use KMBKEventEngine\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EventPostType {

	public const POST_TYPE = 'kmbk_event';
	public const TAXONOMY  = 'kmbk_event_category';

	public const META_START_LOCAL = '_kmbkee_start_local';
	public const META_END_LOCAL   = '_kmbkee_end_local';
	public const META_START_UTC   = '_kmbkee_start_utc';
	public const META_END_UTC     = '_kmbkee_end_utc';
	public const META_ALL_DAY     = '_kmbkee_all_day';
	public const META_TIMEZONE    = '_kmbkee_timezone';
	public const META_LOCATION    = '_kmbkee_location';
	public const META_URL         = '_kmbkee_url';
	public const META_RECURRENCE  = '_kmbkee_recurrence';

	private OccurrenceRepository $occurrences;

	public function __construct( OccurrenceRepository $occurrences ) {
		$this->occurrences = $occurrences;
	}

	public function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_post_type_and_taxonomy' ) );
		add_action( 'init', array( $this, 'register_post_meta' ) );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( $this, 'register_meta_boxes' ) );
			add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save_meta_box' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

			// Category color field.
			add_action( self::TAXONOMY . '_add_form_fields', array( $this, 'render_cat_color_add' ) );
			add_action( self::TAXONOMY . '_edit_form_fields', array( $this, 'render_cat_color_edit' ) );
			add_action( 'created_' . self::TAXONOMY, array( $this, 'save_cat_color' ) );
			add_action( 'edited_' . self::TAXONOMY, array( $this, 'save_cat_color' ) );

			// Admin list columns.
			add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'add_list_columns' ) );
			add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'render_list_column' ), 10, 2 );
		}

		// Keep occurrence table synchronized on trash, restore, delete, and REST updates.
		add_action( 'trashed_post', array( $this, 'on_trashed_or_deleted' ) );
		add_action( 'before_delete_post', array( $this, 'on_trashed_or_deleted' ) );
		add_action( 'untrashed_post', array( $this, 'on_untrashed' ) );
		add_action( 'rest_after_insert_' . self::POST_TYPE, array( $this, 'on_rest_insert' ), 10, 1 );
	}

	public static function register_post_type_and_taxonomy(): void {
		$settings = get_option( 'kmbk_event_engine_settings', array() );
		$slug     = is_array( $settings ) && ! empty( $settings['archive_slug'] )
			? sanitize_title( (string) $settings['archive_slug'] )
			: 'events';

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'             => array(
					'name'               => __( 'Events', 'kmbk-event-engine' ),
					'singular_name'      => __( 'Event', 'kmbk-event-engine' ),
					'add_new'            => __( 'Add Event', 'kmbk-event-engine' ),
					'add_new_item'       => __( 'Add New Event', 'kmbk-event-engine' ),
					'edit_item'          => __( 'Edit Event', 'kmbk-event-engine' ),
					'new_item'           => __( 'New Event', 'kmbk-event-engine' ),
					'view_item'          => __( 'View Event', 'kmbk-event-engine' ),
					'search_items'       => __( 'Search Events', 'kmbk-event-engine' ),
					'not_found'          => __( 'No events found.', 'kmbk-event-engine' ),
					'not_found_in_trash' => __( 'No events found in Trash.', 'kmbk-event-engine' ),
					'menu_name'          => __( 'Events', 'kmbk-event-engine' ),
				),
				'public'             => true,
				'has_archive'        => $slug,
				'rewrite'            => array(
					'slug'       => $slug,
					'with_front' => false,
				),
				'show_in_rest'       => true,
				'menu_icon'          => 'dashicons-calendar-alt',
				'menu_position'      => 26,
				'supports'           => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'custom-fields' ),
				'taxonomies'         => array( self::TAXONOMY ),
			)
		);

		register_taxonomy(
			self::TAXONOMY,
			array( self::POST_TYPE ),
			array(
				'labels'            => array(
					'name'          => __( 'Event Categories', 'kmbk-event-engine' ),
					'singular_name' => __( 'Event Category', 'kmbk-event-engine' ),
					'add_new_item'  => __( 'Add New Event Category', 'kmbk-event-engine' ),
					'edit_item'     => __( 'Edit Event Category', 'kmbk-event-engine' ),
				),
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => array( 'slug' => $slug . '-category' ),
			)
		);
	}

	public function register_post_meta(): void {
		$auth_cb = static fn(): bool => current_user_can( 'edit_posts' );
		$strings = array(
			self::META_START_LOCAL,
			self::META_END_LOCAL,
			self::META_START_UTC,
			self::META_END_UTC,
			self::META_TIMEZONE,
			self::META_LOCATION,
			self::META_URL,
			self::META_RECURRENCE,
		);

		foreach ( $strings as $key ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => $auth_cb,
				)
			);
		}

		register_post_meta(
			self::POST_TYPE,
			self::META_ALL_DAY,
			array(
				'type'          => 'boolean',
				'single'        => true,
				'default'       => false,
				'show_in_rest'  => true,
				'auth_callback' => $auth_cb,
			)
		);
	}

	public function enqueue_admin_assets( string $hook ): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		if ( self::POST_TYPE === $screen->post_type || false !== strpos( $hook, 'kmbk-event-engine' ) ) {
			wp_enqueue_style(
				'kmbk-event-engine-admin',
				KMBK_EVENT_ENGINE_URL . 'assets/css/admin.css',
				array(),
				KMBK_EVENT_ENGINE_VERSION
			);
		}
	}

	public function register_meta_boxes(): void {
		add_meta_box(
			'kmbkee_schedule_box',
			__( 'Event Date, Time Zone & Recurrence', 'kmbk-event-engine' ),
			array( $this, 'render_meta_box' ),
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'kmbkee_save_event', 'kmbkee_event_nonce' );

		$settings   = Plugin::instance()->get_settings();
		$default_tz = (string) ( $settings['default_timezone'] ?? wp_timezone_string() );
		if ( '' === $default_tz ) {
			$default_tz = 'UTC';
		}

		$start_local = (string) get_post_meta( $post->ID, self::META_START_LOCAL, true );
		$end_local   = (string) get_post_meta( $post->ID, self::META_END_LOCAL, true );
		$all_day     = ! empty( get_post_meta( $post->ID, self::META_ALL_DAY, true ) );
		$tz_str      = (string) get_post_meta( $post->ID, self::META_TIMEZONE, true );
		$location    = (string) get_post_meta( $post->ID, self::META_LOCATION, true );
		$event_url   = (string) get_post_meta( $post->ID, self::META_URL, true );
		$rec_raw     = get_post_meta( $post->ID, self::META_RECURRENCE, true );
		$rule        = RecurrenceEngine::normalize_rule(
			is_array( $rec_raw ) ? $rec_raw : ( is_string( $rec_raw ) && '' !== $rec_raw ? ( json_decode( $rec_raw, true ) ?: array() ) : array() )
		);

		if ( '' === $tz_str ) {
			$tz_str = $default_tz;
		}
		if ( '' === $start_local ) {
			$now         = new \DateTimeImmutable( 'tomorrow 09:00:00', RecurrenceEngine::resolve_timezone( $tz_str ) );
			$start_local = $now->format( 'Y-m-d H:i:s' );
			$end_local   = $now->modify( '+1 hour' )->format( 'Y-m-d H:i:s' );
		}

		$start_date = substr( $start_local, 0, 10 );
		$start_time = substr( $start_local, 11, 5 );
		$end_date   = '' !== $end_local ? substr( $end_local, 0, 10 ) : $start_date;
		$end_time   = '' !== $end_local ? substr( $end_local, 11, 5 ) : '10:00';
		$tz_list    = \DateTimeZone::listIdentifiers();
		$days_map   = array(
			'MO' => 'Mon',
			'TU' => 'Tue',
			'WE' => 'Wed',
			'TH' => 'Thu',
			'FR' => 'Fri',
			'SA' => 'Sat',
			'SU' => 'Sun',
		);
		?>
		<div class="kmbkee-metabox">
			<div class="kmbkee-row kmbkee-row--3">
				<div>
					<label for="kmbkee_start_date"><strong><?php esc_html_e( 'Start Date', 'kmbk-event-engine' ); ?></strong></label>
					<input type="date" id="kmbkee_start_date" name="kmbkee_start_date" value="<?php echo esc_attr( $start_date ); ?>" required />
				</div>
				<div class="kmbkee-time-field">
					<label for="kmbkee_start_time"><strong><?php esc_html_e( 'Start Time', 'kmbk-event-engine' ); ?></strong></label>
					<input type="time" id="kmbkee_start_time" name="kmbkee_start_time" value="<?php echo esc_attr( $start_time ); ?>" />
				</div>
				<div>
					<label for="kmbkee_timezone"><strong><?php esc_html_e( 'Time Zone (IANA)', 'kmbk-event-engine' ); ?></strong></label>
					<select id="kmbkee_timezone" name="kmbkee_timezone">
						<?php foreach ( $tz_list as $ident ) : ?>
							<option value="<?php echo esc_attr( $ident ); ?>" <?php selected( $tz_str, $ident ); ?>><?php echo esc_html( $ident ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>

			<div class="kmbkee-row kmbkee-row--3">
				<div>
					<label for="kmbkee_end_date"><strong><?php esc_html_e( 'End Date', 'kmbk-event-engine' ); ?></strong></label>
					<input type="date" id="kmbkee_end_date" name="kmbkee_end_date" value="<?php echo esc_attr( $end_date ); ?>" required />
				</div>
				<div class="kmbkee-time-field">
					<label for="kmbkee_end_time"><strong><?php esc_html_e( 'End Time', 'kmbk-event-engine' ); ?></strong></label>
					<input type="time" id="kmbkee_end_time" name="kmbkee_end_time" value="<?php echo esc_attr( $end_time ); ?>" />
				</div>
				<div class="kmbkee-check-wrap">
					<label>
						<input type="checkbox" id="kmbkee_all_day" name="kmbkee_all_day" value="1" <?php checked( $all_day ); ?> />
						<strong><?php esc_html_e( 'All-Day Event', 'kmbk-event-engine' ); ?></strong>
					</label>
				</div>
			</div>

			<div class="kmbkee-row kmbkee-row--2">
				<div>
					<label for="kmbkee_location"><strong><?php esc_html_e( 'Location (optional)', 'kmbk-event-engine' ); ?></strong></label>
					<input type="text" id="kmbkee_location" name="kmbkee_location" value="<?php echo esc_attr( $location ); ?>" placeholder="Community Hall, Room 2B or Online" />
				</div>
				<div>
					<label for="kmbkee_url"><strong><?php esc_html_e( 'Meeting / Info Link (optional)', 'kmbk-event-engine' ); ?></strong></label>
					<input type="url" id="kmbkee_url" name="kmbkee_url" value="<?php echo esc_attr( $event_url ); ?>" placeholder="https://meet.example.com/room" />
				</div>
			</div>

			<hr />

			<div class="kmbkee-row kmbkee-row--3">
				<div>
					<label for="kmbkee_rec_freq"><strong><?php esc_html_e( 'Repeats', 'kmbk-event-engine' ); ?></strong></label>
					<select id="kmbkee_rec_freq" name="kmbkee_rec_freq">
						<option value="NONE" <?php selected( $rule['freq'], 'NONE' ); ?>><?php esc_html_e( 'Does not repeat', 'kmbk-event-engine' ); ?></option>
						<option value="DAILY" <?php selected( $rule['freq'], 'DAILY' ); ?>><?php esc_html_e( 'Daily', 'kmbk-event-engine' ); ?></option>
						<option value="WEEKLY" <?php selected( $rule['freq'], 'WEEKLY' ); ?>><?php esc_html_e( 'Weekly', 'kmbk-event-engine' ); ?></option>
						<option value="MONTHLY" <?php selected( $rule['freq'], 'MONTHLY' ); ?>><?php esc_html_e( 'Monthly', 'kmbk-event-engine' ); ?></option>
						<option value="YEARLY" <?php selected( $rule['freq'], 'YEARLY' ); ?>><?php esc_html_e( 'Yearly', 'kmbk-event-engine' ); ?></option>
					</select>
				</div>
				<div class="kmbkee-rec-only">
					<label for="kmbkee_rec_interval"><strong><?php esc_html_e( 'Every (interval)', 'kmbk-event-engine' ); ?></strong></label>
					<input type="number" id="kmbkee_rec_interval" name="kmbkee_rec_interval" min="1" max="99" value="<?php echo esc_attr( (string) $rule['interval'] ); ?>" />
				</div>
				<div class="kmbkee-rec-only">
					<label for="kmbkee_rec_end_type"><strong><?php esc_html_e( 'Ends', 'kmbk-event-engine' ); ?></strong></label>
					<select id="kmbkee_rec_end_type" name="kmbkee_rec_end_type">
						<option value="never" <?php selected( $rule['end_type'], 'never' ); ?>><?php esc_html_e( 'Never (rolling horizon)', 'kmbk-event-engine' ); ?></option>
						<option value="count" <?php selected( $rule['end_type'], 'count' ); ?>><?php esc_html_e( 'After N occurrences', 'kmbk-event-engine' ); ?></option>
						<option value="until" <?php selected( $rule['end_type'], 'until' ); ?>><?php esc_html_e( 'On specific date', 'kmbk-event-engine' ); ?></option>
					</select>
				</div>
			</div>

			<div class="kmbkee-rec-only">
				<div class="kmbkee-row kmbkee-row--2 kmbkee-rec-weekly">
					<div>
						<label><strong><?php esc_html_e( 'Repeat on Weekdays', 'kmbk-event-engine' ); ?></strong></label>
						<div class="kmbkee-weekday-pills">
							<?php foreach ( $days_map as $code => $lbl ) : ?>
								<label class="kmbkee-pill">
									<input type="checkbox" name="kmbkee_rec_byday[]" value="<?php echo esc_attr( $code ); ?>" <?php checked( in_array( $code, $rule['byday'], true ) ); ?> />
									<span><?php echo esc_html( $lbl ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				</div>

				<div class="kmbkee-row kmbkee-row--3 kmbkee-rec-monthly">
					<div>
						<label for="kmbkee_rec_monthly_mode"><strong><?php esc_html_e( 'Monthly Pattern', 'kmbk-event-engine' ); ?></strong></label>
						<select id="kmbkee_rec_monthly_mode" name="kmbkee_rec_monthly_mode">
							<option value="day_of_month" <?php selected( $rule['monthly_mode'], 'day_of_month' ); ?>><?php esc_html_e( 'Same day of month (e.g. 15th)', 'kmbk-event-engine' ); ?></option>
							<option value="nth_weekday" <?php selected( $rule['monthly_mode'], 'nth_weekday' ); ?>><?php esc_html_e( 'Nth weekday (e.g. 2nd Tuesday)', 'kmbk-event-engine' ); ?></option>
						</select>
					</div>
					<div>
						<label for="kmbkee_rec_bysetpos"><strong><?php esc_html_e( 'Ordinal', 'kmbk-event-engine' ); ?></strong></label>
						<select id="kmbkee_rec_bysetpos" name="kmbkee_rec_bysetpos">
							<option value="1" <?php selected( (int) $rule['bysetpos'], 1 ); ?>><?php esc_html_e( '1st', 'kmbk-event-engine' ); ?></option>
							<option value="2" <?php selected( (int) $rule['bysetpos'], 2 ); ?>><?php esc_html_e( '2nd', 'kmbk-event-engine' ); ?></option>
							<option value="3" <?php selected( (int) $rule['bysetpos'], 3 ); ?>><?php esc_html_e( '3rd', 'kmbk-event-engine' ); ?></option>
							<option value="4" <?php selected( (int) $rule['bysetpos'], 4 ); ?>><?php esc_html_e( '4th', 'kmbk-event-engine' ); ?></option>
							<option value="-1" <?php selected( (int) $rule['bysetpos'], -1 ); ?>><?php esc_html_e( 'Last', 'kmbk-event-engine' ); ?></option>
						</select>
					</div>
					<div>
						<label for="kmbkee_rec_nth_weekday"><strong><?php esc_html_e( 'Weekday', 'kmbk-event-engine' ); ?></strong></label>
						<select id="kmbkee_rec_nth_weekday" name="kmbkee_rec_nth_weekday">
							<?php foreach ( $days_map as $code => $lbl ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $rule['nth_weekday'], $code ); ?>><?php echo esc_html( $lbl ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<div class="kmbkee-row kmbkee-row--3">
					<div class="kmbkee-end-count">
						<label for="kmbkee_rec_count"><strong><?php esc_html_e( 'Occurrences Count', 'kmbk-event-engine' ); ?></strong></label>
						<input type="number" id="kmbkee_rec_count" name="kmbkee_rec_count" min="1" max="500" value="<?php echo esc_attr( (string) $rule['count'] ); ?>" />
					</div>
					<div class="kmbkee-end-until">
						<label for="kmbkee_rec_until"><strong><?php esc_html_e( 'Repeat Until Date', 'kmbk-event-engine' ); ?></strong></label>
						<input type="date" id="kmbkee_rec_until" name="kmbkee_rec_until" value="<?php echo esc_attr( (string) $rule['until'] ); ?>" />
					</div>
					<div>
						<label for="kmbkee_rec_exdates"><strong><?php esc_html_e( 'Skip Dates (YYYY-MM-DD, comma-separated)', 'kmbk-event-engine' ); ?></strong></label>
						<input type="text" id="kmbkee_rec_exdates" name="kmbkee_rec_exdates" value="<?php echo esc_attr( implode( ', ', $rule['exdates'] ) ); ?>" placeholder="2026-12-25, 2027-01-01" />
					</div>
				</div>
			</div>

			<?php do_action( 'kmbk_event_engine_event_metabox_after', $post ); ?>
		</div>
		<script>
		(function(){
			var freq = document.getElementById('kmbkee_rec_freq');
			var endType = document.getElementById('kmbkee_rec_end_type');
			var allDay = document.getElementById('kmbkee_all_day');
			function sync(){
				var f = freq ? freq.value : 'NONE';
				document.querySelectorAll('.kmbkee-rec-only').forEach(function(el){ el.style.display = f === 'NONE' ? 'none' : ''; });
				document.querySelectorAll('.kmbkee-rec-weekly').forEach(function(el){ el.style.display = f === 'WEEKLY' ? '' : 'none'; });
				document.querySelectorAll('.kmbkee-rec-monthly').forEach(function(el){ el.style.display = f === 'MONTHLY' ? '' : 'none'; });
				var et = endType ? endType.value : 'never';
				document.querySelectorAll('.kmbkee-end-count').forEach(function(el){ el.style.display = et === 'count' ? '' : 'none'; });
				document.querySelectorAll('.kmbkee-end-until').forEach(function(el){ el.style.display = et === 'until' ? '' : 'none'; });
				var ad = allDay && allDay.checked;
				document.querySelectorAll('.kmbkee-time-field').forEach(function(el){ el.style.display = ad ? 'none' : ''; });
			}
			if(freq) freq.addEventListener('change', sync);
			if(endType) endType.addEventListener('change', sync);
			if(allDay) allDay.addEventListener('change', sync);
			sync();
		})();
		</script>
		<?php
	}

	public function save_meta_box( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST['kmbkee_event_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_event_nonce'] ) ), 'kmbkee_save_event' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || 'revision' === $post->post_type ) {
			return;
		}

		$start_date = sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_start_date'] ?? '' ) );
		$end_date   = sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_end_date'] ?? $start_date ) );
		$start_time = sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_start_time'] ?? '09:00' ) );
		$end_time   = sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_end_time'] ?? '10:00' ) );
		$all_day    = ! empty( $_POST['kmbkee_all_day'] );
		$tz_in      = sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_timezone'] ?? wp_timezone_string() ) );
		$tz         = RecurrenceEngine::resolve_timezone( $tz_in );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
			return;
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
			$end_date = $start_date;
		}
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $start_time ) ) {
			$start_time = '09:00';
		}
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $end_time ) ) {
			$end_time = '10:00';
		}

		$start_local = $all_day ? ( $start_date . ' 00:00:00' ) : ( $start_date . ' ' . $start_time . ':00' );
		$end_local   = $all_day ? ( $end_date . ' 23:59:59' ) : ( $end_date . ' ' . $end_time . ':00' );

		$byday_in = isset( $_POST['kmbkee_rec_byday'] ) && is_array( $_POST['kmbkee_rec_byday'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['kmbkee_rec_byday'] ) )
			: array();

		$rule = RecurrenceEngine::normalize_rule(
			array(
				'freq'         => sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_rec_freq'] ?? 'NONE' ) ),
				'interval'     => absint( $_POST['kmbkee_rec_interval'] ?? 1 ),
				'byday'        => $byday_in,
				'monthly_mode' => sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_rec_monthly_mode'] ?? 'day_of_month' ) ),
				'bysetpos'     => (int) ( $_POST['kmbkee_rec_bysetpos'] ?? 1 ),
				'nth_weekday'  => sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_rec_nth_weekday'] ?? 'MO' ) ),
				'end_type'     => sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_rec_end_type'] ?? 'never' ) ),
				'count'        => absint( $_POST['kmbkee_rec_count'] ?? 10 ),
				'until'        => sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_rec_until'] ?? '' ) ),
				'exdates'      => sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_rec_exdates'] ?? '' ) ),
			)
		);

		update_post_meta( $post_id, self::META_START_LOCAL, $start_local );
		update_post_meta( $post_id, self::META_END_LOCAL, $end_local );
		update_post_meta( $post_id, self::META_ALL_DAY, $all_day ? '1' : '0' );
		update_post_meta( $post_id, self::META_TIMEZONE, $tz->getName() );
		update_post_meta( $post_id, self::META_LOCATION, sanitize_text_field( (string) wp_unslash( $_POST['kmbkee_location'] ?? '' ) ) );
		update_post_meta( $post_id, self::META_URL, esc_url_raw( trim( (string) wp_unslash( $_POST['kmbkee_url'] ?? '' ) ) ) );

		if ( 'NONE' === $rule['freq'] ) {
			delete_post_meta( $post_id, self::META_RECURRENCE );
		} else {
			update_post_meta( $post_id, self::META_RECURRENCE, wp_json_encode( $rule ) );
		}

		do_action( 'kmbk_event_engine_event_saved', $post_id, $post );

		$this->occurrences->rebuild_for_event( $post_id );
	}

	public function on_trashed_or_deleted( int $post_id ): void {
		if ( self::POST_TYPE === get_post_type( $post_id ) ) {
			$this->occurrences->delete_for_event( $post_id );
		}
	}

	public function on_untrashed( int $post_id ): void {
		if ( self::POST_TYPE === get_post_type( $post_id ) ) {
			$this->occurrences->rebuild_for_event( $post_id );
		}
	}

	public function on_rest_insert( \WP_Post $post ): void {
		$this->occurrences->rebuild_for_event( (int) $post->ID );
	}

	public function render_cat_color_add(): void {
		?>
		<div class="form-field">
			<label for="kmbkee_cat_color"><?php esc_html_e( 'Calendar Dot Color', 'kmbk-event-engine' ); ?></label>
			<input type="color" name="kmbkee_cat_color" id="kmbkee_cat_color" value="#2563eb" />
		</div>
		<?php
	}

	public function render_cat_color_edit( \WP_Term $term ): void {
		$color = (string) get_term_meta( $term->term_id, '_kmbkee_cat_color', true );
		if ( '' === $color ) {
			$color = '#2563eb';
		}
		?>
		<tr class="form-field">
			<th scope="row"><label for="kmbkee_cat_color"><?php esc_html_e( 'Calendar Dot Color', 'kmbk-event-engine' ); ?></label></th>
			<td><input type="color" name="kmbkee_cat_color" id="kmbkee_cat_color" value="<?php echo esc_attr( $color ); ?>" /></td>
		</tr>
		<?php
	}

	public function save_cat_color( int $term_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['kmbkee_cat_color'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$color = sanitize_hex_color( (string) wp_unslash( $_POST['kmbkee_cat_color'] ) ) ?: '#2563eb';
			update_term_meta( $term_id, '_kmbkee_cat_color', $color );
		}
	}

	/**
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function add_list_columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['kmbkee_date']       = __( 'Event Date', 'kmbk-event-engine' );
				$out['kmbkee_recurrence'] = __( 'Repeats', 'kmbk-event-engine' );
				$out['kmbkee_tz']         = __( 'Time Zone', 'kmbk-event-engine' );
			}
		}
		return $out;
	}

	public function render_list_column( string $col, int $post_id ): void {
		if ( 'kmbkee_date' === $col ) {
			$start   = (string) get_post_meta( $post_id, self::META_START_LOCAL, true );
			$all_day = ! empty( get_post_meta( $post_id, self::META_ALL_DAY, true ) );
			if ( '' === $start ) {
				echo '—';
				return;
			}
			echo esc_html( $all_day ? substr( $start, 0, 10 ) . ' (All Day)' : substr( $start, 0, 16 ) );
		} elseif ( 'kmbkee_recurrence' === $col ) {
			$raw     = get_post_meta( $post_id, self::META_RECURRENCE, true );
			$rule    = is_array( $raw ) ? $raw : ( is_string( $raw ) && '' !== $raw ? ( json_decode( $raw, true ) ?: array() ) : array() );
			$summary = RecurrenceEngine::human_summary( $rule );
			echo esc_html( '' !== $summary ? $summary : '—' );
		} elseif ( 'kmbkee_tz' === $col ) {
			echo esc_html( (string) ( get_post_meta( $post_id, self::META_TIMEZONE, true ) ?: wp_timezone_string() ) );
		}
	}
}

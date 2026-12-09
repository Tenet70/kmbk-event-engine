<?php
/**
 * Single event schedule header card & Schema.org Event JSON-LD output.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Frontend;

use KMBKEventEngine\Blocks\BlocksRegistrar;
use KMBKEventEngine\Calendar\RecurrenceEngine;
use KMBKEventEngine\Plugin;
use KMBKEventEngine\PostTypes\EventPostType;
use KMBKEventEngine\Sync\GoogleCalendarLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SingleEventRenderer {

	private BlocksRegistrar $blocks;

	public function __construct( BlocksRegistrar $blocks ) {
		$this->blocks = $blocks;
	}

	public function register_hooks(): void {
		add_filter( 'the_content', array( $this, 'prepend_event_card' ), 15 );
		add_action( 'wp_head', array( $this, 'render_json_ld' ), 20 );
	}

	public function prepend_event_card( string $content ): string {
		if ( ! is_singular( EventPostType::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post_id     = get_the_ID();
		$start_local = (string) get_post_meta( $post_id, EventPostType::META_START_LOCAL, true );
		if ( '' === $start_local ) {
			return $content;
		}

		$this->blocks->enqueue_frontend_assets();

		$end_local = (string) ( get_post_meta( $post_id, EventPostType::META_END_LOCAL, true ) ?: $start_local );
		$start_utc = (string) get_post_meta( $post_id, EventPostType::META_START_UTC, true );
		$end_utc   = (string) get_post_meta( $post_id, EventPostType::META_END_UTC, true );
		$all_day   = ! empty( get_post_meta( $post_id, EventPostType::META_ALL_DAY, true ) );
		$tz_str    = (string) ( get_post_meta( $post_id, EventPostType::META_TIMEZONE, true ) ?: wp_timezone_string() );
		$location  = (string) get_post_meta( $post_id, EventPostType::META_LOCATION, true );
		$event_url = (string) get_post_meta( $post_id, EventPostType::META_URL, true );
		$rec_raw   = get_post_meta( $post_id, EventPostType::META_RECURRENCE, true );
		$rule      = is_array( $rec_raw ) ? $rec_raw : ( is_string( $rec_raw ) && '' !== $rec_raw ? ( json_decode( $rec_raw, true ) ?: array() ) : array() );
		$rec_label = RecurrenceEngine::human_summary( $rule );

		$settings = Plugin::instance()->get_settings();
		$accent   = sanitize_hex_color( (string) ( $settings['accent_color'] ?? '#2563eb' ) ) ?: '#2563eb';
		$auto_tz  = ! empty( $settings['auto_local_timezone'] );

		$s_iso = '' !== $start_utc ? gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $start_utc . ' UTC' ) ?: time() ) : '';
		$e_iso = '' !== $end_utc ? gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $end_utc . ' UTC' ) ?: time() ) : '';

		$google_url = GoogleCalendarLinks::event_google_url( $post_id );
		$ics_url    = GoogleCalendarLinks::event_ics_url( $post_id );

		ob_start();
		?>
		<div class="kmbkee-single-card" style="--kmbkee-accent: <?php echo esc_attr( $accent ); ?>;" data-kmbkee-auto-tz="<?php echo $auto_tz ? '1' : '0'; ?>">
			<div class="kmbkee-single-row">
				<span class="kmbkee-single-label"><?php esc_html_e( 'When', 'kmbk-event-engine' ); ?></span>
				<span class="kmbkee-single-val"
					data-kmbkee-time="1"
					data-start-utc="<?php echo esc_attr( $s_iso ); ?>"
					data-end-utc="<?php echo esc_attr( $e_iso ); ?>"
					data-all-day="<?php echo $all_day ? '1' : '0'; ?>"
					data-event-tz="<?php echo esc_attr( $tz_str ); ?>">
					<?php echo esc_html( $all_day ? substr( $start_local, 0, 10 ) . ' (All Day)' : substr( $start_local, 0, 16 ) . ' – ' . substr( $end_local, 11, 5 ) . ' (' . $tz_str . ')' ); ?>
				</span>
			</div>
			<?php if ( '' !== $rec_label ) : ?>
				<div class="kmbkee-single-row">
					<span class="kmbkee-single-label"><?php esc_html_e( 'Repeats', 'kmbk-event-engine' ); ?></span>
					<span class="kmbkee-single-val"><?php echo esc_html( $rec_label ); ?></span>
				</div>
			<?php endif; ?>
			<?php if ( '' !== $location ) : ?>
				<div class="kmbkee-single-row">
					<span class="kmbkee-single-label"><?php esc_html_e( 'Location', 'kmbk-event-engine' ); ?></span>
					<span class="kmbkee-single-val"><?php echo esc_html( $location ); ?></span>
				</div>
			<?php endif; ?>
			<?php if ( '' !== $event_url ) : ?>
				<div class="kmbkee-single-row">
					<span class="kmbkee-single-label"><?php esc_html_e( 'Link', 'kmbk-event-engine' ); ?></span>
					<span class="kmbkee-single-val"><a href="<?php echo esc_url( $event_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $event_url ); ?></a></span>
				</div>
			<?php endif; ?>
			<div class="kmbkee-single-actions">
				<a class="kmbkee-btn kmbkee-btn--primary" href="<?php echo esc_url( $google_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Add to Google Calendar', 'kmbk-event-engine' ); ?></a>
				<a class="kmbkee-btn" href="<?php echo esc_url( $ics_url ); ?>"><?php esc_html_e( 'Download .ics (Apple / Outlook)', 'kmbk-event-engine' ); ?></a>
			</div>
		</div>
		<?php
		$card = (string) ob_get_clean();

		return $card . $content;
	}

	public function render_json_ld(): void {
		if ( ! is_singular( EventPostType::POST_TYPE ) ) {
			return;
		}
		$post_id     = get_queried_object_id();
		$start_local = (string) get_post_meta( $post_id, EventPostType::META_START_LOCAL, true );
		if ( '' === $start_local ) {
			return;
		}
		$end_local = (string) ( get_post_meta( $post_id, EventPostType::META_END_LOCAL, true ) ?: $start_local );
		$tz_str    = (string) ( get_post_meta( $post_id, EventPostType::META_TIMEZONE, true ) ?: wp_timezone_string() );
		$all_day   = ! empty( get_post_meta( $post_id, EventPostType::META_ALL_DAY, true ) );
		$tz        = RecurrenceEngine::resolve_timezone( $tz_str );

		try {
			$s_dt = new \DateTimeImmutable( $start_local, $tz );
			$e_dt = new \DateTimeImmutable( $end_local, $tz );
		} catch ( \Exception $e ) {
			return;
		}

		$schema = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'Event',
			'name'        => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ),
			'startDate'   => $all_day ? $s_dt->format( 'Y-m-d' ) : $s_dt->format( DATE_ATOM ),
			'endDate'     => $all_day ? $e_dt->format( 'Y-m-d' ) : $e_dt->format( DATE_ATOM ),
			'url'         => get_permalink( $post_id ),
			'eventStatus' => 'https://schema.org/EventScheduled',
		);

		$location = (string) get_post_meta( $post_id, EventPostType::META_LOCATION, true );
		if ( '' !== $location ) {
			$schema['location'] = array(
				'@type' => 'Place',
				'name'  => $location,
			);
		}

		$excerpt = wp_strip_all_tags( get_the_excerpt( $post_id ) );
		if ( '' !== $excerpt ) {
			$schema['description'] = $excerpt;
		}

		echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

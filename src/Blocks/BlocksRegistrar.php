<?php
/**
 * Native Gutenberg Blocks & matching Shortcodes with conditional asset loading.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Blocks;

use KMBKEventEngine\Api\EventsRestController;
use KMBKEventEngine\Database\OccurrenceRepository;
use KMBKEventEngine\Plugin;
use KMBKEventEngine\PostTypes\EventPostType;
use KMBKEventEngine\Sync\GoogleCalendarLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BlocksRegistrar {

	private OccurrenceRepository $occurrences;
	private bool $frontend_enqueued = false;

	public function __construct( OccurrenceRepository $occurrences ) {
		$this->occurrences = $occurrences;
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_blocks_and_shortcodes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
	}

	public function register_blocks_and_shortcodes(): void {
		wp_register_script(
			'kmbk-event-engine-blocks',
			KMBK_EVENT_ENGINE_URL . 'assets/js/blocks.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
			KMBK_EVENT_ENGINE_VERSION,
			true
		);

		wp_register_style(
			'kmbk-event-engine-calendar',
			KMBK_EVENT_ENGINE_URL . 'assets/css/calendar.css',
			array(),
			KMBK_EVENT_ENGINE_VERSION
		);

		wp_register_script(
			'kmbk-event-engine-calendar',
			KMBK_EVENT_ENGINE_URL . 'assets/js/calendar.js',
			array(),
			KMBK_EVENT_ENGINE_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		register_block_type(
			'kmbk-event-engine/calendar',
			array(
				'api_version'     => 2,
				'editor_script'   => 'kmbk-event-engine-blocks',
				'style'           => 'kmbk-event-engine-calendar',
				'render_callback' => array( $this, 'render_calendar_block' ),
				'attributes'      => array(
					'defaultView'       => array( 'type' => 'string', 'default' => 'month' ),
					'showViewSwitcher'  => array( 'type' => 'boolean', 'default' => true ),
					'category'          => array( 'type' => 'string', 'default' => '' ),
					'weekStart'         => array( 'type' => 'integer', 'default' => -1 ),
					'autoLocalTimezone' => array( 'type' => 'boolean', 'default' => true ),
					'showSubscribe'     => array( 'type' => 'boolean', 'default' => true ),
					'showAddLinks'      => array( 'type' => 'boolean', 'default' => true ),
					'showFilters'       => array( 'type' => 'boolean', 'default' => false ),
					'accentColor'       => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);

		register_block_type(
			'kmbk-event-engine/upcoming-events',
			array(
				'api_version'     => 2,
				'editor_script'   => 'kmbk-event-engine-blocks',
				'style'           => 'kmbk-event-engine-calendar',
				'render_callback' => array( $this, 'render_upcoming_block' ),
				'attributes'      => array(
					'limit'             => array( 'type' => 'integer', 'default' => 5 ),
					'category'          => array( 'type' => 'string', 'default' => '' ),
					'autoLocalTimezone' => array( 'type' => 'boolean', 'default' => true ),
					'showAddLinks'      => array( 'type' => 'boolean', 'default' => true ),
					'emptyText'         => array( 'type' => 'string', 'default' => 'No upcoming events scheduled.' ),
				),
			)
		);

		add_shortcode( 'kmbk_event_calendar', array( $this, 'shortcode_calendar' ) );
		add_shortcode( 'kmbk_upcoming_events', array( $this, 'shortcode_upcoming' ) );
	}

	public function enqueue_editor_assets(): void {
		$terms = get_terms(
			array(
				'taxonomy'   => EventPostType::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$cats  = array( array( 'label' => __( 'All Categories', 'kmbk-event-engine' ), 'value' => '' ) );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$cats[] = array( 'label' => $t->name, 'value' => $t->slug );
			}
		}

		wp_localize_script(
			'kmbk-event-engine-blocks',
			'kmbkEventEngineBlocks',
			array(
				'categories'   => $cats,
				'hasProViews'  => Plugin::instance()->has_feature( 'pro_views' ),
				'defaultColor' => (string) ( Plugin::instance()->get_settings()['accent_color'] ?? '#2563eb' ),
			)
		);
	}

	public function enqueue_frontend_assets(): void {
		if ( $this->frontend_enqueued ) {
			return;
		}
		$this->frontend_enqueued = true;

		wp_enqueue_style( 'kmbk-event-engine-calendar' );
		wp_enqueue_script( 'kmbk-event-engine-calendar' );

		$settings = Plugin::instance()->get_settings();
		$config   = array(
			'restUrl'      => rest_url( EventsRestController::NAMESPACE . '/events' ),
			'siteTimezone' => wp_timezone_string() ?: 'UTC',
			'timeFormat'   => (string) ( $settings['time_format'] ?? '12h' ),
			'weekStart'    => (int) ( $settings['week_start'] ?? (int) get_option( 'start_of_week', 0 ) ),
			'hasProViews'  => Plugin::instance()->has_feature( 'pro_views' ),
		);
		$config = (array) apply_filters( 'kmbk_event_engine_frontend_config', $config );

		wp_add_inline_script(
			'kmbk-event-engine-calendar',
			'window.kmbkEventEngineConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);

		do_action( 'kmbk_event_engine_enqueue_frontend_assets' );
	}

	/**
	 * @param array<string, mixed> $atts Block attributes.
	 */
	public function render_calendar_block( array $atts ): string {
		$this->enqueue_frontend_assets();

		$settings      = Plugin::instance()->get_settings();
		$allowed_views = array( 'month', 'list', 'agenda' );
		if ( Plugin::instance()->has_feature( 'pro_views' ) ) {
			$allowed_views[] = 'week';
		}

		$view = sanitize_key( (string) ( $atts['defaultView'] ?? ( $settings['default_view'] ?? 'month' ) ) );
		if ( ! in_array( $view, $allowed_views, true ) ) {
			$view = 'month';
		}

		$category  = sanitize_title( (string) ( $atts['category'] ?? '' ) );
		$week_star = isset( $atts['weekStart'] ) && (int) $atts['weekStart'] >= 0
			? ( (int) $atts['weekStart'] % 7 )
			: (int) ( $settings['week_start'] ?? (int) get_option( 'start_of_week', 0 ) );
		$auto_tz   = array_key_exists( 'autoLocalTimezone', $atts ) ? (bool) $atts['autoLocalTimezone'] : ! empty( $settings['auto_local_timezone'] );
		$show_sub  = array_key_exists( 'showSubscribe', $atts ) ? (bool) $atts['showSubscribe'] : true;
		$show_add  = array_key_exists( 'showAddLinks', $atts ) ? (bool) $atts['showAddLinks'] : true;
		$show_sw   = array_key_exists( 'showViewSwitcher', $atts ) ? (bool) $atts['showViewSwitcher'] : true;
		$show_flt  = ! empty( $atts['showFilters'] ) && Plugin::instance()->has_feature( 'pro_views' );
		$accent    = sanitize_hex_color( (string) ( $atts['accentColor'] ?? '' ) )
			?: ( sanitize_hex_color( (string) ( $settings['accent_color'] ?? '#2563eb' ) ) ?: '#2563eb' );

		// Preload current month +/- 7 days for instant first paint (zero flash).
		$start_utc = gmdate( 'Y-m-01 00:00:00', strtotime( '-7 days' ) );
		$end_utc   = gmdate( 'Y-m-t 23:59:59', strtotime( '+37 days' ) );
		$initial   = $this->occurrences->query_range(
			array(
				'start_utc' => $start_utc,
				'end_utc'   => $end_utc,
				'category'  => $category,
				'limit'     => 150,
			)
		);

		$terms = get_terms(
			array(
				'taxonomy'   => EventPostType::TAXONOMY,
				'hide_empty' => true,
			)
		);
		$cats  = array();
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$cats[] = array(
					'slug'  => $term->slug,
					'name'  => $term->name,
					'color' => (string) ( get_term_meta( $term->term_id, '_kmbkee_cat_color', true ) ?: $accent ),
				);
			}
		}

		$instance_cfg = array(
			'view'              => $view,
			'allowedViews'      => $allowed_views,
			'showViewSwitcher'  => $show_sw,
			'category'          => $category,
			'weekStart'         => $week_star,
			'autoLocalTimezone' => $auto_tz,
			'showSubscribe'     => $show_sub,
			'showAddLinks'      => $show_add,
			'showFilters'       => $show_flt,
			'icsFeedUrl'        => GoogleCalendarLinks::feed_url( $category ),
			'webcalUrl'         => GoogleCalendarLinks::webcal_url( $category ),
			'googleSubUrl'      => GoogleCalendarLinks::google_subscribe_url( $category ),
			'categories'        => $cats,
			'initialEvents'     => $initial,
		);

		ob_start();
		?>
		<div class="kmbkee-calendar-root" style="--kmbkee-accent: <?php echo esc_attr( $accent ); ?>;" data-kmbkee-config="<?php echo esc_attr( (string) wp_json_encode( $instance_cfg ) ); ?>">
			<div class="kmbkee-ssr-fallback">
				<?php if ( empty( $initial ) ) : ?>
					<p class="kmbkee-empty"><?php esc_html_e( 'No upcoming events scheduled.', 'kmbk-event-engine' ); ?></p>
				<?php else : ?>
					<ul class="kmbkee-ssr-list">
						<?php foreach ( array_slice( $initial, 0, 8 ) as $ev ) : ?>
							<li>
								<a href="<?php echo esc_url( (string) $ev['permalink'] ); ?>"><strong><?php echo esc_html( (string) $ev['title'] ); ?></strong></a>
								<span> — <?php echo esc_html( substr( (string) $ev['start_local'], 0, 16 ) . ' (' . (string) $ev['timezone'] . ')' ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $atts Block attributes.
	 */
	public function render_upcoming_block( array $atts ): string {
		$this->enqueue_frontend_assets();

		$settings   = Plugin::instance()->get_settings();
		$limit      = max( 1, min( 50, (int) ( $atts['limit'] ?? 5 ) ) );
		$category   = sanitize_title( (string) ( $atts['category'] ?? '' ) );
		$auto_tz    = array_key_exists( 'autoLocalTimezone', $atts ) ? (bool) $atts['autoLocalTimezone'] : ! empty( $settings['auto_local_timezone'] );
		$show_add   = array_key_exists( 'showAddLinks', $atts ) ? (bool) $atts['showAddLinks'] : true;
		$empty_text = sanitize_text_field( (string) ( $atts['emptyText'] ?? __( 'No upcoming events scheduled.', 'kmbk-event-engine' ) ) );
		$accent     = sanitize_hex_color( (string) ( $settings['accent_color'] ?? '#2563eb' ) ) ?: '#2563eb';

		$events = $this->occurrences->query_range(
			array(
				'start_utc' => gmdate( 'Y-m-d H:i:s' ),
				'end_utc'   => gmdate( 'Y-m-d H:i:s', strtotime( '+365 days' ) ),
				'category'  => $category,
				'limit'     => $limit,
			)
		);

		ob_start();
		?>
		<div class="kmbkee-upcoming" style="--kmbkee-accent: <?php echo esc_attr( $accent ); ?>;" data-kmbkee-auto-tz="<?php echo $auto_tz ? '1' : '0'; ?>">
			<?php if ( empty( $events ) ) : ?>
				<p class="kmbkee-empty"><?php echo esc_html( $empty_text ); ?></p>
			<?php else : ?>
				<ul class="kmbkee-upcoming-list">
					<?php foreach ( $events as $ev ) : ?>
						<li class="kmbkee-upcoming-item">
							<span class="kmbkee-dot" style="background: <?php echo esc_attr( (string) $ev['color'] ); ?>;"></span>
							<div class="kmbkee-upcoming-body">
								<a class="kmbkee-upcoming-title" href="<?php echo esc_url( (string) $ev['permalink'] ); ?>">
									<?php echo esc_html( (string) $ev['title'] ); ?>
								</a>
								<div class="kmbkee-upcoming-meta"
									data-kmbkee-time="1"
									data-start-utc="<?php echo esc_attr( (string) $ev['start_utc'] ); ?>"
									data-end-utc="<?php echo esc_attr( (string) $ev['end_utc'] ); ?>"
									data-all-day="<?php echo ! empty( $ev['all_day'] ) ? '1' : '0'; ?>"
									data-event-tz="<?php echo esc_attr( (string) $ev['timezone'] ); ?>">
									<?php echo esc_html( ! empty( $ev['all_day'] ) ? substr( (string) $ev['start_local'], 0, 10 ) . ' · All Day' : substr( (string) $ev['start_local'], 0, 16 ) . ' ' . (string) $ev['timezone'] ); ?>
								</div>
								<?php if ( '' !== (string) $ev['location'] ) : ?>
									<div class="kmbkee-upcoming-loc"><?php echo esc_html( (string) $ev['location'] ); ?></div>
								<?php endif; ?>
								<?php if ( $show_add ) : ?>
									<div class="kmbkee-upcoming-actions">
										<a href="<?php echo esc_url( (string) $ev['google_url'] ); ?>" target="_blank" rel="noopener noreferrer">+ Google</a>
										<a href="<?php echo esc_url( (string) $ev['ics_url'] ); ?>">+ .ics</a>
									</div>
								<?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function shortcode_calendar( $atts ): string {
		$parsed = shortcode_atts(
			array(
				'view'          => 'month',
				'category'      => '',
				'switcher'      => '1',
				'subscribe'     => '1',
				'add_links'     => '1',
				'filters'       => '0',
				'local_tz'      => '1',
				'accent_color'  => '',
			),
			is_array( $atts ) ? $atts : array(),
			'kmbk_event_calendar'
		);

		return $this->render_calendar_block(
			array(
				'defaultView'       => (string) $parsed['view'],
				'category'          => (string) $parsed['category'],
				'showViewSwitcher'  => '0' !== (string) $parsed['switcher'],
				'showSubscribe'     => '0' !== (string) $parsed['subscribe'],
				'showAddLinks'      => '0' !== (string) $parsed['add_links'],
				'showFilters'       => '1' === (string) $parsed['filters'],
				'autoLocalTimezone' => '0' !== (string) $parsed['local_tz'],
				'accentColor'       => (string) $parsed['accent_color'],
			)
		);
	}

	/**
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function shortcode_upcoming( $atts ): string {
		$parsed = shortcode_atts(
			array(
				'limit'      => '5',
				'category'   => '',
				'local_tz'   => '1',
				'add_links'  => '1',
				'empty_text' => __( 'No upcoming events scheduled.', 'kmbk-event-engine' ),
			),
			is_array( $atts ) ? $atts : array(),
			'kmbk_upcoming_events'
		);

		return $this->render_upcoming_block(
			array(
				'limit'             => (int) $parsed['limit'],
				'category'          => (string) $parsed['category'],
				'autoLocalTimezone' => '0' !== (string) $parsed['local_tz'],
				'showAddLinks'      => '0' !== (string) $parsed['add_links'],
				'emptyText'         => (string) $parsed['empty_text'],
			)
		);
	}
}

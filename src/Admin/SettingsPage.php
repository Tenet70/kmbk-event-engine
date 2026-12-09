<?php
/**
 * Clean, zero-upsell Settings page under Events -> Settings.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Admin;

use KMBKEventEngine\Calendar\RecurrenceEngine;
use KMBKEventEngine\Plugin;
use KMBKEventEngine\PostTypes\EventPostType;
use KMBKEventEngine\Sync\GoogleCalendarLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SettingsPage {

	public const MENU_SLUG = 'kmbk-event-engine-settings';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_kmbkee_save_settings', array( $this, 'handle_save' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			'edit.php?post_type=' . EventPostType::POST_TYPE,
			__( 'Event Engine Settings', 'kmbk-event-engine' ),
			__( 'Settings', 'kmbk-event-engine' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'kmbk-event-engine' ) );
		}
		check_admin_referer( 'kmbkee_save_settings', 'kmbkee_settings_nonce' );

		$current = Plugin::instance()->get_settings();
		$tz_in   = sanitize_text_field( (string) wp_unslash( $_POST['default_timezone'] ?? wp_timezone_string() ) );
		$tz      = RecurrenceEngine::resolve_timezone( $tz_in );

		$view = sanitize_key( (string) wp_unslash( $_POST['default_view'] ?? 'month' ) );
		if ( ! in_array( $view, array( 'month', 'list', 'agenda', 'week' ), true ) ) {
			$view = 'month';
		}

		$time_fmt = sanitize_key( (string) wp_unslash( $_POST['time_format'] ?? '12h' ) );
		if ( ! in_array( $time_fmt, array( '12h', '24h' ), true ) ) {
			$time_fmt = '12h';
		}

		$old_slug = (string) ( $current['archive_slug'] ?? 'events' );
		$new_slug = sanitize_title( (string) wp_unslash( $_POST['archive_slug'] ?? 'events' ) ) ?: 'events';

		$updated = array(
			'default_timezone'          => $tz->getName(),
			'default_view'              => $view,
			'week_start'                => max( 0, min( 6, absint( $_POST['week_start'] ?? 0 ) ) ),
			'time_format'               => $time_fmt,
			'auto_local_timezone'       => ! empty( $_POST['auto_local_timezone'] ) ? 1 : 0,
			'accent_color'              => sanitize_hex_color( (string) wp_unslash( $_POST['accent_color'] ?? '#2563eb' ) ) ?: '#2563eb',
			'recurrence_horizon_months' => max( 6, min( 60, absint( $_POST['recurrence_horizon_months'] ?? 24 ) ) ),
			'archive_slug'              => $new_slug,
			'delete_data_on_uninstall'  => ! empty( $_POST['delete_data_on_uninstall'] ) ? 1 : 0,
		);

		Plugin::instance()->update_settings( $updated );

		if ( $old_slug !== $new_slug ) {
			EventPostType::register_post_type_and_taxonomy();
			flush_rewrite_rules();
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'  => EventPostType::POST_TYPE,
					'page'       => self::MENU_SLUG,
					'tab'        => 'general',
					'kmbkee_msg' => 'saved',
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tabs = array(
			'general' => __( 'General & Feeds', 'kmbk-event-engine' ),
		);
		$tabs = (array) apply_filters( 'kmbk_event_engine_settings_tabs', $tabs );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = sanitize_key( (string) wp_unslash( $_GET['tab'] ?? 'general' ) );
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'general';
		}

		$s       = Plugin::instance()->get_settings();
		$tz_list = \DateTimeZone::listIdentifiers();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkee_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkee-admin-wrap">
			<div class="kmbkee-admin-header">
				<h1>
					<?php esc_html_e( 'KMBK Event Engine', 'kmbk-event-engine' ); ?>
					<span class="kmbkee-ver-pill"><?php echo esc_html( Plugin::instance()->is_pro_active() ? 'PRO' : 'v' . KMBK_EVENT_ENGINE_VERSION ); ?></span>
				</h1>
				<a class="button" href="<?php echo esc_url( GoogleCalendarLinks::feed_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View Live .ics Feed', 'kmbk-event-engine' ); ?></a>
			</div>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'kmbk-event-engine' ); ?></p></div>
			<?php endif; ?>

			<?php if ( count( $tabs ) > 1 ) : ?>
				<nav class="nav-tab-wrapper">
					<?php foreach ( $tabs as $slug => $label ) : ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'post_type' => EventPostType::POST_TYPE, 'page' => self::MENU_SLUG, 'tab' => $slug ), admin_url( 'edit.php' ) ) ); ?>"
							class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<?php if ( 'general' === $active_tab ) : ?>
				<div class="kmbkee-panel">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="kmbkee_save_settings" />
						<?php wp_nonce_field( 'kmbkee_save_settings', 'kmbkee_settings_nonce' ); ?>
						<table class="form-table">
							<tr>
								<th><label for="default_timezone"><?php esc_html_e( 'Default Event Time Zone', 'kmbk-event-engine' ); ?></label></th>
								<td>
									<select id="default_timezone" name="default_timezone">
										<?php foreach ( $tz_list as $ident ) : ?>
											<option value="<?php echo esc_attr( $ident ); ?>" <?php selected( (string) $s['default_timezone'], $ident ); ?>><?php echo esc_html( $ident ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
							<tr>
								<th><label for="default_view"><?php esc_html_e( 'Default Calendar View', 'kmbk-event-engine' ); ?></label></th>
								<td>
									<select id="default_view" name="default_view">
										<option value="month" <?php selected( $s['default_view'], 'month' ); ?>><?php esc_html_e( 'Month Grid', 'kmbk-event-engine' ); ?></option>
										<option value="list" <?php selected( $s['default_view'], 'list' ); ?>><?php esc_html_e( 'Upcoming List', 'kmbk-event-engine' ); ?></option>
										<option value="agenda" <?php selected( $s['default_view'], 'agenda' ); ?>><?php esc_html_e( 'Compact Agenda', 'kmbk-event-engine' ); ?></option>
										<?php if ( Plugin::instance()->has_feature( 'pro_views' ) ) : ?>
											<option value="week" <?php selected( $s['default_view'], 'week' ); ?>><?php esc_html_e( 'Week Grid (Pro)', 'kmbk-event-engine' ); ?></option>
										<?php endif; ?>
									</select>
								</td>
							</tr>
							<tr>
								<th><label for="week_start"><?php esc_html_e( 'Week Starts On', 'kmbk-event-engine' ); ?></label></th>
								<td>
									<select id="week_start" name="week_start">
										<option value="0" <?php selected( (int) $s['week_start'], 0 ); ?>><?php esc_html_e( 'Sunday', 'kmbk-event-engine' ); ?></option>
										<option value="1" <?php selected( (int) $s['week_start'], 1 ); ?>><?php esc_html_e( 'Monday', 'kmbk-event-engine' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th><label for="time_format"><?php esc_html_e( 'Time Format', 'kmbk-event-engine' ); ?></label></th>
								<td>
									<select id="time_format" name="time_format">
										<option value="12h" <?php selected( $s['time_format'], '12h' ); ?>>12-hour (2:30 PM)</option>
										<option value="24h" <?php selected( $s['time_format'], '24h' ); ?>>24-hour (14:30)</option>
									</select>
								</td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Visitor Local Time Zone', 'kmbk-event-engine' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="auto_local_timezone" value="1" <?php checked( ! empty( $s['auto_local_timezone'] ) ); ?> />
										<?php esc_html_e( 'Automatically convert event times to each visitor\'s local browser time zone (with a switcher pill).', 'kmbk-event-engine' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th><label for="accent_color"><?php esc_html_e( 'Default Accent Color', 'kmbk-event-engine' ); ?></label></th>
								<td><input type="color" id="accent_color" name="accent_color" value="<?php echo esc_attr( (string) $s['accent_color'] ); ?>" /></td>
							</tr>
							<tr>
								<th><label for="recurrence_horizon_months"><?php esc_html_e( 'Recurrence Materialization Horizon (Months)', 'kmbk-event-engine' ); ?></label></th>
								<td>
									<input type="number" id="recurrence_horizon_months" name="recurrence_horizon_months" min="6" max="60" value="<?php echo esc_attr( (string) $s['recurrence_horizon_months'] ); ?>" class="small-text" />
									<p class="description"><?php esc_html_e( 'How far ahead open-ended recurring events are pre-indexed for instant queries (default: 24 months).', 'kmbk-event-engine' ); ?></p>
								</td>
							</tr>
							<tr>
								<th><label for="archive_slug"><?php esc_html_e( 'Events URL Slug', 'kmbk-event-engine' ); ?></label></th>
								<td><input type="text" id="archive_slug" name="archive_slug" value="<?php echo esc_attr( (string) $s['archive_slug'] ); ?>" class="regular-text code" /></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Uninstall Cleanup', 'kmbk-event-engine' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $s['delete_data_on_uninstall'] ) ); ?> />
										<?php esc_html_e( 'Delete plugin options and the occurrence index table when deleting the plugin (event posts are preserved).', 'kmbk-event-engine' ); ?>
									</label>
								</td>
							</tr>
						</table>
						<?php submit_button( __( 'Save Settings', 'kmbk-event-engine' ) ); ?>
					</form>
				</div>

				<div class="kmbkee-panel">
					<h2><?php esc_html_e( 'Live Calendar Sync Feeds', 'kmbk-event-engine' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Share these RFC 5545 feeds so visitors can subscribe from Google Calendar, Apple Calendar, or Outlook. Append ?category=your-slug to filter by category.', 'kmbk-event-engine' ); ?></p>
					<table class="form-table">
						<tr>
							<th><?php esc_html_e( 'iCal (.ics) Feed URL', 'kmbk-event-engine' ); ?></th>
							<td><code><?php echo esc_html( GoogleCalendarLinks::feed_url() ); ?></code></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Webcal Subscribe URL', 'kmbk-event-engine' ); ?></th>
							<td><code><?php echo esc_html( GoogleCalendarLinks::webcal_url() ); ?></code></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Shortcodes', 'kmbk-event-engine' ); ?></th>
							<td>
								<code>[kmbk_event_calendar]</code> &nbsp; <code>[kmbk_upcoming_events limit="5"]</code>
								<p class="description"><?php esc_html_e( 'Or insert the native "Event Calendar" and "Upcoming Events" Gutenberg blocks directly in the Block Editor.', 'kmbk-event-engine' ); ?></p>
							</td>
						</tr>
					</table>
				</div>
			<?php else : ?>
				<?php do_action( 'kmbk_event_engine_render_settings_tab_' . $active_tab, $s ); ?>
			<?php endif; ?>
		</div>
		<?php
	}
}

<?php
/**
 * Plugin Name:       KMBK Event Engine — Zero-Bloat Events Calendar
 * Plugin URI:        https://github.com/Tenet70/kmbk-event-engine
 * Description:       A fast, zero-bloat WordPress events calendar with native Gutenberg blocks, DST-safe recurring events (RFC 5545), true IANA time zones, and Google Calendar / iCal (.ics) sync—and nothing else.
 * Version:           1.0.0
 * Tested up to: 7.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            KMBK Event Engine
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kmbk-event-engine
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KMBK_EVENT_ENGINE_VERSION', '1.0.0' );
define( 'KMBK_EVENT_ENGINE_DB_VERSION', '1.0.0' );
define( 'KMBK_EVENT_ENGINE_FILE', __FILE__ );
define( 'KMBK_EVENT_ENGINE_PATH', plugin_dir_path( __FILE__ ) );
define( 'KMBK_EVENT_ENGINE_URL', plugin_dir_url( __FILE__ ) );
define( 'KMBK_EVENT_ENGINE_BASENAME', plugin_basename( __FILE__ ) );

require_once KMBK_EVENT_ENGINE_PATH . 'src/Autoloader.php';

\KMBKEventEngine\Autoloader::register();

register_activation_hook( __FILE__, array( \KMBKEventEngine\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \KMBKEventEngine\Activator::class, 'deactivate' ) );

/**
 * Return the singleton KMBK Event Engine instance.
 */
function kmbk_event_engine(): \KMBKEventEngine\Plugin {
	return \KMBKEventEngine\Plugin::instance();
}

add_action(
	'plugins_loaded',
	static function (): void {
		kmbk_event_engine()->boot();
	}
);

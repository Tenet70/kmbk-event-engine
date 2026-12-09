=== KMBK Event Engine — Zero-Bloat Events Calendar ===
Contributors: tenet70
Tags: events, calendar, gutenberg, recurring events, ical
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A fast, native Gutenberg-block WordPress events calendar for recurring events, true IANA time zones, and Google/iCal sync—and nothing else.

== Description ==

KMBK Event Engine is a lightweight, zero-bloat events calendar built for modern WordPress sites:

* **Native Gutenberg Blocks**: Event Calendar (Month, List, Agenda) and Upcoming Events List, plus matching shortcodes.
* **Zero Bloat & Zero Upsells**: Assets only enqueue on pages containing a calendar block, shortcode, or single event. No ticketing, venue sprawl, or admin nags.
* **DST-Safe Recurring Events**: Daily, Weekly, Monthly (day-of-month or Nth weekday), and Yearly rules with interval, count/until limits, and skip dates (`EXDATE`), indexed in a single fast table.
* **True IANA Time Zones**: Automatic browser time zone detection via `Intl.DateTimeFormat` with a one-click site/local toggle.
* **Google Calendar & iCal (.ics) Sync**: Live RFC 5545 `/kmbk-events.ics` feed, `webcal://` subscription links, and per-event Google Calendar & `.ics` buttons.

== Installation ==

1. Upload the `kmbk-event-engine` folder to `/wp-content/plugins/` or install via Plugins -> Add New -> Upload Plugin.
2. Activate the plugin.
3. Add events under Events -> Add Event and drop the Event Calendar block onto any page.

== Changelog ==

= 1.0.0 =
* Initial release with Gutenberg blocks, DST-safe RFC 5545 recurrence engine, IANA time zone support, live `.ics` feed, Google Calendar links, and Schema.org JSON-LD.

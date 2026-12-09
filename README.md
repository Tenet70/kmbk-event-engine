# KMBK Event Engine — Zero-Bloat Events Calendar

**A fast, native Gutenberg-block WordPress events calendar that handles recurring events, true IANA time zones, and Google/iCal sync—and nothing else.**

No bloated ticketing engines. No venue/organizer CPT sprawl. No dashboard upsell banners. Zero external JS/PHP library dependencies.

---

## Why KMBK Event Engine?

Legacy calendar plugins have ballooned into massive event-marketing suites that add dozens of database tables, load hundreds of kilobytes of scripts on every page, and flood WP Admin with upsells.

**KMBK Event Engine** strips WordPress event scheduling back to what sites actually need:

- **Native Gutenberg Blocks (`kmbk-event-engine/calendar` & `kmbk-event-engine/upcoming-events`)** — Month Grid, Upcoming List, and Compact Agenda views with live month navigation, zero-flash SSR preloading, and conditional asset loading (scripts/styles load *only* on pages with a calendar or single event).
- **DST-Safe Recurring Events (RFC 5545)** — Daily, Weekly (multi-weekday), Monthly (day-of-month or Nth weekday like *2nd Tuesday* / *Last Friday*), and Yearly rules with `COUNT`, `UNTIL`, and `EXDATE` skip dates—materialized into a single indexed table (`wp_kmbkee_occurrences`) for instant date-range queries.
- **True IANA Time Zones** — Store events in any IANA time zone (e.g., `America/Vancouver`, `Europe/London`), preserve wall-clock local time across Daylight Saving Time transitions, and automatically convert times to each visitor's browser time zone with a one-click toggle.
- **Google Calendar & RFC 5545 `.ics` Sync** — Live subscribable `/kmbk-events.ics` feed (with `webcal://`, Google Calendar subscribe, and `?category=` filtering), plus one-click **Add to Google Calendar** and single-event `.ics` downloads.
- **Built-in Schema.org `Event` JSON-LD** — Automatic structured data on single event pages.

---

## Quick Start

1. Upload and activate **KMBK Event Engine**.
2. Create an event under **Events → Add Event** (set start/end date, IANA time zone, optional location/link, and recurrence).
3. Insert the **Event Calendar** or **Upcoming Events List** Gutenberg block on any page (or use `[kmbk_event_calendar]` / `[kmbk_upcoming_events]`).
4. Share your live `.ics` subscription feed at `https://yoursite.com/kmbk-events.ics`.

---

## Requirements

- WordPress 6.2+
- PHP 7.4+
- Licensed under GPL-2.0-or-later

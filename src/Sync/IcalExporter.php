<?php
/**
 * RFC 5545 compliant iCalendar (.ics) live feed & single-event exporter.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Sync;

use KMBKEventEngine\Calendar\RecurrenceEngine;
use KMBKEventEngine\PostTypes\EventPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IcalExporter {

	public const QUERY_VAR = 'kmbk_events_ics';

	public function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'maybe_serve_feed' ), 1 );
	}

	public static function register_rewrite_rules(): void {
		add_rewrite_rule( '^kmbk-events\.ics$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	/**
	 * @param array<int, string> $vars Query vars.
	 * @return array<int, string>
	 */
	public function register_query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function maybe_serve_feed(): void {
		$flag = get_query_var( self::QUERY_VAR );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $flag ) && empty( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
		$category = isset( $_GET['category'] ) ? sanitize_title( (string) wp_unslash( $_GET['category'] ) ) : '';
		// phpcs:enable

		$query_args = array(
			'post_type'      => EventPostType::POST_TYPE,
			'post_status'    => array( 'publish' ),
			'posts_per_page' => 250,
			'orderby'        => 'meta_value',
			'meta_key'       => EventPostType::META_START_UTC,
			'order'          => 'ASC',
		);

		if ( $event_id > 0 ) {
			$query_args['p']              = $event_id;
			$query_args['posts_per_page'] = 1;
		} elseif ( '' !== $category ) {
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => EventPostType::TAXONOMY,
					'field'    => 'slug',
					'terms'    => $category,
				),
			);
		}

		/**
		 * Allow extensions (e.g., Pro Private Token Feeds) to adjust the feed WP_Query args.
		 *
		 * @param array<string, mixed> $query_args WP_Query args.
		 * @param int                  $event_id   Single event ID (0 for full feed).
		 * @param string               $category   Category slug filter.
		 */
		$query_args = (array) apply_filters( 'kmbk_event_engine_ics_query_args', $query_args, $event_id, $category );

		$events   = get_posts( $query_args );
		$filename = $event_id > 0 ? 'event-' . $event_id . '.ics' : ( '' !== $category ? 'events-' . $category . '.ics' : 'kmbk-events.ics' );
		$cal_name = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) . ' Events';
		if ( '' !== $category ) {
			$term = get_term_by( 'slug', $category, EventPostType::TAXONOMY );
			if ( $term instanceof \WP_Term ) {
				$cal_name .= ' — ' . $term->name;
			}
		}

		$ics = self::build_vcalendar( $events, $cal_name );

		status_header( 200 );
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Cache-Control: public, max-age=900' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo $ics; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Build an RFC 5545 VCALENDAR string from WP_Post event objects.
	 *
	 * @param array<int, \WP_Post> $events   Event posts.
	 * @param string               $cal_name Calendar display name.
	 */
	public static function build_vcalendar( array $events, string $cal_name ): string {
		$host  = (string) ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'localhost' );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//KMBK Event Engine//WordPress Events Calendar//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::escape_text( $cal_name ),
			'X-WR-TIMEZONE:' . wp_timezone_string(),
		);

		$dtstamp = gmdate( 'Ymd\THis\Z' );

		foreach ( $events as $post ) {
			$eid         = (int) $post->ID;
			$start_local = (string) get_post_meta( $eid, EventPostType::META_START_LOCAL, true );
			$end_local   = (string) get_post_meta( $eid, EventPostType::META_END_LOCAL, true );
			if ( '' === $start_local ) {
				continue;
			}
			if ( '' === $end_local ) {
				$end_local = $start_local;
			}

			$tz_str  = (string) get_post_meta( $eid, EventPostType::META_TIMEZONE, true );
			$tz      = RecurrenceEngine::resolve_timezone( $tz_str );
			$all_day = ! empty( get_post_meta( $eid, EventPostType::META_ALL_DAY, true ) );

			try {
				$s_dt = new \DateTimeImmutable( $start_local, $tz );
				$e_dt = new \DateTimeImmutable( $end_local, $tz );
			} catch ( \Exception $e ) {
				continue;
			}

			$ext_uid = (string) get_post_meta( $eid, '_kmbkee_external_uid', true );
			$uid     = '' !== $ext_uid ? $ext_uid : "kmbkee-{$eid}@{$host}";

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . $uid;
			$lines[] = 'DTSTAMP:' . $dtstamp;

			if ( $all_day ) {
				// RFC 5545 all-day DTEND is exclusive (+1 day).
				$lines[] = 'DTSTART;VALUE=DATE:' . $s_dt->format( 'Ymd' );
				$lines[] = 'DTEND;VALUE=DATE:' . $e_dt->modify( '+1 day' )->format( 'Ymd' );
			} else {
				$tz_name = $tz->getName();
				if ( 'UTC' === $tz_name ) {
					$lines[] = 'DTSTART:' . $s_dt->format( 'Ymd\THis\Z' );
					$lines[] = 'DTEND:' . $e_dt->format( 'Ymd\THis\Z' );
				} else {
					$lines[] = 'DTSTART;TZID=' . $tz_name . ':' . $s_dt->format( 'Ymd\THis' );
					$lines[] = 'DTEND;TZID=' . $tz_name . ':' . $e_dt->format( 'Ymd\THis' );
				}
			}

			$rec_raw = get_post_meta( $eid, EventPostType::META_RECURRENCE, true );
			$rule    = is_array( $rec_raw ) ? $rec_raw : ( is_string( $rec_raw ) && '' !== $rec_raw ? ( json_decode( $rec_raw, true ) ?: array() ) : array() );
			$norm    = RecurrenceEngine::normalize_rule( $rule );
			$rrule   = RecurrenceEngine::to_rrule_string( $norm );
			if ( '' !== $rrule ) {
				$lines[] = 'RRULE:' . $rrule;
			}

			if ( ! empty( $norm['exdates'] ) ) {
				$ex_formatted = array();
				$time_part    = $s_dt->format( 'His' );
				foreach ( $norm['exdates'] as $ex_date ) {
					$compact = str_replace( '-', '', $ex_date );
					$ex_formatted[] = $all_day ? $compact : ( $compact . 'T' . $time_part );
				}
				if ( $all_day ) {
					$lines[] = 'EXDATE;VALUE=DATE:' . implode( ',', $ex_formatted );
				} elseif ( 'UTC' === $tz->getName() ) {
					$lines[] = 'EXDATE:' . implode( ',', array_map( static fn( string $v ): string => $v . 'Z', $ex_formatted ) );
				} else {
					$lines[] = 'EXDATE;TZID=' . $tz->getName() . ':' . implode( ',', $ex_formatted );
				}
			}

			$summary = html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' );
			$desc    = wp_strip_all_tags( (string) ( $post->post_excerpt ?: $post->post_content ) );
			$loc     = (string) get_post_meta( $eid, EventPostType::META_LOCATION, true );
			$ev_url  = (string) get_post_meta( $eid, EventPostType::META_URL, true );
			$link    = '' !== $ev_url ? $ev_url : (string) get_permalink( $eid );

			$lines[] = 'SUMMARY:' . self::escape_text( $summary );
			if ( '' !== trim( $desc ) ) {
				$lines[] = 'DESCRIPTION:' . self::escape_text( trim( $desc ) );
			}
			if ( '' !== trim( $loc ) ) {
				$lines[] = 'LOCATION:' . self::escape_text( trim( $loc ) );
			}
			if ( '' !== $link ) {
				$lines[] = 'URL:' . $link;
			}

			$lines[] = 'STATUS:CONFIRMED';
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		$folded = array_map( array( self::class, 'fold_line' ), $lines );
		return implode( "\r\n", $folded ) . "\r\n";
	}

	/**
	 * Escape text per RFC 5545 Section 3.3.11.
	 */
	public static function escape_text( string $text ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\;', '\,', '\n' ), $text );
		return $text;
	}

	/**
	 * Fold content lines to <= 75 octets per RFC 5545 Section 3.1.
	 */
	public static function fold_line( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out   = '';
		$chunk = '';
		$limit = 75;
		$chars = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return $line;
		}
		foreach ( $chars as $ch ) {
			if ( strlen( $chunk ) + strlen( $ch ) > $limit ) {
				$out  .= ( '' === $out ? '' : "\r\n " ) . $chunk;
				$chunk = $ch;
				$limit = 74;
			} else {
				$chunk .= $ch;
			}
		}
		if ( '' !== $chunk ) {
			$out .= ( '' === $out ? '' : "\r\n " ) . $chunk;
		}
		return $out;
	}
}

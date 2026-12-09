<?php
/**
 * Google Calendar & iCal subscription link builders.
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

final class GoogleCalendarLinks {

	/**
	 * Build the live .ics feed URL for the whole calendar or a specific category.
	 */
	public static function feed_url( string $category = '', array $extra_args = array() ): string {
		$has_pretty = '' !== (string) get_option( 'permalink_structure', '' );
		$base       = $has_pretty
			? home_url( '/kmbk-events.ics' )
			: add_query_arg( 'kmbk_events_ics', '1', home_url( '/' ) );

		$args = $extra_args;
		if ( '' !== $category ) {
			$args['category'] = sanitize_title( $category );
		}

		return ! empty( $args ) ? add_query_arg( $args, $base ) : $base;
	}

	/**
	 * Convert a feed URL to webcal:// for one-click Apple Calendar / Outlook subscriptions.
	 */
	public static function webcal_url( string $category = '', array $extra_args = array() ): string {
		$http_url = self::feed_url( $category, $extra_args );
		return (string) preg_replace( '#^https?://#i', 'webcal://', $http_url );
	}

	/**
	 * Build a "Subscribe in Google Calendar" URL for a live .ics feed.
	 */
	public static function google_subscribe_url( string $category = '', array $extra_args = array() ): string {
		return 'https://calendar.google.com/calendar/r?cid=' . rawurlencode( self::webcal_url( $category, $extra_args ) );
	}

	/**
	 * Build a single-event .ics download URL.
	 */
	public static function event_ics_url( int $event_id ): string {
		return self::feed_url( '', array( 'event_id' => $event_id ) );
	}

	/**
	 * Build an "Add to Google Calendar" URL for a specific event occurrence.
	 */
	public static function event_google_url(
		int $event_id,
		string $start_utc = '',
		string $end_utc = '',
		?bool $all_day = null,
		string $timezone = ''
	): string {
		$post = get_post( $event_id );
		if ( ! $post ) {
			return '';
		}

		$all_day_flag = null !== $all_day ? $all_day : ! empty( get_post_meta( $event_id, EventPostType::META_ALL_DAY, true ) );
		$tz_str       = '' !== $timezone ? $timezone : (string) get_post_meta( $event_id, EventPostType::META_TIMEZONE, true );
		$tz           = RecurrenceEngine::resolve_timezone( $tz_str );

		if ( '' === $start_utc ) {
			$start_utc = (string) get_post_meta( $event_id, EventPostType::META_START_UTC, true );
		}
		if ( '' === $end_utc ) {
			$end_utc = (string) get_post_meta( $event_id, EventPostType::META_END_UTC, true );
		}

		try {
			$utc      = new \DateTimeZone( 'UTC' );
			$start_dt = new \DateTimeImmutable( $start_utc, $utc );
			$end_dt   = new \DateTimeImmutable( '' !== $end_utc ? $end_utc : $start_utc, $utc );
		} catch ( \Exception $e ) {
			return '';
		}

		if ( $all_day_flag ) {
			$s_local = $start_dt->setTimezone( $tz );
			$e_local = $end_dt->setTimezone( $tz )->modify( '+1 day' );
			$dates   = $s_local->format( 'Ymd' ) . '/' . $e_local->format( 'Ymd' );
		} else {
			$dates = $start_dt->format( 'Ymd\THis\Z' ) . '/' . $end_dt->format( 'Ymd\THis\Z' );
		}

		$location = (string) get_post_meta( $event_id, EventPostType::META_LOCATION, true );
		$details  = wp_strip_all_tags( (string) ( $post->post_excerpt ?: wp_trim_words( $post->post_content, 40 ) ) );
		$details  = trim( $details . "\n\n" . get_permalink( $event_id ) );

		$params = array(
			'action'   => 'TEMPLATE',
			'text'     => html_entity_decode( get_the_title( $event_id ), ENT_QUOTES, 'UTF-8' ),
			'dates'    => $dates,
			'ctz'      => $tz->getName(),
			'details'  => $details,
			'location' => $location,
		);

		$rec_raw = get_post_meta( $event_id, EventPostType::META_RECURRENCE, true );
		$rule    = is_array( $rec_raw ) ? $rec_raw : ( is_string( $rec_raw ) && '' !== $rec_raw ? ( json_decode( $rec_raw, true ) ?: array() ) : array() );
		$rrule   = RecurrenceEngine::to_rrule_string( $rule );
		if ( '' !== $rrule ) {
			$params['recur'] = 'RRULE:' . $rrule;
		}

		return add_query_arg( array_map( 'rawurlencode', $params ), 'https://calendar.google.com/calendar/render' );
	}
}

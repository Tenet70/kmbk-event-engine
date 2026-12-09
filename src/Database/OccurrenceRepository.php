<?php
/**
 * Repository for materialized event occurrences in wp_kmbkee_occurrences.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Database;

use KMBKEventEngine\Calendar\RecurrenceEngine;
use KMBKEventEngine\Plugin;
use KMBKEventEngine\PostTypes\EventPostType;
use KMBKEventEngine\Sync\GoogleCalendarLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OccurrenceRepository {

	/**
	 * Rebuild materialized occurrences for a single event post.
	 */
	public function rebuild_for_event( int $event_id ): int {
		global $wpdb;
		$table = Schema::occurrences_table();

		$post = get_post( $event_id );
		if ( ! $post || EventPostType::POST_TYPE !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			$this->delete_for_event( $event_id );
			return 0;
		}

		$start_local = (string) get_post_meta( $event_id, EventPostType::META_START_LOCAL, true );
		$end_local   = (string) get_post_meta( $event_id, EventPostType::META_END_LOCAL, true );
		if ( '' === $start_local ) {
			$this->delete_for_event( $event_id );
			return 0;
		}
		if ( '' === $end_local ) {
			$end_local = $start_local;
		}

		$tz_str  = (string) get_post_meta( $event_id, EventPostType::META_TIMEZONE, true );
		$all_day = ! empty( get_post_meta( $event_id, EventPostType::META_ALL_DAY, true ) );
		$rec_raw = get_post_meta( $event_id, EventPostType::META_RECURRENCE, true );
		$rule    = is_array( $rec_raw ) ? $rec_raw : ( is_string( $rec_raw ) && '' !== $rec_raw ? ( json_decode( $rec_raw, true ) ?: array() ) : array() );

		$settings       = Plugin::instance()->get_settings();
		$horizon_months = max( 6, min( 60, (int) ( $settings['recurrence_horizon_months'] ?? 24 ) ) );
		$horizon_utc    = new \DateTimeImmutable( '+' . $horizon_months . ' months', new \DateTimeZone( 'UTC' ) );

		$rows = RecurrenceEngine::expand( $start_local, $end_local, $tz_str, $all_day, $rule, $horizon_utc );

		/**
		 * Filter expanded occurrence rows before persisting to wp_kmbkee_occurrences.
		 *
		 * @param array<int, array<string, mixed>> $rows     Occurrence rows.
		 * @param int                              $event_id Event post ID.
		 */
		$rows = (array) apply_filters( 'kmbk_event_engine_expanded_occurrences', $rows, $event_id );

		$this->delete_for_event( $event_id );

		foreach ( $rows as $row ) {
			$wpdb->insert(
				$table,
				array(
					'event_id'         => $event_id,
					'start_utc'        => (string) $row['start_utc'],
					'end_utc'          => (string) $row['end_utc'],
					'start_local'      => (string) $row['start_local'],
					'end_local'        => (string) $row['end_local'],
					'all_day'          => ! empty( $row['all_day'] ) ? 1 : 0,
					'timezone'         => (string) $row['timezone'],
					'is_recurring'     => ! empty( $row['is_recurring'] ) ? 1 : 0,
					'occurrence_index' => (int) ( $row['occurrence_index'] ?? 0 ),
				),
				array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d' )
			);
		}

		// Sync primary UTC meta columns for convenience in WP_Query / REST.
		if ( ! empty( $rows ) ) {
			update_post_meta( $event_id, EventPostType::META_START_UTC, (string) $rows[0]['start_utc'] );
			update_post_meta( $event_id, EventPostType::META_END_UTC, (string) $rows[0]['end_utc'] );
		}

		do_action( 'kmbk_event_engine_occurrences_rebuilt', $event_id, count( $rows ) );

		return count( $rows );
	}

	public function delete_for_event( int $event_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::occurrences_table(), array( 'event_id' => $event_id ), array( '%d' ) );
	}

	/**
	 * Refresh horizon for all published recurring events (daily cron).
	 */
	public function refresh_recurring_horizons(): void {
		$ids = get_posts(
			array(
				'post_type'      => EventPostType::POST_TYPE,
				'post_status'    => array( 'publish', 'private' ),
				'posts_per_page' => 250,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => EventPostType::META_RECURRENCE,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			$this->rebuild_for_event( (int) $id );
		}
	}

	/**
	 * Query occurrences overlapping [start_utc, end_utc] with optional category/search filters.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<int, array<string, mixed>>
	 */
	public function query_range( array $args ): array {
		global $wpdb;

		$table      = Schema::occurrences_table();
		$posts_tbl  = $wpdb->posts;
		$start_utc  = (string) ( $args['start_utc'] ?? gmdate( 'Y-m-d 00:00:00' ) );
		$end_utc    = (string) ( $args['end_utc'] ?? gmdate( 'Y-m-d 23:59:59', strtotime( '+3 months' ) ) );
		$category   = sanitize_title( (string) ( $args['category'] ?? '' ) );
		$search     = sanitize_text_field( (string) ( $args['search'] ?? '' ) );
		$limit      = max( 1, min( 500, (int) ( $args['limit'] ?? 200 ) ) );
		$statuses   = ! empty( $args['include_private'] ) ? array( 'publish', 'private' ) : array( 'publish' );

		$joins  = array( "INNER JOIN {$posts_tbl} p ON p.ID = o.event_id" );
		$where  = array(
			"p.post_type = %s",
			'o.end_utc >= %s',
			'o.start_utc <= %s',
		);
		$params = array( EventPostType::POST_TYPE, $start_utc, $end_utc );

		$status_placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$where[]             = "p.post_status IN ({$status_placeholders})";
		foreach ( $statuses as $st ) {
			$params[] = $st;
		}

		if ( '' !== $category ) {
			$joins[]  = "INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID";
			$joins[]  = "INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s";
			$joins[]  = "INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = %s";
			$params[] = EventPostType::TAXONOMY;
			$params[] = $category;
		}

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(p.post_title LIKE %s OR p.post_excerpt LIKE %s OR p.post_content LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$join_sql  = implode( ' ', $joins );
		$where_sql = implode( ' AND ', $where );
		$params[]  = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT o.*, p.post_title, p.post_excerpt, p.post_name, p.post_status
			 FROM {$table} o
			 {$join_sql}
			 WHERE {$where_sql}
			 ORDER BY o.start_utc ASC, o.id ASC
			 LIMIT %d",
			$params
		);
		// phpcs:enable

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}

		return $this->hydrate_occurrences( $rows );
	}

	/**
	 * Hydrate raw occurrence rows with permalink, categories, location, recurrence summary & sync links.
	 *
	 * @param array<int, array<string, mixed>> $rows Raw DB rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function hydrate_occurrences( array $rows ): array {
		$event_ids = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['event_id'], $rows ) ) );
		if ( ! empty( $event_ids ) ) {
			update_meta_cache( 'post', $event_ids );
			update_object_term_cache( $event_ids, EventPostType::POST_TYPE );
		}

		$settings      = Plugin::instance()->get_settings();
		$default_color = (string) ( $settings['accent_color'] ?? '#2563eb' );
		$hydrated      = array();

		foreach ( $rows as $row ) {
			$eid      = (int) $row['event_id'];
			$terms    = get_the_terms( $eid, EventPostType::TAXONOMY );
			$cats     = array();
			$color    = $default_color;

			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$c = (string) get_term_meta( $term->term_id, '_kmbkee_cat_color', true );
					if ( '' !== $c && $color === $default_color ) {
						$color = $c;
					}
					$cats[] = array(
						'id'    => (int) $term->term_id,
						'slug'  => $term->slug,
						'name'  => $term->name,
						'color' => '' !== $c ? $c : $default_color,
					);
				}
			}

			$location = (string) get_post_meta( $eid, EventPostType::META_LOCATION, true );
			$url      = (string) get_post_meta( $eid, EventPostType::META_URL, true );
			$rec_raw  = get_post_meta( $eid, EventPostType::META_RECURRENCE, true );
			$rule     = is_array( $rec_raw ) ? $rec_raw : ( is_string( $rec_raw ) && '' !== $rec_raw ? ( json_decode( $rec_raw, true ) ?: array() ) : array() );

			$start_utc_iso = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( (string) $row['start_utc'] . ' UTC' ) ?: time() );
			$end_utc_iso   = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( (string) $row['end_utc'] . ' UTC' ) ?: time() );

			$item = array(
				'occurrence_id'      => (int) $row['id'],
				'event_id'           => $eid,
				'title'              => html_entity_decode( (string) $row['post_title'], ENT_QUOTES, 'UTF-8' ),
				'excerpt'            => wp_strip_all_tags( (string) $row['post_excerpt'] ),
				'permalink'          => (string) get_permalink( $eid ),
				'start_utc'          => $start_utc_iso,
				'end_utc'            => $end_utc_iso,
				'start_local'        => (string) $row['start_local'],
				'end_local'          => (string) $row['end_local'],
				'all_day'            => ! empty( $row['all_day'] ),
				'timezone'           => (string) $row['timezone'],
				'is_recurring'       => ! empty( $row['is_recurring'] ),
				'recurrence_summary' => RecurrenceEngine::human_summary( $rule ),
				'location'           => $location,
				'event_url'          => $url,
				'color'              => $color,
				'categories'         => $cats,
				'google_url'         => GoogleCalendarLinks::event_google_url( $eid, (string) $row['start_utc'], (string) $row['end_utc'], ! empty( $row['all_day'] ), (string) $row['timezone'] ),
				'ics_url'            => GoogleCalendarLinks::event_ics_url( $eid ),
			);

			$hydrated[] = (array) apply_filters( 'kmbk_event_engine_hydrated_occurrence', $item, $row );
		}

		return $hydrated;
	}
}

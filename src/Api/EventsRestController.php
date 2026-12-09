<?php
/**
 * Public REST API for fast frontend calendar queries.
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Api;

use KMBKEventEngine\Database\OccurrenceRepository;
use KMBKEventEngine\PostTypes\EventPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EventsRestController {

	public const NAMESPACE = 'kmbk-event-engine/v1';

	private OccurrenceRepository $occurrences;

	public function __construct( OccurrenceRepository $occurrences ) {
		$this->occurrences = $occurrences;
	}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/events',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_events' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'start'    => array( 'type' => 'string', 'required' => false ),
					'end'      => array( 'type' => 'string', 'required' => false ),
					'category' => array( 'type' => 'string', 'required' => false ),
					'search'   => array( 'type' => 'string', 'required' => false ),
					'limit'    => array( 'type' => 'integer', 'default' => 250 ),
				),
			)
		);
	}

	public function get_events( \WP_REST_Request $request ): \WP_REST_Response {
		$start_in = sanitize_text_field( (string) $request->get_param( 'start' ) );
		$end_in   = sanitize_text_field( (string) $request->get_param( 'end' ) );
		$category = sanitize_title( (string) $request->get_param( 'category' ) );
		$search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$limit    = max( 1, min( 500, (int) $request->get_param( 'limit' ) ) );

		$start_ts = '' !== $start_in ? strtotime( $start_in ) : strtotime( gmdate( 'Y-m-01 00:00:00' ) . ' -7 days' );
		$end_ts   = '' !== $end_in ? strtotime( $end_in ) : strtotime( gmdate( 'Y-m-t 23:59:59' ) . ' +7 days' );

		if ( ! $start_ts ) {
			$start_ts = time();
		}
		if ( ! $end_ts || $end_ts < $start_ts ) {
			$end_ts = $start_ts + ( 45 * DAY_IN_SECONDS );
		}

		// Clamp query span to max 400 days to prevent unbounded queries.
		if ( ( $end_ts - $start_ts ) > 400 * DAY_IN_SECONDS ) {
			$end_ts = $start_ts + ( 400 * DAY_IN_SECONDS );
		}

		$args = array(
			'start_utc' => gmdate( 'Y-m-d H:i:s', $start_ts ),
			'end_utc'   => gmdate( 'Y-m-d H:i:s', $end_ts ),
			'category'  => $category,
			'search'    => $search,
			'limit'     => $limit,
		);

		$events = $this->occurrences->query_range( $args );

		$terms      = get_terms(
			array(
				'taxonomy'   => EventPostType::TAXONOMY,
				'hide_empty' => true,
			)
		);
		$categories = array();
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[] = array(
					'slug'  => $term->slug,
					'name'  => $term->name,
					'color' => (string) ( get_term_meta( $term->term_id, '_kmbkee_cat_color', true ) ?: '#2563eb' ),
				);
			}
		}

		$payload = array(
			'events'        => $events,
			'categories'    => $categories,
			'site_timezone' => wp_timezone_string() ?: 'UTC',
		);

		$payload = (array) apply_filters( 'kmbk_event_engine_rest_events_response', $payload, $request );

		return new \WP_REST_Response( $payload, 200 );
	}
}

<?php
/**
 * DST-safe RFC 5545 recurrence engine (expansion, RRULE generation, parsing & summaries).
 *
 * @package KMBKEventEngine
 */

declare(strict_types=1);

namespace KMBKEventEngine\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RecurrenceEngine {

	public const MAX_OCCURRENCES = 500;

	private const WEEKDAY_MAP = array(
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
		'SU' => 7,
	);

	private const WEEKDAY_NAMES = array(
		'MO' => 'Monday',
		'TU' => 'Tuesday',
		'WE' => 'Wednesday',
		'TH' => 'Thursday',
		'FR' => 'Friday',
		'SA' => 'Saturday',
		'SU' => 'Sunday',
	);

	/**
	 * Safely resolve an IANA timezone string, falling back to WordPress timezone then UTC.
	 */
	public static function resolve_timezone( string $tz_string ): \DateTimeZone {
		$tz_string = trim( $tz_string );
		if ( '' !== $tz_string ) {
			try {
				return new \DateTimeZone( $tz_string );
			} catch ( \Exception $e ) {
				// Fall through to site timezone.
			}
		}
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}
		return new \DateTimeZone( 'UTC' );
	}

	/**
	 * Normalize a recurrence config array into canonical fields.
	 *
	 * @param array<string, mixed> $rule Raw recurrence array.
	 * @return array<string, mixed>
	 */
	public static function normalize_rule( array $rule ): array {
		$freq = strtoupper( trim( (string) ( $rule['freq'] ?? 'NONE' ) ) );
		if ( ! in_array( $freq, array( 'NONE', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			$freq = 'NONE';
		}

		$interval = max( 1, min( 99, (int) ( $rule['interval'] ?? 1 ) ) );

		$byday = array();
		if ( ! empty( $rule['byday'] ) && is_array( $rule['byday'] ) ) {
			foreach ( $rule['byday'] as $day ) {
				$d = strtoupper( trim( (string) $day ) );
				if ( isset( self::WEEKDAY_MAP[ $d ] ) && ! in_array( $d, $byday, true ) ) {
					$byday[] = $d;
				}
			}
		}

		$monthly_mode = (string) ( $rule['monthly_mode'] ?? 'day_of_month' );
		if ( ! in_array( $monthly_mode, array( 'day_of_month', 'nth_weekday' ), true ) ) {
			$monthly_mode = 'day_of_month';
		}

		$bysetpos = (int) ( $rule['bysetpos'] ?? 1 );
		if ( ! in_array( $bysetpos, array( 1, 2, 3, 4, -1 ), true ) ) {
			$bysetpos = 1;
		}

		$nth_weekday = strtoupper( trim( (string) ( $rule['nth_weekday'] ?? 'MO' ) ) );
		if ( ! isset( self::WEEKDAY_MAP[ $nth_weekday ] ) ) {
			$nth_weekday = 'MO';
		}

		$end_type = (string) ( $rule['end_type'] ?? 'never' );
		if ( ! in_array( $end_type, array( 'never', 'count', 'until' ), true ) ) {
			$end_type = 'never';
		}

		$count = max( 1, min( self::MAX_OCCURRENCES, (int) ( $rule['count'] ?? 10 ) ) );
		$until = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $rule['until'] ?? '' ) )
			? (string) $rule['until']
			: '';

		$exdates_raw = $rule['exdates'] ?? array();
		if ( is_string( $exdates_raw ) ) {
			$exdates_raw = preg_split( '/[\s,]+/', $exdates_raw ) ?: array();
		}
		$exdates = array();
		if ( is_array( $exdates_raw ) ) {
			foreach ( $exdates_raw as $ex ) {
				$ex = trim( (string) $ex );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ex ) && ! in_array( $ex, $exdates, true ) ) {
					$exdates[] = $ex;
				}
			}
		}
		sort( $exdates );

		return array(
			'freq'         => $freq,
			'interval'     => $interval,
			'byday'        => $byday,
			'monthly_mode' => $monthly_mode,
			'bysetpos'     => $bysetpos,
			'nth_weekday'  => $nth_weekday,
			'end_type'     => $end_type,
			'count'        => $count,
			'until'        => $until,
			'exdates'      => $exdates,
		);
	}

	/**
	 * Expand an event into concrete DST-safe occurrences up to a horizon date.
	 *
	 * @param string               $start_local   Start datetime in event timezone (`Y-m-d H:i:s`).
	 * @param string               $end_local     End datetime in event timezone (`Y-m-d H:i:s`).
	 * @param string               $timezone_str  IANA timezone name.
	 * @param bool                 $all_day       Whether the event is all-day.
	 * @param array<string, mixed> $rule          Recurrence config.
	 * @param \DateTimeImmutable   $horizon_utc   Maximum UTC timestamp for open-ended recurrences.
	 * @return array<int, array<string, mixed>>
	 */
	public static function expand(
		string $start_local,
		string $end_local,
		string $timezone_str,
		bool $all_day,
		array $rule,
		\DateTimeImmutable $horizon_utc
	): array {
		$tz  = self::resolve_timezone( $timezone_str );
		$utc = new \DateTimeZone( 'UTC' );

		try {
			$start_dt = new \DateTimeImmutable( $start_local, $tz );
			$end_dt   = new \DateTimeImmutable( $end_local, $tz );
		} catch ( \Exception $e ) {
			return array();
		}

		if ( $end_dt < $start_dt ) {
			$end_dt = $start_dt;
		}

		// Preserve wall-clock duration (seconds in UTC or days for all-day).
		$duration_sec = max( 0, $end_dt->getTimestamp() - $start_dt->getTimestamp() );
		$all_day_span = $all_day ? max( 0, (int) $start_dt->diff( $end_dt )->days ) : 0;

		$norm = self::normalize_rule( $rule );
		if ( 'NONE' === $norm['freq'] ) {
			return array(
				self::build_occurrence_row( $start_dt, $end_dt, $tz, $utc, $all_day, false, 0 ),
			);
		}

		$horizon_local = $horizon_utc->setTimezone( $tz );
		$until_local   = null;
		if ( 'until' === $norm['end_type'] && '' !== $norm['until'] ) {
			$until_local = new \DateTimeImmutable( $norm['until'] . ' 23:59:59', $tz );
		}

		$hard_end = $horizon_local;
		if ( null !== $until_local && $until_local < $hard_end ) {
			$hard_end = $until_local;
		}

		$max_count = 'count' === $norm['end_type']
			? min( self::MAX_OCCURRENCES, (int) $norm['count'] )
			: self::MAX_OCCURRENCES;

		$exdate_map = array_flip( $norm['exdates'] );
		$results    = array();
		$generated  = 0; // Counts non-excluded occurrences for COUNT limit.
		$occ_index  = 0;

		$time_part = $start_dt->format( 'H:i:s' );
		$interval  = (int) $norm['interval'];

		$emit = static function ( \DateTimeImmutable $cand_start ) use (
			&$results,
			&$generated,
			&$occ_index,
			$exdate_map,
			$all_day,
			$all_day_span,
			$duration_sec,
			$tz,
			$utc,
			$hard_end,
			$max_count
		): bool {
			if ( $cand_start > $hard_end || count( $results ) >= self::MAX_OCCURRENCES || $generated >= $max_count ) {
				return false;
			}

			++$generated;
			$date_key = $cand_start->format( 'Y-m-d' );
			if ( isset( $exdate_map[ $date_key ] ) ) {
				return $generated < $max_count;
			}

			if ( $all_day ) {
				$cand_end = $cand_start->modify( '+' . $all_day_span . ' days' )->setTime( 23, 59, 59 );
			} else {
				// Add exact wall-clock seconds via UTC timestamp delta so duration is consistent across DST.
				$cand_end = $cand_start->modify( '+' . $duration_sec . ' seconds' );
			}

			$results[] = self::build_occurrence_row( $cand_start, $cand_end, $tz, $utc, $all_day, true, $occ_index );
			++$occ_index;

			return $generated < $max_count;
		};

		$freq = $norm['freq'];

		if ( 'DAILY' === $freq ) {
			$cursor = $start_dt;
			$guard  = 0;
			while ( $cursor <= $hard_end && $guard < 2000 ) {
				++$guard;
				if ( ! $emit( $cursor ) ) {
					break;
				}
				$next_date = $cursor->modify( '+' . $interval . ' days' )->format( 'Y-m-d' );
				$cursor    = new \DateTimeImmutable( $next_date . ' ' . $time_part, $tz );
			}
		} elseif ( 'WEEKLY' === $freq ) {
			$days = $norm['byday'];
			if ( empty( $days ) ) {
				$iso_num = (int) $start_dt->format( 'N' );
				$flip    = array_flip( self::WEEKDAY_MAP );
				$days    = array( $flip[ $iso_num ] ?? 'MO' );
			}
			usort(
				$days,
				static function ( string $a, string $b ): int {
					return ( self::WEEKDAY_MAP[ $a ] ?? 0 ) <=> ( self::WEEKDAY_MAP[ $b ] ?? 0 );
				}
			);

			// Monday of start week.
			$start_iso  = (int) $start_dt->format( 'N' );
			$week_start = $start_dt->modify( '-' . ( $start_iso - 1 ) . ' days' )->setTime( 0, 0, 0 );
			$guard      = 0;

			while ( $week_start <= $hard_end && $guard < 1000 ) {
				++$guard;
				foreach ( $days as $code ) {
					$offset    = ( self::WEEKDAY_MAP[ $code ] ?? 1 ) - 1;
					$cand_date = $week_start->modify( '+' . $offset . ' days' )->format( 'Y-m-d' );
					$cand      = new \DateTimeImmutable( $cand_date . ' ' . $time_part, $tz );
					if ( $cand < $start_dt ) {
						continue;
					}
					if ( ! $emit( $cand ) ) {
						break 2;
					}
				}
				$week_start = $week_start->modify( '+' . $interval . ' weeks' );
			}
		} elseif ( 'MONTHLY' === $freq ) {
			$year      = (int) $start_dt->format( 'Y' );
			$month     = (int) $start_dt->format( 'n' );
			$orig_day  = (int) $start_dt->format( 'j' );
			$guard     = 0;

			while ( $guard < 600 ) {
				++$guard;
				$cand = null;
				if ( 'nth_weekday' === $norm['monthly_mode'] ) {
					$cand_date = self::resolve_nth_weekday( $year, $month, (int) $norm['bysetpos'], (string) $norm['nth_weekday'] );
					if ( null !== $cand_date ) {
						$cand = new \DateTimeImmutable( $cand_date . ' ' . $time_part, $tz );
					}
				} else {
					$days_in_month = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), $tz ) )->format( 't' );
					$target_day    = min( $orig_day, $days_in_month );
					$cand          = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d %s', $year, $month, $target_day, $time_part ), $tz );
				}

				if ( null !== $cand && $cand >= $start_dt ) {
					if ( ! $emit( $cand ) ) {
						break;
					}
				} elseif ( null !== $cand && $cand > $hard_end ) {
					break;
				}

				$month += $interval;
				while ( $month > 12 ) {
					$month -= 12;
					++$year;
				}
				if ( ( new \DateTimeImmutable( sprintf( '%04d-%02d-01 00:00:00', $year, $month ), $tz ) ) > $hard_end ) {
					break;
				}
			}
		} elseif ( 'YEARLY' === $freq ) {
			$year     = (int) $start_dt->format( 'Y' );
			$month    = (int) $start_dt->format( 'n' );
			$orig_day = (int) $start_dt->format( 'j' );
			$guard    = 0;

			while ( $guard < 100 ) {
				++$guard;
				$days_in_month = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), $tz ) )->format( 't' );
				$target_day    = min( $orig_day, $days_in_month );
				$cand          = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d %s', $year, $month, $target_day, $time_part ), $tz );

				if ( ! $emit( $cand ) ) {
					break;
				}
				$year += $interval;
			}
		}

		return $results;
	}

	/**
	 * Build an RFC 5545 RRULE string (without the "RRULE:" prefix) from normalized recurrence config.
	 *
	 * @param array<string, mixed> $rule Recurrence array.
	 */
	public static function to_rrule_string( array $rule ): string {
		$norm = self::normalize_rule( $rule );
		if ( 'NONE' === $norm['freq'] ) {
			return '';
		}

		$parts = array( 'FREQ=' . $norm['freq'] );
		if ( (int) $norm['interval'] > 1 ) {
			$parts[] = 'INTERVAL=' . (int) $norm['interval'];
		}

		if ( 'WEEKLY' === $norm['freq'] && ! empty( $norm['byday'] ) ) {
			$parts[] = 'BYDAY=' . implode( ',', $norm['byday'] );
		}

		if ( 'MONTHLY' === $norm['freq'] && 'nth_weekday' === $norm['monthly_mode'] ) {
			$parts[] = 'BYDAY=' . (int) $norm['bysetpos'] . $norm['nth_weekday'];
		}

		if ( 'count' === $norm['end_type'] ) {
			$parts[] = 'COUNT=' . (int) $norm['count'];
		} elseif ( 'until' === $norm['end_type'] && '' !== $norm['until'] ) {
			$parts[] = 'UNTIL=' . str_replace( '-', '', $norm['until'] ) . 'T235959Z';
		}

		return implode( ';', $parts );
	}

	/**
	 * Parse an RFC 5545 RRULE string back into our normalized recurrence array.
	 *
	 * @return array<string, mixed>
	 */
	public static function parse_rrule_string( string $rrule, array $exdates = array() ): array {
		$rrule = trim( preg_replace( '/^RRULE:/i', '', trim( $rrule ) ) ?? '' );
		if ( '' === $rrule ) {
			return self::normalize_rule( array( 'freq' => 'NONE' ) );
		}

		$kv = array();
		foreach ( explode( ';', $rrule ) as $part ) {
			$pair = explode( '=', $part, 2 );
			if ( 2 === count( $pair ) ) {
				$kv[ strtoupper( trim( $pair[0] ) ) ] = strtoupper( trim( $pair[1] ) );
			}
		}

		$rule = array(
			'freq'     => $kv['FREQ'] ?? 'NONE',
			'interval' => isset( $kv['INTERVAL'] ) ? (int) $kv['INTERVAL'] : 1,
			'exdates'  => $exdates,
		);

		if ( isset( $kv['BYDAY'] ) ) {
			$tokens = explode( ',', $kv['BYDAY'] );
			if ( 'MONTHLY' === $rule['freq'] && 1 === count( $tokens ) && preg_match( '/^(-?\d)(MO|TU|WE|TH|FR|SA|SU)$/', $tokens[0], $m ) ) {
				$rule['monthly_mode'] = 'nth_weekday';
				$rule['bysetpos']     = (int) $m[1];
				$rule['nth_weekday']  = $m[2];
			} else {
				$rule['byday'] = array_map(
					static function ( string $tok ): string {
						return substr( $tok, -2 );
					},
					$tokens
				);
			}
		}

		if ( isset( $kv['BYSETPOS'], $kv['BYDAY'] ) && 'MONTHLY' === $rule['freq'] ) {
			$rule['monthly_mode'] = 'nth_weekday';
			$rule['bysetpos']     = (int) $kv['BYSETPOS'];
			$rule['nth_weekday']  = substr( explode( ',', $kv['BYDAY'] )[0], -2 );
		}

		if ( isset( $kv['COUNT'] ) ) {
			$rule['end_type'] = 'count';
			$rule['count']    = (int) $kv['COUNT'];
		} elseif ( isset( $kv['UNTIL'] ) && preg_match( '/^(\d{4})(\d{2})(\d{2})/', $kv['UNTIL'], $um ) ) {
			$rule['end_type'] = 'until';
			$rule['until']    = "{$um[1]}-{$um[2]}-{$um[3]}";
		}

		return self::normalize_rule( $rule );
	}

	/**
	 * Produce a concise human-readable recurrence summary.
	 *
	 * @param array<string, mixed> $rule Recurrence config.
	 */
	public static function human_summary( array $rule ): string {
		$norm = self::normalize_rule( $rule );
		if ( 'NONE' === $norm['freq'] ) {
			return '';
		}

		$interval = (int) $norm['interval'];
		$base     = '';

		switch ( $norm['freq'] ) {
			case 'DAILY':
				$base = 1 === $interval ? 'Daily' : "Every {$interval} days";
				break;
			case 'WEEKLY':
				$prefix = 1 === $interval ? 'Weekly' : "Every {$interval} weeks";
				if ( ! empty( $norm['byday'] ) ) {
					$names = array_map(
						static function ( string $c ): string {
							return substr( self::WEEKDAY_NAMES[ $c ] ?? $c, 0, 3 );
						},
						$norm['byday']
					);
					$base  = $prefix . ' on ' . implode( ', ', $names );
				} else {
					$base = $prefix;
				}
				break;
			case 'MONTHLY':
				$prefix = 1 === $interval ? 'Monthly' : "Every {$interval} months";
				if ( 'nth_weekday' === $norm['monthly_mode'] ) {
					$ord_map = array(
						1  => '1st',
						2  => '2nd',
						3  => '3rd',
						4  => '4th',
						-1 => 'last',
					);
					$ord     = $ord_map[ (int) $norm['bysetpos'] ] ?? '1st';
					$day     = self::WEEKDAY_NAMES[ $norm['nth_weekday'] ] ?? $norm['nth_weekday'];
					$base    = "{$prefix} on the {$ord} {$day}";
				} else {
					$base = $prefix;
				}
				break;
			case 'YEARLY':
				$base = 1 === $interval ? 'Yearly' : "Every {$interval} years";
				break;
		}

		if ( 'count' === $norm['end_type'] ) {
			$base .= sprintf( ', %d times', (int) $norm['count'] );
		} elseif ( 'until' === $norm['end_type'] && '' !== $norm['until'] ) {
			$base .= sprintf( ', until %s', $norm['until'] );
		}

		return $base;
	}

	private static function resolve_nth_weekday( int $year, int $month, int $pos, string $weekday_code ): ?string {
		$target_iso = self::WEEKDAY_MAP[ $weekday_code ] ?? 1;
		$first      = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
		$days_total = (int) $first->format( 't' );

		if ( -1 === $pos ) {
			for ( $d = $days_total; $d >= 1; $d-- ) {
				$dt = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $d ), new \DateTimeZone( 'UTC' ) );
				if ( (int) $dt->format( 'N' ) === $target_iso ) {
					return $dt->format( 'Y-m-d' );
				}
			}
			return null;
		}

		$found = 0;
		for ( $d = 1; $d <= $days_total; $d++ ) {
			$dt = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $d ), new \DateTimeZone( 'UTC' ) );
			if ( (int) $dt->format( 'N' ) === $target_iso ) {
				++$found;
				if ( $found === $pos ) {
					return $dt->format( 'Y-m-d' );
				}
			}
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function build_occurrence_row(
		\DateTimeImmutable $start_dt,
		\DateTimeImmutable $end_dt,
		\DateTimeZone $tz,
		\DateTimeZone $utc,
		bool $all_day,
		bool $is_recurring,
		int $index
	): array {
		return array(
			'start_utc'        => $start_dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'end_utc'          => $end_dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'start_local'      => $start_dt->format( 'Y-m-d H:i:s' ),
			'end_local'        => $end_dt->format( 'Y-m-d H:i:s' ),
			'all_day'          => $all_day ? 1 : 0,
			'timezone'         => $tz->getName(),
			'is_recurring'     => $is_recurring ? 1 : 0,
			'occurrence_index' => $index,
		);
	}
}

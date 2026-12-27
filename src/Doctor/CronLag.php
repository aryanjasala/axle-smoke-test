<?php
/**
 * How late WP-Cron runs events.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

use AryanX\Axle\SmokeTest\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Measures cron lag without a table. On every WP-Cron request, the events
 * that were already due are compared with the time now, and the lag is added
 * to an hour bucket in one option. Nothing is written on front-end requests.
 */
final class CronLag implements Service {

	public const OPTION = 'axle_smoke_test_doctor_cron_lag';

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'wp_loaded', array( $this, 'observe' ), 99 );
	}

	/**
	 * Records the lag of the events due now, on a WP-Cron request only.
	 */
	public function observe(): void {
		if ( ! function_exists( 'wp_doing_cron' ) || ! wp_doing_cron() || ! function_exists( '_get_cron_array' ) ) {
			return;
		}

		$this->record( (array) _get_cron_array(), time() );
	}

	/**
	 * Adds the lag of the due events in a cron array to the current hour.
	 *
	 * @param array $crons Cron array: timestamp => hook => key => event.
	 * @param int   $now   The time now.
	 * @return bool Whether something was stored.
	 */
	public function record( array $crons, int $now ): bool {
		$due  = array();
		$late = 0;
		$sum  = 0;
		$max  = 0;
		$over = self::threshold();
		foreach ( $crons as $timestamp => $by_hook ) {
			if ( (int) $timestamp > $now ) {
				break;
			}
			$lag = max( 0, $now - (int) $timestamp );
			foreach ( (array) $by_hook as $hook => $by_args ) {
				$count = count( (array) $by_args );
				$sum  += $lag * $count;
				if ( $lag >= $over ) {
					$late += $count;
				}
				$max = max( $max, $lag );
				if ( ! isset( $due[ $hook ] ) ) {
					$due[ $hook ] = array(
						'n'   => 0,
						'max' => 0,
					);
				}
				$due[ $hook ]['n']  += $count;
				$due[ $hook ]['max'] = max( $due[ $hook ]['max'], $lag );
			}
		}

		$data   = self::data();
		$events = array_sum( array_column( $due, 'n' ) );
		if ( 0 === $events ) {
			// Nothing was due: only note that cron ran, and not on every request.
			if ( $now - (int) $data['last'] < 15 * MINUTE_IN_SECONDS ) {
				return false;
			}
			$data['last'] = $now;
			Store::set( self::OPTION, $data );

			return true;
		}

		$hour   = $now - ( $now % HOUR_IN_SECONDS );
		$bucket = $data['buckets'][ $hour ] ?? array(
			'runs'   => 0,
			'events' => 0,
			'sum'    => 0,
			'max'    => 0,
			'late'   => 0,
			'hooks'  => array(),
		);

		++$bucket['runs'];
		$bucket['events'] += $events;
		$bucket['sum']    += $sum;
		$bucket['max']     = max( (int) $bucket['max'], $max );
		$bucket['late']   += $late;
		foreach ( $due as $hook => $row ) {
			$hook = (string) $hook;
			if ( ! isset( $bucket['hooks'][ $hook ] ) ) {
				$bucket['hooks'][ $hook ] = array(
					'n'   => 0,
					'max' => 0,
				);
			}
			$bucket['hooks'][ $hook ]['n']  += $row['n'];
			$bucket['hooks'][ $hook ]['max'] = max( $bucket['hooks'][ $hook ]['max'], $row['max'] );
		}
		uasort(
			$bucket['hooks'],
			static function ( $a, $b ) {
				return $b['max'] <=> $a['max'];
			}
		);
		$bucket['hooks'] = array_slice( $bucket['hooks'], 0, self::hooks_per_hour(), true );

		$data['last']             = $now;
		$data['buckets'][ $hour ] = $bucket;
		ksort( $data['buckets'] );
		$oldest          = $hour - self::keep_hours() * HOUR_IN_SECONDS;
		$data['buckets'] = array_filter(
			$data['buckets'],
			static function ( $start ) use ( $oldest ) {
				return (int) $start >= $oldest;
			},
			ARRAY_FILTER_USE_KEY
		);
		Store::set( self::OPTION, $data );

		/**
		 * Fires after the lag of a cron run was added to its hour.
		 *
		 * @param int   $hour   Start of the hour bucket, as a timestamp.
		 * @param array $bucket runs, events, sum (seconds), max, late, hooks.
		 */
		do_action( 'axle_smoke_test_doctor_cron_lag_recorded', $hour, $bucket );

		return true;
	}

	/**
	 * The stored data with every key present.
	 *
	 * @return array{last: int, buckets: array<int, array>}
	 */
	public static function data(): array {
		$data = Store::get( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();

		return array(
			'last'    => (int) ( $data['last'] ?? 0 ),
			'buckets' => isset( $data['buckets'] ) && is_array( $data['buckets'] ) ? $data['buckets'] : array(),
		);
	}

	/**
	 * What happened over the last hours.
	 *
	 * @param int      $hours Hours to look back.
	 * @param int|null $now   The time now.
	 * @return array{hours: int, events: int, average: int, max: int, late: int, runs: int, last: int, hooks: array[]} Seconds for average and max. hooks: hook, events, max.
	 */
	public static function summary( int $hours = 24, ?int $now = null ): array {
		$now    = $now ?? time();
		$data   = self::data();
		$since  = $now - max( 1, $hours ) * HOUR_IN_SECONDS;
		$events = 0;
		$sum    = 0;
		$max    = 0;
		$late   = 0;
		$runs   = 0;
		$hooks  = array();
		foreach ( $data['buckets'] as $hour => $bucket ) {
			if ( (int) $hour + HOUR_IN_SECONDS <= $since ) {
				continue;
			}
			$events += (int) $bucket['events'];
			$sum    += (int) $bucket['sum'];
			$max     = max( $max, (int) $bucket['max'] );
			$late   += (int) $bucket['late'];
			$runs   += (int) $bucket['runs'];
			foreach ( (array) $bucket['hooks'] as $hook => $row ) {
				$hook = (string) $hook;
				if ( ! isset( $hooks[ $hook ] ) ) {
					$hooks[ $hook ] = array(
						'hook'   => $hook,
						'events' => 0,
						'max'    => 0,
					);
				}
				$hooks[ $hook ]['events'] += (int) $row['n'];
				$hooks[ $hook ]['max']     = max( $hooks[ $hook ]['max'], (int) $row['max'] );
			}
		}
		usort(
			$hooks,
			static function ( $a, $b ) {
				return $b['max'] <=> $a['max'];
			}
		);

		return array(
			'hours'   => $hours,
			'events'  => $events,
			'average' => $events > 0 ? (int) round( $sum / $events ) : 0,
			'max'     => $max,
			'late'    => $late,
			'runs'    => $runs,
			'last'    => $data['last'],
			'hooks'   => array_slice( $hooks, 0, 5 ),
		);
	}

	/**
	 * A sentence for the report.
	 *
	 * @param array $summary From summary().
	 * @return string
	 */
	public static function describe( array $summary ): string {
		if ( empty( $summary['events'] ) ) {
			return __( 'No scheduled event was waiting when WP-Cron ran.', 'axle-smoke-test' );
		}
		$minutes = max( 0, (int) round( (int) $summary['average'] / MINUTE_IN_SECONDS ) );
		if ( (int) $summary['late'] > 0 ) {
			return sprintf(
				/* translators: 1: minutes, 2: number of events, 3: threshold in minutes. */
				_n( 'WP-Cron ran events %1$d minutes late on average; %2$d event waited over %3$d minutes.', 'WP-Cron ran events %1$d minutes late on average; %2$d events waited over %3$d minutes.', (int) $summary['late'], 'axle-smoke-test' ),
				$minutes,
				(int) $summary['late'],
				(int) round( self::threshold() / MINUTE_IN_SECONDS )
			);
		}

		/* translators: %d: minutes. */
		return sprintf( __( 'WP-Cron ran events %d minutes late on average. None waited long.', 'axle-smoke-test' ), $minutes );
	}

	/**
	 * Seconds after which a waiting event counts as late.
	 *
	 * @return int
	 */
	public static function threshold(): int {
		/**
		 * Filters the seconds an event may wait before it counts as late in the lag report.
		 *
		 * @param int $seconds Default 3600. 60 to 86400.
		 */
		return max( 60, min( DAY_IN_SECONDS, (int) apply_filters( 'axle_smoke_test_doctor_cron_lag_threshold', HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Hours of buckets kept.
	 *
	 * @return int
	 */
	public static function keep_hours(): int {
		/**
		 * Filters how many hours of cron lag are kept.
		 *
		 * @param int $hours Default 168. 24 to 720.
		 */
		return max( 24, min( 720, (int) apply_filters( 'axle_smoke_test_doctor_cron_lag_hours_to_keep', 7 * DAY_IN_SECONDS / HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Hooks kept per hour, the latest ones first.
	 *
	 * @return int
	 */
	public static function hooks_per_hour(): int {
		/**
		 * Filters how many hooks each hour of cron lag names.
		 *
		 * @param int $count Default 10. 3 to 50.
		 */
		return max( 3, min( 50, (int) apply_filters( 'axle_smoke_test_doctor_cron_lag_hooks_per_hour', 10 ) ) );
	}

	/**
	 * Removes the data.
	 */
	public static function clear(): void {
		Store::delete( self::OPTION );
	}
}

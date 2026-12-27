<?php
/**
 * How late WP-Cron ran events lately.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\CronLag as Lag;
use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Cron lag over the last day, and a cron that has stopped.
 */
final class CronLag extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'cron_lag';
	}

	/**
	 * The group the check is listed under.
	 *
	 * @return string
	 */
	public function group(): string {
		return 'cron';
	}

	/**
	 * The check's name on the screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Cron lag', 'axle-smoke-test' );
	}

	/**
	 * Reads stored data, which is the same from WP-CLI.
	 *
	 * @return bool
	 */
	public function needs_web(): bool {
		return false;
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'A scheduled post, a backup or a cache purge that waits an hour for WP-Cron looks like a plugin bug. WP-Cron only runs when a visitor loads a page or a real cron job calls it, so a quiet site or a blocked loopback leaves events waiting.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result
	 */
	public function run( Context $context ): Result {
		$lag    = $context->arr( 'cron_lag' );
		$cron   = $context->arr( 'cron' );
		$now    = (int) ( $context->get( 'now' ) ?? time() );
		$oldest = (int) ( $cron['oldest_due'] ?? 0 );

		if ( empty( $lag['runs'] ) && empty( $lag['last'] ) ) {
			$fields = array(
				'value'   => __( 'Measuring', 'axle-smoke-test' ),
				'details' => array( __( 'The lag is recorded each time WP-Cron runs. Check again after a day of traffic.', 'axle-smoke-test' ) ),
			);
			if ( $oldest > 0 && $now - $oldest > Lag::threshold() ) {
				/* translators: %d: minutes. */
				$fields['details'][] = sprintf( __( 'The oldest due event has waited %d minutes.', 'axle-smoke-test' ), (int) floor( ( $now - $oldest ) / MINUTE_IN_SECONDS ) );

				return $this->result( Result::RECOMMENDED, __( 'Events are waiting and cron has not been seen running', 'axle-smoke-test' ), $fields );
			}

			return $this->result( Result::INFO, __( 'No cron run measured yet', 'axle-smoke-test' ), $fields );
		}

		$details = array( Lag::describe( $lag ) );
		foreach ( (array) ( $lag['hooks'] ?? array() ) as $row ) {
			/* translators: 1: hook name, 2: number of runs, 3: minutes. */
			$details[] = sprintf( __( '%1$s: %2$d runs, longest wait %3$d minutes', 'axle-smoke-test' ), (string) $row['hook'], (int) $row['events'], (int) round( (int) $row['max'] / MINUTE_IN_SECONDS ) );
		}
		$stalled = $oldest > 0 && $now - $oldest > Lag::threshold() && $now - (int) ( $lag['last'] ?? 0 ) > Lag::threshold();
		if ( $stalled ) {
			/* translators: %d: minutes. */
			$details[] = sprintf( __( 'Cron has not run for %d minutes and events are due.', 'axle-smoke-test' ), (int) floor( ( $now - (int) $lag['last'] ) / MINUTE_IN_SECONDS ) );
		}

		$fields = array(
			/* translators: 1: minutes, 2: number of events. */
			'value'    => sprintf( __( '%1$d min average, %2$d events in %3$s', 'axle-smoke-test' ), (int) round( (int) $lag['average'] / MINUTE_IN_SECONDS ), (int) $lag['events'], sprintf( _n( '%d hour', '%d hours', (int) $lag['hours'], 'axle-smoke-test' ), (int) $lag['hours'] ) ),
			'expected' => __( 'Events run within a few minutes of their time', 'axle-smoke-test' ),
			'details'  => $details,
			'data'     => array(
				'average' => (int) $lag['average'],
				'max'     => (int) $lag['max'],
				'late'    => (int) $lag['late'],
				'events'  => (int) $lag['events'],
			),
		);

		if ( $stalled ) {
			return $this->result( Result::CRITICAL, __( 'WP-Cron has stopped running events', 'axle-smoke-test' ), $fields );
		}
		if ( (int) $lag['late'] > 0 || (int) $lag['average'] > $context->threshold( 'cron_late_minutes' ) * MINUTE_IN_SECONDS ) {
			return $this->result( Result::RECOMMENDED, __( 'Scheduled events wait too long', 'axle-smoke-test' ), $fields );
		}

		return $this->result( Result::GOOD, __( 'Scheduled events run on time', 'axle-smoke-test' ), $fields );
	}
}

<?php
/**
 * Tests for the cron lag report.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Checks\CronLag as CronLagCheck;
use AryanX\Axle\SmokeTest\Doctor\CronLag;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;

final class CronLagTest extends DoctorTestCase {

	private function crons( int $now ): array {
		return array(
			$now - 4 * HOUR_IN_SECONDS => array(
				'backup' => array( 'a' => array(), 'b' => array() ),
			),
			$now - 600                 => array(
				'publish_future_post' => array( 'x' => array() ),
			),
			$now + 500                 => array(
				'later' => array( 'y' => array() ),
			),
		);
	}

	public function test_it_records_lag_of_due_events_only(): void {
		$now = 1800000000;
		Actions\expectDone( 'axle_smoke_test_doctor_cron_lag_recorded' )->once();

		$this->assertTrue( ( new CronLag() )->record( $this->crons( $now ), $now ) );
		$summary = CronLag::summary( 24, $now );

		$this->assertSame( 3, $summary['events'] );
		$this->assertSame( 4 * HOUR_IN_SECONDS, $summary['max'] );
		$this->assertSame( 2, $summary['late'], 'Two backup events waited over an hour' );
		$this->assertSame( (int) round( ( 2 * 4 * HOUR_IN_SECONDS + 600 ) / 3 ), $summary['average'] );
		$this->assertSame( 'backup', $summary['hooks'][0]['hook'] );
		$this->assertSame( 2, $summary['hooks'][0]['events'] );
	}

	public function test_a_run_with_nothing_due_writes_rarely(): void {
		$now = 1800000000;
		$lag = new CronLag();

		$this->assertTrue( $lag->record( array(), $now ), 'First sighting is stored' );
		$this->assertFalse( $lag->record( array(), $now + 60 ), 'Not again within 15 minutes' );
		$this->assertTrue( $lag->record( array(), $now + 20 * MINUTE_IN_SECONDS ) );
		$this->assertSame( 0, CronLag::summary( 24, $now + 21 * MINUTE_IN_SECONDS )['events'] );
	}

	public function test_old_hours_are_dropped_and_the_window_is_respected(): void {
		$now = 1800000000;
		Filters\expectApplied( 'axle_smoke_test_doctor_cron_lag_hours_to_keep' )->andReturn( 24 );
		$lag = new CronLag();
		$lag->record( array( $now - 60 => array( 'old' => array( 'k' => array() ) ) ), $now );
		$later = $now + 30 * HOUR_IN_SECONDS;
		$lag->record( array( $later - 60 => array( 'new' => array( 'k' => array() ) ) ), $later );

		$this->assertCount( 1, CronLag::data()['buckets'] );
		$this->assertSame( 1, CronLag::summary( 1, $later )['events'] );
		$this->assertSame( 'new', CronLag::summary( 1, $later )['hooks'][0]['hook'] );
	}

	public function test_thresholds_are_clamped(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_cron_lag_threshold' )->once()->andReturn( 1 );
		$this->assertSame( 60, CronLag::threshold() );
	}

	public function test_hooks_per_hour_are_clamped_and_cap_the_stored_hooks(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_cron_lag_hooks_per_hour' )->andReturn( 1 );
		$this->assertSame( 3, CronLag::hooks_per_hour() );
	}

	public function test_the_sentence_names_minutes_and_late_events(): void {
		$text = CronLag::describe(
			array(
				'events'  => 10,
				'average' => 14 * 60,
				'late'    => 3,
			)
		);
		$this->assertSame( 'WP-Cron ran events 14 minutes late on average; 3 events waited over 60 minutes.', $text );
	}

	public function test_the_check_is_info_before_any_data_and_good_when_on_time(): void {
		$check = new CronLagCheck();
		$this->assertSame( 'info', $check->run( $this->context( array( 'cron_lag' => array(), 'cron' => array(), 'now' => 1 ) ) )->status );

		$good = $check->run( $this->context( array( 'cron_lag' => array( 'runs' => 3, 'last' => 1000, 'events' => 5, 'average' => 20, 'max' => 40, 'late' => 0, 'hours' => 24, 'hooks' => array() ), 'cron' => array(), 'now' => 1100 ) ) );
		$this->assertSame( 'good', $good->status );
	}

	public function test_the_check_catches_late_events_and_a_cron_that_stopped(): void {
		$check = new CronLagCheck();
		$base  = array( 'runs' => 3, 'last' => 1000, 'events' => 5, 'average' => 40 * 60, 'max' => 2 * 3600, 'late' => 2, 'hours' => 24, 'hooks' => array( array( 'hook' => 'backup', 'events' => 2, 'max' => 7200 ) ) );

		$late = $check->run( $this->context( array( 'cron_lag' => $base, 'cron' => array(), 'now' => 1100 ) ) );
		$this->assertSame( 'recommended', $late->status );
		$this->assertStringContainsString( 'backup', implode( ' ', $late->details ) );

		$stopped = $check->run( $this->context( array( 'cron_lag' => $base, 'cron' => array( 'oldest_due' => 1000 + 100 ), 'now' => 1100 + 3 * 3600 ) ) );
		$this->assertSame( 'critical', $stopped->status );
	}
}

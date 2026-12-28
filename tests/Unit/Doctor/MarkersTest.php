<?php
/**
 * Tests for server change markers and the careful cause sentence.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Alerts;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use AryanX\Axle\SmokeTest\Doctor\Timing\Markers;
use AryanX\Axle\SmokeTest\Doctor\Timing\Timings;
use AryanX\Axle\SmokeTest\Doctor\Timing\Updates;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class MarkersTest extends DoctorTestCase {

	private Markers $markers;

	protected function setUp(): void {
		parent::setUp();
		$settings      = new Settings();
		$this->markers = new Markers( new Updates( new Timings( $settings, new Alerts( $settings ) ) ) );
		Functions\when( 'wp_date' )->alias(
			static function ( $format, $time ) {
				return gmdate( $format, $time );
			}
		);
	}

	private function marks( string $php = '8.2.1', string $opcache = '100' ): array {
		return array(
			'php'          => $php,
			'server'       => 'nginx/1.24.0',
			'object_cache' => 'Redis 2.5',
			'opcache'      => $opcache,
		);
	}

	public function test_a_run_an_ability_asked_for_does_not_look_at_the_server(): void {
		$this->assertTrue( Markers::may_observe( 'web', array( 'source' => 'cron' ) ) );
		$this->assertTrue( Markers::may_observe( 'web', 'update' ) );
		$this->assertTrue( Markers::may_observe( 'web' ) );
		$this->assertFalse( Markers::may_observe( 'web', array( 'source' => 'ability' ) ) );
		$this->assertFalse( Markers::may_observe( 'cli', array( 'source' => 'cron' ) ) );
	}

	public function test_the_first_look_only_sets_the_baseline(): void {
		$this->assertSame( array(), $this->markers->compare( $this->marks(), 1000 ) );
		$this->assertSame( array(), Updates::all() );
	}

	public function test_a_php_bump_and_an_opcache_restart_are_logged(): void {
		$this->markers->compare( $this->marks(), 1800000000 );
		$events = $this->markers->compare( $this->marks( '8.3.0', '5000' ), 1800090000 );

		$this->assertSame( array( 'php', 'opcache' ), array_column( $events, 'type' ) );
		$all = Updates::all();
		$this->assertCount( 2, $all );
		$this->assertSame( 'PHP changed from 8.2.1 to 8.3.0', Updates::describe( $all[0] ) );
		$this->assertSame( 'OPcache restarted', Updates::describe( $all[1] ) );
		$this->assertSame( array(), $this->markers->compare( $this->marks( '8.3.0', '5000' ), 1800095000 ), 'No change, nothing logged' );
	}

	public function test_a_value_that_flaps_is_logged_once_an_hour(): void {
		$start = 1800000000;
		$this->markers->compare( $this->marks(), $start );
		$this->assertCount( 1, $this->markers->compare( $this->marks( '8.3.0' ), $start + 1000 ) );
		$this->assertCount( 0, $this->markers->compare( $this->marks( '8.2.1' ), $start + 1600 ) );
		$this->assertCount( 1, $this->markers->compare( $this->marks( '8.3.0' ), $start + 1000 + 3700 ) );
	}

	public function test_a_dropin_that_appears_reads_naturally(): void {
		$before                 = $this->marks();
		$before['object_cache'] = '';
		$this->markers->compare( $before, 1800000000 );
		$this->markers->compare( $this->marks(), 1800009000 );

		$this->assertSame( 'Object cache drop-in changed from nothing to Redis 2.5', Updates::describe( Updates::all()[0] ) );
	}

	public function test_the_cause_sentence_is_careful(): void {
		$this->assertSame( '', Timings::likely_cause( array() ) );

		$php = Timings::likely_cause( array( array( 'type' => 'plugin', 'name' => 'Elementor', 'from' => '1', 'to' => '2' ), array( 'type' => 'php', 'name' => 'PHP', 'from' => '8.2', 'to' => '8.3' ) ) );
		$this->assertStringContainsString( 'PHP changed from 8.2 to 8.3', $php );
		$this->assertStringContainsString( 'cannot prove it', $php );

		$one = Timings::likely_cause( array( array( 'type' => 'plugin', 'name' => 'Elementor', 'from' => '1', 'to' => '2' ) ) );
		$this->assertStringContainsString( 'The only change in this window is Elementor 1 to 2', $one );

		$many = Timings::likely_cause( array( array( 'type' => 'plugin', 'name' => 'A', 'from' => '1', 'to' => '2' ), array( 'type' => 'plugin', 'name' => 'B', 'from' => '1', 'to' => '2' ) ) );
		$this->assertStringContainsString( 'none can be named', $many );
	}

	public function test_the_cause_sentence_can_be_filtered(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_likely_cause' )->once()->andReturn( 'Custom words' );
		$this->assertSame( 'Custom words', Timings::likely_cause( array( array( 'type' => 'plugin', 'name' => 'A', 'from' => '1', 'to' => '2' ) ) ) );
	}

	public function test_the_watched_markers_can_be_filtered(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Filters\expectApplied( 'axle_smoke_test_doctor_markers' )->once()->andReturnUsing(
			static function ( $markers ) {
				unset( $markers['server'] );

				return $markers;
			}
		);

		$this->assertArrayNotHasKey( 'server', Markers::current() );
	}
}

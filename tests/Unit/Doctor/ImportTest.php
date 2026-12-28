<?php
/**
 * Tests for copying the data of Axle Runtime Doctor.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Import;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * @covers \AryanX\Axle\SmokeTest\Doctor\Import
 */
final class ImportTest extends DoctorTestCase {

	/** @var array<string, mixed> User meta of user 7. */
	private $meta = array();

	/** @var array Scheduled events, by time and hook. */
	private $cron = array();

	/** @var bool Whether more people than one batch hid something. */
	private $more_people = false;

	protected function setUp(): void {
		parent::setUp();
		$this->meta = array( 'axle_runtime_doctor_notice_dismissed' => 1700000000 );
		$this->cron = array();
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( '_get_cron_array' )->alias(
			function () {
				return $this->cron;
			}
		);
		Functions\when( 'get_users' )->alias(
			function ( $args ) {
				if ( ! empty( $args['offset'] ) ) {
					return $this->more_people ? array( '9' ) : array();
				}
				return isset( $this->meta[ $args['meta_key'] ] ) ? array( '7' ) : array();
			}
		);
		Functions\when( 'get_user_meta' )->alias(
			function ( $user, $key ) {
				return $this->meta[ $key ] ?? '';
			}
		);
		Functions\when( 'update_user_meta' )->alias(
			function ( $user, $key, $value ) {
				$this->meta[ $key ] = $value;
			}
		);
		$this->options = array(
			'axle_runtime_doctor_settings'    => array(
				'host'       => 'kinsta',
				'recipients' => 'server@example.com',
				'confirm'    => true,
			),
			'axle_runtime_doctor_snapshots'   => array( array( 'time' => 1 ) ),
			'axle_runtime_doctor_page_cache'  => array( 'time' => 2 ),
			'axle_runtime_doctor_timing_lock' => 3,
		);
	}

	public function test_it_copies_what_is_there_and_leaves_the_old_data(): void {
		$before = $this->options;
		Actions\expectDone( 'axle_smoke_test_doctor_imported' )->once()->with( array( 'settings', 'snapshots', 'page_cache', 'user_meta' ) );

		$this->assertSame( array( 'settings', 'snapshots', 'page_cache', 'user_meta' ), Import::run() );

		$settings = $this->options[ Settings::OPTION ];
		$this->assertSame( 'kinsta', $settings['host'] );
		$this->assertSame( 'server@example.com', $settings['recipients'] );
		$this->assertFalse( $settings['confirm'], 'It writes a must-use file, so it is a choice to make again.' );
		$this->assertSame( array( array( 'time' => 1 ) ), $this->options['axle_smoke_test_doctor_snapshots'] );
		$this->assertSame( array( 'time' => 2 ), $this->options['axle_smoke_test_doctor_page_cache'] );
		$this->assertArrayNotHasKey( 'axle_smoke_test_doctor_timing_lock', $this->options );
		$this->assertSame( 1700000000, $this->meta['axle_smoke_test_doctor_notice_dismissed'] );
		foreach ( $before as $name => $value ) {
			$this->assertSame( $value, $this->options[ $name ] );
		}
	}

	public function test_a_second_run_never_replaces_newer_data(): void {
		Import::run();
		$this->options['axle_smoke_test_doctor_snapshots'] = array( array( 'time' => 99 ) );

		$this->assertSame( array(), Import::run() );
		$this->assertSame( array( array( 'time' => 99 ) ), $this->options['axle_smoke_test_doctor_snapshots'] );
	}

	public function test_overwrite_copies_again(): void {
		Import::run();
		$this->options['axle_smoke_test_doctor_snapshots'] = array( array( 'time' => 99 ) );

		$this->assertContains( 'snapshots', Import::run( true ) );
		$this->assertSame( array( array( 'time' => 1 ) ), $this->options['axle_smoke_test_doctor_snapshots'] );
	}

	public function test_nothing_to_copy_is_quiet(): void {
		$this->options = array();
		$this->meta    = array();
		Actions\expectDone( 'axle_smoke_test_doctor_imported' )->never();

		$this->assertSame( array(), Import::run() );
		$this->assertSame( array(), $this->options );
	}

	public function test_it_names_what_the_copy_leaves_behind(): void {
		$this->cron = array( 1700000000 => array( 'axle_runtime_doctor_timing_run' => array( 'abc' => array() ) ) );
		$this->more_people = true;

		$this->assertSame( array( 'confirm', 'queued', 'people' ), Import::left_behind() );
	}

	public function test_it_replaces_the_empty_settings_the_sampler_creates(): void {
		$this->options[ Settings::OPTION ] = array();

		$this->assertContains( 'settings', Import::run() );
		$this->assertSame( 'kinsta', $this->options[ Settings::OPTION ]['host'] );
	}

	public function test_it_keeps_settings_that_were_saved_here(): void {
		$this->options[ Settings::OPTION ] = array( 'host' => 'wpengine' );

		$this->assertNotContains( 'settings', Import::run() );
		$this->assertSame( 'wpengine', $this->options[ Settings::OPTION ]['host'] );
	}

	public function test_it_leaves_nothing_behind_when_all_moves(): void {
		$this->options['axle_runtime_doctor_settings']['confirm'] = false;
		$this->cron = array( 1700000000 => array( 'other_hook' => array() ) );

		$this->assertSame( array(), Import::left_behind() );
	}
}

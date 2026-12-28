<?php
/**
 * Tests that sampling asks for the settings only on a request it may sample.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Sampler;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use Brain\Monkey\Functions;

/**
 * @covers \AryanX\Axle\SmokeTest\Doctor\Sampler
 */
final class SamplerReadsTest extends DoctorTestCase {

	/** @var int How often the settings option was read. */
	private $reads = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->reads = 0;
		Functions\when( 'get_site_option' )->alias(
			function ( $name, $default = false ) {
				++$this->reads;
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
	}

	public function test_an_admin_request_does_not_read_the_settings(): void {
		Functions\when( 'is_admin' )->justReturn( true );

		( new Sampler( new Settings() ) )->maybe_sample();

		$this->assertSame( 0, $this->reads );
	}

	public function test_an_ajax_request_does_not_read_the_settings(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( true );

		( new Sampler( new Settings() ) )->maybe_sample();

		$this->assertSame( 0, $this->reads );
	}

	public function test_a_front_end_request_reads_the_settings_and_can_be_skipped_by_them(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		$this->options[ Settings::OPTION ] = array( 'sampling' => false );

		( new Sampler( new Settings() ) )->maybe_sample();

		$this->assertSame( 1, $this->reads );
		$this->assertArrayNotHasKey( Sampler::OPTION, $this->options );
	}

	public function test_the_settings_option_is_created_once_and_loaded_with_every_request(): void {
		$added = array();
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( $name, $value, $deprecated, $autoload ) use ( &$added ) {
				$added[]                = array( $name, $value, $autoload );
				$this->options[ $name ] = $value;
				return true;
			}
		);

		$sampler = new Sampler( new Settings() );
		$sampler->keep_settings_loaded();
		$sampler->keep_settings_loaded();

		$this->assertSame( array( array( Settings::OPTION, array(), true ) ), $added );
	}

	public function test_a_network_has_nothing_to_create(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\expect( 'add_option' )->never();

		( new Sampler( new Settings() ) )->keep_settings_loaded();
		$this->addToAssertionCount( 1 );
	}
}

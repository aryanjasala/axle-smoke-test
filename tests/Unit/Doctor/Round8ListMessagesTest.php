<?php
/**
 * Tests for --format=csv|json|yaml: nothing but the list on standard output.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Cli\Command;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/Stubs/wp-cli.php';

final class Round8ListMessagesTest extends DoctorTestCase {

	public function test_saving_settings_as_json_prints_the_settings_alone(): void {
		\WP_CLI::$out = array();
		Functions\when( 'update_option' )->justReturn( true );

		$command  = ( new \ReflectionClass( Command::class ) )->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty( Command::class, 'settings' );
		$property->setAccessible( true );
		$property->setValue( $command, new Settings() );

		$command->settings( array(), array( 'sample-rate' => '5', 'format' => 'json' ) );

		$this->assertCount( 1, \WP_CLI::$out );
		$this->assertSame( 'json', \WP_CLI::$out[0][0] );
	}
}

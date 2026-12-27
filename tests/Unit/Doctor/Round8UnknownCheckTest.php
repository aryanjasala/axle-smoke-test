<?php
/**
 * Tests for `check` with an ID no check has.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Checks\Registry;
use AryanX\Axle\SmokeTest\Doctor\Cli\Command;

require_once dirname( __DIR__, 2 ) . '/Stubs/wp-cli.php';

final class Round8UnknownCheckTest extends DoctorTestCase {

	public function test_an_unknown_check_id_fails_the_command(): void {
		$command  = ( new \ReflectionClass( Command::class ) )->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty( Command::class, 'registry' );
		$property->setAccessible( true );
		$property->setValue( $command, new Registry() );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Unknown check: opcahce.' );

		$command->check( array( 'opcahce' ), array() );
	}
}

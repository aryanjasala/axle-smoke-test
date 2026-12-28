<?php
/**
 * Nothing writes after uninstall in the same request.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * `wp plugin uninstall --deactivate` runs uninstall.php with the plugin loaded.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class UninstallInProgressTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_nothing_is_written_once_uninstall_has_run(): void {
		define( 'AXLE_SMOKE_TEST_DOCTOR_UNINSTALLED', true );

		Monkey\Functions\expect( 'get_option' )->never();
		( new \AryanX\Axle\SmokeTest\Doctor\Sampler( new \AryanX\Axle\SmokeTest\Doctor\Settings() ) )->maybe_sample();
		$this->addToAssertionCount( 1 );
	}
}

<?php
/**
 * A rollback from WP-Cron or the REST API, where wp-admin is not loaded.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Rollback;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Functions;

final class round8_RollbackCronTest extends SmokeTestCase {

	/**
	 * Its own process: another test's stub of wp_clean_plugins_cache() would hide the problem.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_restore_loads_the_plugin_functions_itself(): void {
		$include = ABSPATH . 'wp-admin/includes/plugin.php';
		$this->assertFileDoesNotExist( $include );
		mkdir( dirname( $include ), 0777, true );
		file_put_contents( $include, "<?php\nfunction wp_clean_plugins_cache() {}\n" );

		try {
			Functions\when( 'get_filesystem_method' )->justReturn( 'ftpext' );
			Functions\when( 'WP_Filesystem' )->justReturn( false );

			$settings = new Settings();
			$runner   = new Runner( $settings, new FakeRuns(), new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );
			$result   = ( new Rollback( $settings, $runner ) )->restore( array( 'type' => 'plugin', 'id' => 'shop/shop.php', 'backup' => array() ) );

			$this->assertSame( 'axle_smoke_test_no_fs', $result->get_error_code() );
			$this->assertTrue( function_exists( 'wp_clean_plugins_cache' ) );
		} finally {
			unlink( $include );
			rmdir( dirname( $include ) );
			rmdir( dirname( $include, 2 ) );
		}
	}
}

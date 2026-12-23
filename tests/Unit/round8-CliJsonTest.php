<?php
/**
 * `wp axle-smoke-test run --format=json` prints JSON and nothing after it.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Cleanup;
use AryanX\Axle\SmokeTest\Cli\Command;
use AryanX\Axle\SmokeTest\Rollback;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class round8_CliJsonTest extends SmokeTestCase {

	public function test_json_output_is_only_json(): void {
		\WP_CLI::reset();
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		// Someone else takes the queued run first, so nothing is checked and only the printing runs.
		$runs     = new class() extends FakeRuns {
			public function transition( int $id, string $from, string $to ): bool {
				return false;
			}
		};
		$id       = $runs->create( 'update', array(), 0 );
		$settings = new Settings();
		$runner   = new Runner( $settings, $runs, new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );
		$command  = new Command( $runner, new Rollback( $settings, $runner ), new Cleanup( $settings, $runner ) );

		$command->run( array(), array( 'format' => 'json' ) );

		$this->assertCount( 1, \WP_CLI::$lines );
		$this->assertSame( $id, json_decode( \WP_CLI::$lines[0], true )['id'] );
	}
}

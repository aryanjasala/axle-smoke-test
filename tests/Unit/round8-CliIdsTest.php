<?php
/**
 * `wp axle-smoke-test list --format=ids`.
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

final class round8_CliIdsTest extends SmokeTestCase {

	public function test_ids_are_the_run_ids(): void {
		$printed = '';
		// As WP-CLI does it: for "ids" it joins the items it was given.
		Functions\when( 'WP_CLI\Utils\format_items' )->alias(
			static function ( $format, $items ) use ( &$printed ) {
				$printed = 'ids' === $format ? implode( ' ', $items ) : '';
			}
		);
		$runs = new FakeRuns();
		$runs->create( 'manual', array(), 1, 'done' );
		$runs->create( 'manual', array(), 1, 'done' );
		$settings = new Settings();
		$runner   = new Runner( $settings, $runs, new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );
		$command  = new Command( $runner, new Rollback( $settings, $runner ), new Cleanup( $settings, $runner ) );

		$command->list_( array(), array( 'format' => 'ids' ) );

		$this->assertEqualsCanonicalizing( array( '1', '2' ), explode( ' ', $printed ) );
	}
}

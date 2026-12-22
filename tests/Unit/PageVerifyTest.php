<?php
/**
 * Tests for the nonce and capability check of the screen's forms.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Admin\Page;
use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Rollback;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Functions;

final class PageVerifyTest extends SmokeTestCase {

	private function verify(): void {
		$settings = new Settings();
		$runner   = new Runner( $settings, new FakeRuns(), new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );
		$page     = new Page( $settings, $runner, new Rollback( $settings, $runner ) );
		$method   = new \ReflectionMethod( $page, 'verify' );
		$method->setAccessible( true );
		$method->invoke( $page, 'run' );
	}

	public function test_the_nonce_is_checked_before_the_capability(): void {
		$order = array();
		Functions\when( 'check_admin_referer' )->alias(
			static function () use ( &$order ) {
				$order[] = 'nonce';
				throw new \RuntimeException( 'bad nonce' );
			}
		);
		$this->caps = array();

		try {
			$this->verify();
			$this->fail( 'The bad nonce should stop the request.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array( 'nonce' ), $order );
		}
	}

	public function test_a_valid_nonce_without_the_capability_is_refused(): void {
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title, $args ) {
				throw new \RuntimeException( 'die ' . $args['response'] );
			}
		);
		$this->caps = array();

		$this->expectExceptionMessage( 'die 403' );
		$this->verify();
	}
}

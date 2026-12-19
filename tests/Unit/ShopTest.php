<?php
/**
 * Tests for the shop walk.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Probe;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Shop;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ShopTest extends SmokeTestCase {

	/** @var FakeRuns */
	private $runs;

	protected function setUp(): void {
		parent::setUp();
		$this->runs = new FakeRuns();
	}

	private function shop( $answer ): Shop {
		$this->options['axle_smoke_test_settings'] = array( 'auto_pick' => array() );
		$shop                                      = new class( new Settings() ) extends Shop {
			/** @var mixed */
			public $answer;

			public function fetch() {
				return $this->answer;
			}
		};
		$shop->answer = $answer;
		return $shop;
	}

	public function test_without_woocommerce_the_walk_is_skipped(): void {
		$out = Shop::walk();
		$this->assertSame( 'skipped', $out['status'] );
		$this->assertSame( 'no_shop', $out['reason'] );
	}

	public function test_no_check_without_woocommerce(): void {
		$this->assertSame( array(), $this->shop( array() )->check( array( 'id' => 1 ) ) );
	}

	public function test_a_failed_step_is_kept_and_announced(): void {
		Filters\expectApplied( 'axle_smoke_test_shop_walk_enabled' )->once()->andReturn( true );
		Actions\expectDone( 'axle_smoke_test_shop_walk_failed' )->once();
		$answer = array(
			'status'  => 'failed',
			'product' => 'Mug',
			'steps'   => array(
				array( 'key' => 'add', 'label' => 'Add', 'ok' => false, 'message' => 'Sorry, that is not possible.' ),
			),
		);

		$out = $this->shop( $answer )->check( array( 'id' => 1 ) );

		$this->assertSame( 'failed', $out['status'] );
		$this->assertSame( 'Sorry, that is not possible.', $out['steps'][0]['message'] );
	}

	public function test_a_server_error_during_the_walk_is_a_failed_walk_and_a_blocked_one_is_unavailable(): void {
		Filters\expectApplied( 'axle_smoke_test_shop_walk_enabled' )->twice()->andReturn( true );

		$fatal = $this->shop( new \WP_Error( 'axle_smoke_test_probe', 'x', array( 'status' => 500 ) ) )->check( array( 'id' => 1 ) );
		$this->assertSame( 'failed', $fatal['status'] );

		$blocked = $this->shop( new \WP_Error( 'axle_smoke_test_probe', 'Blocked', array( 'status' => 403 ) ) )->check( array( 'id' => 1 ) );
		$this->assertSame( 'unavailable', $blocked['status'] );
	}

	public function test_a_search_for_the_culprit_does_not_walk_the_shop(): void {
		Filters\expectApplied( 'axle_smoke_test_shop_walk_enabled' )->once()->andReturn( true );
		$this->assertSame( array(), $this->shop( array( 'status' => 'failed' ) )->check( array( 'id' => 1, 'context' => array( 'culprit' => true ) ) ) );
	}

	public function test_a_broken_walk_makes_green_pages_amber_never_red(): void {
		Functions\when( 'current_time' )->justReturn( '2026-12-19 10:00:00' );
		Actions\expectDone( 'axle_smoke_test_run_finished' )->once();
		$run = $this->runs->create( 'manual', array( 'shop' => array( 'status' => 'failed', 'steps' => array() ) ), 1, 'done' );
		$this->runs->add_result(
			array(
				'run_id'  => $run,
				'url_key' => 'home',
				'tier'    => 'server',
				'verdict' => 'green',
				'meta'    => array(),
			)
		);
		$settings = new Settings();
		$runner   = new Runner( $settings, $this->runs, new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );

		$this->assertSame( 'amber', $runner->evaluate( $run )['verdict'] );
	}

	public function test_a_probe_without_a_valid_token_does_nothing(): void {
		unset( $_SERVER['HTTP_X_AXLE_SMOKE_SHOP'] );
		Functions\expect( 'wp_send_json' )->never();
		Probe::serve( Shop::HEADER, static function () {
			return array();
		} );

		$_SERVER['HTTP_X_AXLE_SMOKE_SHOP'] = str_repeat( 'a', 32 );
		Probe::serve( Shop::HEADER, static function () {
			return array();
		} );
		unset( $_SERVER['HTTP_X_AXLE_SMOKE_SHOP'] );
		$this->assertTrue( true );
	}

	public function test_a_probe_with_a_valid_token_answers_once(): void {
		$token                             = str_repeat( 'b', 32 );
		$_SERVER['HTTP_X_AXLE_SMOKE_SHOP'] = $token;
		$this->transients[ Probe::token_key( $token ) ] = 1;
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\expect( 'wp_send_json' )->once()->with( array( 'ok' => true ) );

		Probe::serve( Shop::HEADER, static function () {
			return array( 'ok' => true );
		} );

		$this->assertArrayNotHasKey( Probe::token_key( $token ), $this->transients );
		unset( $_SERVER['HTTP_X_AXLE_SMOKE_SHOP'] );
	}
}

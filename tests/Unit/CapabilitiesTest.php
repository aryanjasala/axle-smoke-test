<?php
/**
 * Tests for the comparison of what the site can do.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Capabilities;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class CapabilitiesTest extends SmokeTestCase {

	/** @var FakeRuns */
	private $runs;

	protected function setUp(): void {
		parent::setUp();
		$this->runs = new FakeRuns();
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
	}

	private function snapshot( array $shortcodes, array $routes = array( '/wp/v2/posts' ) ): array {
		return array(
			'v'       => 1,
			'taken'   => 1,
			'types'   => array(
				'shortcodes'  => $shortcodes,
				'rest_routes' => $routes,
			),
			'owners'  => array(
				'shortcodes'  => array_fill_keys( $shortcodes, 'plugin:shop' ),
				'rest_routes' => array( '/shop/v1/cart' => 'plugin:shop' ),
			),
			'rewrite' => 10,
		);
	}

	public function test_a_lost_shortcode_and_route_are_blamed_on_the_plugin_that_registered_them(): void {
		$diff = Capabilities::diff(
			$this->snapshot( array( 'shop_filter', 'gallery' ), array( '/shop/v1/cart', '/wp/v2/posts' ) ),
			$this->snapshot( array( 'gallery' ), array( '/wp/v2/posts', '/wp/v2/new' ) )
		);

		$this->assertSame( 2, $diff['lost_total'] );
		$this->assertSame( array( 'shop_filter' ), $diff['lost']['shortcodes']['names'] );
		$this->assertSame( array( '/shop/v1/cart' ), $diff['lost']['rest_routes']['names'] );
		$this->assertSame( array( 'plugin:shop' => 2 ), $diff['sources'] );
		$this->assertSame( array( 'rest_routes' => 1 ), $diff['gained'] );
	}

	public function test_nothing_lost_means_nothing_flagged_and_a_type_missing_on_one_side_is_not_a_loss(): void {
		$before = $this->snapshot( array( 'a' ) );
		$after  = $this->snapshot( array( 'a', 'b' ) );
		unset( $after['types']['rest_routes'] );

		$diff = Capabilities::diff( $before, $after );

		$this->assertSame( 0, $diff['lost_total'] );
		$this->assertSame( array( 'shortcodes' => 1 ), $diff['gained'] );
	}

	public function test_callback_file_finds_the_file_of_functions_methods_and_closures(): void {
		$this->assertSame( __FILE__, Capabilities::callback_file( array( $this, 'test_callback_file_finds_the_file_of_functions_methods_and_closures' ) ) );
		$this->assertSame( __FILE__, Capabilities::callback_file( static function () {} ) );
		$this->assertSame( '', Capabilities::callback_file( 'no_such_function_here' ) );
		$this->assertSame( '', Capabilities::callback_file( null ) );
	}

	private function capabilities( array $settings = array() ): Capabilities {
		$this->options['axle_smoke_test_settings'] = $settings + array( 'auto_pick' => array() );
		$stub                                      = new class( new Settings() ) extends Capabilities {
			/** @var array|\WP_Error */
			public $next;

			public function fetch() {
				return $this->next;
			}
		};
		return $stub;
	}

	public function test_the_first_run_stores_the_baseline_and_a_clean_run_replaces_it(): void {
		$caps       = $this->capabilities();
		$caps->next = $this->snapshot( array( 'a' ) );
		$this->assertSame( array( 'first' => true ), $caps->check( array( 'id' => 1 ) ) );

		$caps->next = $this->snapshot( array( 'a', 'b' ) );
		$out        = $caps->check( array( 'id' => 2 ) );
		$this->assertSame( 0, $out['lost_total'] );
		$this->assertSame( array( 'a', 'b' ), Capabilities::baseline()['types']['shortcodes'] );
	}

	public function test_a_loss_keeps_the_baseline_until_it_is_accepted(): void {
		Actions\expectDone( 'axle_smoke_test_capabilities_lost' )->once();
		Actions\expectDone( 'axle_smoke_test_capabilities_accepted' )->once();
		$caps       = $this->capabilities();
		$caps->next = $this->snapshot( array( 'a', 'b' ) );
		$caps->check( array( 'id' => 1 ) );

		$caps->next = $this->snapshot( array( 'a' ) );
		$run        = $this->runs->create( 'update', array(), 1, 'done' );
		$out        = $caps->check( array( 'id' => $run ) );
		$this->assertSame( 1, $out['lost_total'] );
		$this->assertSame( array( 'a', 'b' ), Capabilities::baseline()['types']['shortcodes'] );

		$this->runs->update( $run, array( 'context' => array( 'capabilities' => $out ) ) );
		$settings = new Settings();
		$runner   = new Runner( $settings, $this->runs, new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );
		$this->assertSame( 'axle_smoke_test_nothing_to_accept', Capabilities::accept( $runner, $run + 5 )->get_error_code() );

		Functions\when( 'current_time' )->justReturn( '2026-12-19 10:00:00' );
		Capabilities::accept( $runner, $run );
		$this->assertSame( array( 'a' ), Capabilities::baseline()['types']['shortcodes'] );
		$this->assertTrue( $this->runs->get( $run )['context']['capabilities']['accepted'] );
	}

	public function test_the_routes_and_cron_hooks_of_the_server_checks_are_not_part_of_a_snapshot(): void {
		foreach ( array( 'get_theme_root', 'get_theme_root_uri', 'plugins_url', 'content_url', 'includes_url', 'admin_url' ) as $function ) {
			Functions\when( $function )->justReturn( '/nowhere' );
		}
		Filters\expectApplied( 'axle_smoke_test_capability_types' )->once()->andReturn( array( 'rest_routes', 'cron_hooks' ) );
		Functions\when( 'rest_get_server' )->justReturn(
			new class() {
				public function get_routes(): array {
					return array(
						'/axle-smoke-test/v1/doctor/run' => array( array( 'callback' => 'strlen' ) ),
						'/axle-smoke-test/v1/runs'       => array( array( 'callback' => 'strlen' ) ),
					);
				}
			}
		);
		Functions\when( '_get_cron_array' )->justReturn(
			array(
				1700000000 => array(
					'axle_smoke_test_doctor_daily' => array( array( 'schedule' => 'daily' ) ),
					'axle_smoke_test_daily'        => array( array( 'schedule' => 'daily' ) ),
				),
			)
		);

		$types = Capabilities::collect()['types'];

		$this->assertSame( array( '/axle-smoke-test/v1/runs' ), $types['rest_routes'] );
		$this->assertSame( array( 'axle_smoke_test_daily' ), $types['cron_hooks'] );
	}

	public function test_server_check_routes_and_hooks_gone_after_a_move_or_a_switch_off_are_no_loss(): void {
		$before = $this->snapshot( array( 'a' ), array( '/axle-runtime-doctor/v1/run', '/wp/v2/posts' ) );
		$before['types']['cron_hooks'] = array( 'axle_runtime_doctor_daily', 'axle_smoke_test_doctor_daily' );
		$after                         = $this->snapshot( array( 'a' ), array( '/wp/v2/posts' ) );
		$after['types']['cron_hooks']  = array();

		$this->assertSame( 0, Capabilities::diff( $before, $after )['lost_total'] );

		$before['types']['rest_routes'][] = '/shop/v1/cart';
		$diff                             = Capabilities::diff( $before, $after );
		$this->assertSame( 1, $diff['lost_total'] );
		$this->assertSame( array( '/shop/v1/cart' ), $diff['lost']['rest_routes']['names'] );
	}

	public function test_an_unreadable_list_is_reported_not_treated_as_a_loss(): void {
		$caps       = $this->capabilities();
		$caps->next = new \WP_Error( 'x', 'No answer' );
		$this->assertSame( array( 'unavailable' => 'No answer' ), $caps->check( array( 'id' => 1 ) ) );
	}

	public function test_it_can_be_switched_off(): void {
		$caps       = $this->capabilities( array( 'capability_diff' => false ) );
		$caps->next = $this->snapshot( array( 'a' ) );
		$this->assertSame( array(), $caps->check( array( 'id' => 1 ) ) );
		$this->assertSame( array(), Capabilities::baseline() );
	}

	public function test_green_pages_with_a_lost_shortcode_make_the_run_amber_and_blame_the_plugin(): void {
		Functions\when( 'current_time' )->justReturn( '2026-12-19 10:00:00' );
		Actions\expectDone( 'axle_smoke_test_run_finished' )->once();
		$run = $this->runs->create(
			'update',
			array( 'capabilities' => Capabilities::diff( $this->snapshot( array( 'shop_filter' ) ), $this->snapshot( array() ) ) ),
			1,
			'done'
		);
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

		$out = $runner->evaluate( $run );

		$this->assertSame( 'amber', $out['verdict'] );
		$this->assertSame( 1, $out['summary']['sources']['plugin:shop'] );
		$this->assertSame( 1, $out['summary']['capabilities']['lost_total'] );
	}
}

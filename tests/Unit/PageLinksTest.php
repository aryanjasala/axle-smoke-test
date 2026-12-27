<?php
/**
 * Tests for the links on the Plugins screen: one for each tab the person may open.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Admin\Page;
use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Doctor\Module;
use AryanX\Axle\SmokeTest\Rollback;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Functions;

final class PageLinksTest extends SmokeTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_site_option' )->justReturn( array() );
	}

	/**
	 * What the Plugins screen shows next to Axle Smoke Test.
	 *
	 * @return string[] The link texts, in order.
	 */
	private function links(): array {
		$settings = new Settings();
		$runner   = new Runner( $settings, new FakeRuns(), new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) );
		$links    = ( new Page( $settings, $runner, new Rollback( $settings, $runner ) ) )->action_links( array() );

		return array_map( 'wp_strip_all_tags', $links );
	}

	public function test_someone_with_only_manage_options_gets_server_and_settings_links(): void {
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->caps = array( 'manage_options' => true );

		$this->assertSame( array( 'Server', 'Settings' ), $this->links() );
	}

	public function test_someone_with_both_gets_all_three(): void {
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->caps = array(
			'manage_options' => true,
			'update_plugins' => true,
		);

		$this->assertSame( array( 'Runs', 'Server', 'Settings' ), $this->links() );
	}

	public function test_switched_off_the_server_link_is_gone(): void {
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->options[ Module::OPTION ] = array( 'on' => false );
		$this->caps                      = array(
			'manage_options' => true,
			'update_plugins' => true,
		);

		$this->assertSame( array( 'Runs', 'Settings' ), $this->links() );
	}

	public function test_a_site_admin_of_a_network_gets_no_server_link(): void {
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->caps = array( 'manage_options' => true );

		$this->assertSame( array(), $this->links() );
	}
}

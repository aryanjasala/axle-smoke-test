<?php
/**
 * Tests for where the regression notice shows.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Admin\Notice;
use AryanX\Axle\SmokeTest\Doctor\Alerts;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class NoticeScreensTest extends DoctorTestCase {

	private function render_on( string $screen_id ): string {
		$this->options[ Alerts::NOTICE ] = array(
			'time'        => time(),
			'regressions' => array( array( 'id' => 'a', 'label' => 'A', 'before' => 'good', 'after' => 'critical', 'summary' => 'Worse' ) ),
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $screen_id ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'network_admin_url' )->returnArg();
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/wp-admin/tools.php?page=axle-smoke-test&tab=server' );
		Functions\when( 'wp_nonce_url' )->returnArg();
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_print_inline_script_tag' )->justReturn( null );

		ob_start();
		( new Notice( new Alerts( new Settings() ) ) )->render();

		return (string) ob_get_clean();
	}

	public function test_it_shows_on_the_plugin_screen(): void {
		$this->assertStringContainsString( 'axle-smoke-test-doctor-notice', $this->render_on( 'tools_page_axle-smoke-test' ) );
	}

	public function test_it_stays_off_the_dashboard_and_the_plugins_list(): void {
		$this->assertSame( '', $this->render_on( 'dashboard' ) );
		$this->assertSame( '', $this->render_on( 'plugins' ) );
	}

	public function test_a_filter_can_add_a_screen_back(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_notice_screens' )->once()->andReturn( array( 'dashboard' ) );

		$this->assertStringContainsString( 'axle-smoke-test-doctor-notice', $this->render_on( 'dashboard' ) );
	}
}

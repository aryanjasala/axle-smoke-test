<?php
/**
 * Tests for the switch of the server checks.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Module;
use AryanX\Axle\SmokeTest\Doctor\Plugin;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * @covers \AryanX\Axle\SmokeTest\Doctor\Module
 */
final class ModuleTest extends DoctorTestCase {

	/** @var string[] Hooks whose events were cleared. */
	private $cleared = array();

	protected function setUp(): void {
		parent::setUp();
		$this->cleared = array();
		$instance = new \ReflectionProperty( Plugin::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_users' )->justReturn( array() );
		Functions\when( '_get_cron_array' )->justReturn( array() );
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
		Functions\when( 'network_admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/network/' . $path;
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( $url, $action ) {
				return $url . '&_wpnonce=' . $action;
			}
		);
		Functions\when( 'wp_unschedule_hook' )->alias(
			function ( $hook ) {
				$this->cleared[] = $hook;
			}
		);
	}

	public function test_it_is_on_until_someone_turns_it_off(): void {
		$this->assertTrue( Module::enabled() );
		$this->options[ Module::OPTION ] = array( 'imported' => 1 );
		$this->assertTrue( Module::enabled() );
		$this->options[ Module::OPTION ] = array( 'on' => false );
		$this->assertFalse( Module::enabled() );
	}

	public function test_a_filter_has_the_last_word(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_enabled' )->once()->with( true )->andReturn( false );
		$this->assertFalse( Module::enabled() );
	}

	public function test_off_adds_only_the_switch_handler(): void {
		$this->options[ Module::OPTION ] = array(
			'on'       => false,
			'imported' => 1,
		);
		Actions\expectAdded( 'admin_post_axle_smoke_test_doctor_switch' )->once();
		Actions\expectAdded( 'admin_post_axle_smoke_test_doctor_replace' )->never();
		Actions\expectAdded( 'rest_api_init' )->never();
		Actions\expectAdded( 'init' )->never();
		Actions\expectAdded( 'shutdown' )->never();

		( new Module() )->register();
		$this->assertNull( Plugin::instance() );
	}

	public function test_turning_it_off_stops_the_schedule_and_confirm_it(): void {
		$this->options[ Module::OPTION ]   = array( 'imported' => 5 );
		$this->options[ Settings::OPTION ] = array(
			'confirm' => true,
			'host'    => 'kinsta',
		);
		Actions\expectDone( 'axle_smoke_test_doctor_switched' )->once()->with( false );

		Module::set( false );

		$this->assertSame( array( 'axle_smoke_test_doctor_daily', 'axle_smoke_test_doctor_timing_run' ), $this->cleared );
		$this->assertSame(
			array(
				'imported' => 5,
				'on'       => false,
			),
			$this->options[ Module::OPTION ]
		);
		$this->assertFalse( $this->options[ Settings::OPTION ]['confirm'] );
		$this->assertSame( 'kinsta', $this->options[ Settings::OPTION ]['host'] );
	}

	public function test_the_tab_needs_the_switch_and_the_capability(): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'manage_options' === $cap;
			}
		);
		$this->assertTrue( Module::visible() );
		$this->options[ Module::OPTION ] = array( 'on' => false );
		$this->assertFalse( Module::visible() );
	}

	public function test_on_a_network_the_tab_is_for_network_admins_only(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'manage_options' === $cap;
			}
		);
		$this->assertFalse( Module::visible(), 'A site admin gets no server tab.' );

		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertTrue( Module::visible() );
	}

	public function test_the_card_links_to_the_deactivate_action_of_wordpress(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		ob_start();
		Module::render_conflict();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'plugins.php?action=deactivate&plugin=axle-runtime-doctor%2Faxle-runtime-doctor.php', $html );
		$this->assertStringContainsString( '_wpnonce=deactivate-plugin_axle-runtime-doctor/axle-runtime-doctor.php', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'admin-post.php', $html );
	}

	public function test_the_card_has_no_link_for_someone_who_may_not_deactivate(): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'deactivate_plugin' !== $cap;
			}
		);

		ob_start();
		Module::render_conflict();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'action=deactivate', $html );
		$this->assertStringContainsString( 'Ask someone who can manage plugins', $html );
	}

	public function test_a_plugin_active_for_the_network_needs_the_network_admin(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->options['active_sitewide_plugins'] = array( 'axle-runtime-doctor/axle-runtime-doctor.php' => 1 );
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'manage_network_plugins' !== $cap;
			}
		);

		ob_start();
		Module::render_conflict();
		$this->assertStringNotContainsString( 'action=deactivate', (string) ob_get_clean() );

		Functions\when( 'current_user_can' )->justReturn( true );
		ob_start();
		Module::render_conflict();
		$this->assertStringContainsString( 'https://example.com/wp-admin/network/plugins.php?action=deactivate', (string) ob_get_clean() );
	}

	public function test_the_copy_leaves_one_message_with_what_was_left_behind(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options[ Module::OPTION ] = array( 'on' => false );
		$this->options['axle_runtime_doctor_snapshots'] = array( array( 'time' => 1 ) );
		$this->options['axle_runtime_doctor_settings']  = array( 'confirm' => true );

		( new Module() )->register();

		$this->assertSame( array( 'settings', 'snapshots' ), $this->options[ Module::OPTION ]['moved']['copied'] );
		$this->assertSame( array( 'confirm' ), $this->options[ Module::OPTION ]['moved']['left'] );

		ob_start();
		Module::message();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'its data is here', $html );
		$this->assertStringContainsString( 'Left behind:', $html );
		$this->assertStringContainsString( 'Confirm it', $html );

		ob_start();
		Module::message();
		$this->assertSame( '', (string) ob_get_clean(), 'It is shown once.' );
		$this->assertArrayHasKey( 'imported', $this->options[ Module::OPTION ] );
	}

	public function test_a_clean_copy_says_so_without_a_warning(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options[ Module::OPTION ] = array( 'on' => false );
		$this->options['axle_runtime_doctor_snapshots'] = array( array( 'time' => 1 ) );

		( new Module() )->register();

		ob_start();
		Module::message();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringNotContainsString( 'Left behind', $html );
	}

	public function test_a_fresh_install_has_nothing_to_say(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options[ Module::OPTION ] = array( 'on' => false );

		( new Module() )->register();

		$this->assertArrayNotHasKey( 'moved', $this->options[ Module::OPTION ] );
		ob_start();
		Module::message();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_the_data_is_copied_before_the_old_plugin_is_uninstalled(): void {
		$this->options['axle_runtime_doctor_snapshots'] = array( array( 'time' => 1 ) );

		Module::before_uninstall( 'akismet/akismet.php' );
		$this->assertArrayNotHasKey( Module::OPTION, $this->options );

		Module::before_uninstall( 'axle-runtime-doctor/axle-runtime-doctor.php' );
		$this->assertSame( array( array( 'time' => 1 ) ), $this->options['axle_smoke_test_doctor_snapshots'] );
		$this->assertArrayHasKey( 'imported', $this->options[ Module::OPTION ] );
	}

	public function test_nothing_is_copied_while_the_old_plugin_is_listed_or_another_request_copies(): void {
		$this->options['axle_runtime_doctor_snapshots'] = array( array( 'time' => 1 ) );
		$this->options['active_plugins']                = array( 'axle-runtime-doctor/axle-runtime-doctor.php' );
		( new Module() )->register();
		$this->assertArrayNotHasKey( Module::OPTION, $this->options );

		$this->options['active_plugins'] = array();
		$this->options[ Module::OPTION ] = array(
			'tries'   => 1,
			'started' => time(),
		);
		( new Module() )->register();
		$this->assertArrayNotHasKey( 'axle_smoke_test_doctor_snapshots', $this->options );
		$this->assertNull( Plugin::instance() );
	}

	public function test_a_copy_that_was_cut_off_is_finished_later(): void {
		$this->options['axle_runtime_doctor_snapshots'] = array( array( 'time' => 1 ) );
		$this->options[ Module::OPTION ]                = array(
			'on'      => false,
			'tries'   => 1,
			'started' => time() - 120,
		);

		( new Module() )->register();

		$this->assertSame( array( array( 'time' => 1 ) ), $this->options['axle_smoke_test_doctor_snapshots'] );
		$this->assertSame( array( 'on', 'imported', 'moved' ), array_keys( $this->options[ Module::OPTION ] ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_it_leaves_the_checks_to_the_old_plugin(): void {
		define( 'AryanX\Axle\RuntimeDoctor\VERSION', '1.2.2' );
		$this->options['axle_runtime_doctor_settings'] = array( 'host' => 'kinsta' );

		( new Module() )->register();

		$this->assertTrue( Module::old_plugin_active() );
		$this->assertNull( Plugin::instance() );
		$this->assertArrayNotHasKey( Settings::OPTION, $this->options );
		$this->assertArrayNotHasKey( Module::OPTION, $this->options );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_it_notes_confirm_it_before_the_old_plugin_switches_it_off(): void {
		define( 'AryanX\Axle\RuntimeDoctor\VERSION', '1.2.2' );
		Actions\expectAdded( 'deactivate_axle-runtime-doctor/axle-runtime-doctor.php' )->once()->with( array( Module::class, 'remember_confirm' ), 5 );

		( new Module() )->register();
	}

	public function test_confirm_it_is_remembered_and_reported_after_the_old_plugin_switched_it_off(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options['axle_runtime_doctor_settings'] = array(
			'host'    => 'kinsta',
			'confirm' => true,
		);

		// The deactivation: ours first, then the old plugin's own hook.
		Module::remember_confirm();
		$this->options['axle_runtime_doctor_settings']['confirm'] = false;
		$this->assertTrue( Module::confirm_was_on() );

		( new Module() )->register();

		$this->assertSame( array( 'confirm' ), $this->options[ Module::OPTION ]['moved']['left'] );
		$this->assertArrayNotHasKey( 'confirm', $this->options[ Module::OPTION ], 'The note is gone once the copy is done.' );
		$this->assertFalse( $this->options[ Settings::OPTION ]['confirm'] );
	}

	public function test_nothing_is_remembered_when_confirm_it_was_off(): void {
		$this->options['axle_runtime_doctor_settings'] = array( 'confirm' => false );

		Module::remember_confirm();

		$this->assertFalse( Module::confirm_was_on() );
		$this->assertArrayNotHasKey( Module::OPTION, $this->options );
	}
}

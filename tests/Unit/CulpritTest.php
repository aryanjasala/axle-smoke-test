<?php
/**
 * Tests for the search for the plugin that broke the site.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Attribution;
use AryanX\Axle\SmokeTest\Backups;
use AryanX\Axle\SmokeTest\Checker;
use AryanX\Axle\SmokeTest\Culprit;
use AryanX\Axle\SmokeTest\Rollback;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class CulpritTest extends SmokeTestCase {

	/** @var FakeRuns */
	private $runs;

	/** @var string[] Plugin folders whose old version breaks nothing but whose new version is the culprit. */
	private $culprit = 'shop';

	protected function setUp(): void {
		parent::setUp();
		$this->runs = new FakeRuns();
		( new \WP_Filesystem_Base() )->delete( WP_CONTENT_DIR, true );

		$GLOBALS['wp_filesystem'] = new \WP_Filesystem_Base();
		Functions\when( 'WP_Filesystem' )->justReturn( true );
		Functions\when( 'get_filesystem_method' )->justReturn( 'direct' );
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( $dir ) {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
		Functions\when( 'wp_is_writable' )->alias( 'is_writable' );
		Functions\when( 'trailingslashit' )->alias(
			static function ( $path ) {
				return rtrim( $path, '/' ) . '/';
			}
		);
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'wp_generate_password' )->alias(
			static function ( $length ) {
				return substr( bin2hex( random_bytes( $length ) ), 0, $length );
			}
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		);
		Functions\when( 'get_file_data' )->alias(
			static function ( $file ) {
				preg_match( '/Version: ([\d.]+)/', (string) file_get_contents( $file ), $match );
				return array(
					'Name'    => 'Plugin',
					'Version' => $match[1] ?? '',
				);
			}
		);
		Functions\when( 'unzip_file' )->alias(
			static function ( $file, $to ) {
				$zip = new \ZipArchive();
				$zip->open( $file );
				$zip->extractTo( $to );
				$zip->close();
				return true;
			}
		);
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( null );
		Functions\when( 'wp_remote_get' )->justReturn( array() );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'get_plugins' )->justReturn( array() );
		Functions\when( 'wp_get_themes' )->justReturn( array() );
		Functions\when( 'get_bloginfo' )->justReturn( '7.2' );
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

	protected function tearDown(): void {
		( new \WP_Filesystem_Base() )->delete( WP_CONTENT_DIR, true );
		unset( $GLOBALS['wp_filesystem'] );
		parent::tearDown();
	}

	private function write_plugin( string $slug, string $version ): void {
		@mkdir( WP_PLUGIN_DIR . '/' . $slug, 0777, true );
		file_put_contents( WP_PLUGIN_DIR . '/' . $slug . '/' . $slug . '.php', "<?php\n/* Plugin Name: {$slug}\n * Version: {$version}\n */\n" );
	}

	private function version( string $slug ): string {
		preg_match( '/Version: ([\d.]+)/', (string) file_get_contents( WP_PLUGIN_DIR . '/' . $slug . '/' . $slug . '.php' ), $match );
		return $match[1];
	}

	/**
	 * A runner whose check is red while the culprit has its new version.
	 *
	 * @return array{0: Culprit, 1: int} The service and the red run ID.
	 */
	private function setup_batch( array $slugs, string $culprit ): array {
		$this->options['axle_smoke_test_settings'] = array( 'auto_pick' => array() );
		$items                                     = array();
		$backups                                   = new Backups();
		foreach ( $slugs as $slug ) {
			$this->write_plugin( $slug, '1.1' );
			$backups->create( 'plugin', $slug . '/' . $slug . '.php', '1.1' );
			$this->write_plugin( $slug, '1.2' );
			$items[] = array(
				'type' => 'plugin',
				'id'   => $slug . '/' . $slug . '.php',
				'name' => $slug,
				'from' => '1.1',
				'to'   => '1.2',
			);
		}

		$settings = new Settings();
		$self     = $this;
		$runner   = new class( $settings, $this->runs, new Urls( $settings ), new Checker( $settings, new Attribution( array() ) ), new Attribution( array() ) ) extends Runner {
			/** @var CulpritTest */
			public $test;

			/** @var string */
			public $culprit;

			public function start( string $trigger, array $context = array(), int $user_id = 0 ) {
				$red = $this->test->new_version( $this->culprit );
				$id  = $this->runs()->create( $trigger, $context, $user_id, 'done' );
				$this->runs()->update( $id, array( 'verdict' => $red ? 'red' : 'green' ) );
				return $this->runs()->get( $id );
			}
		};
		$runner->test    = $self;
		$runner->culprit = $culprit;

		$run = $this->runs->create( 'update', array( 'items' => $items ), 1, 'done' );
		$this->runs->update( $run, array( 'verdict' => 'red' ) );

		return array( new Culprit( $runner, new Rollback( $settings, $runner ) ), $run );
	}

	/** Public for the anonymous runner. */
	public function new_version( string $slug ): bool {
		if ( ! is_file( WP_PLUGIN_DIR . '/' . $slug . '/' . $slug . '.php' ) ) {
			return true;
		}
		return '1.2' === $this->version( $slug );
	}

	public function test_it_narrows_twelve_down_to_one_and_ends_with_every_new_version_back(): void {
		Actions\expectDone( 'axle_smoke_test_culprit_finished' )->once();
		$slugs = array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l' );
		list( $culprit, $run ) = $this->setup_batch( $slugs, 'h' );

		$this->assertIsArray( $culprit->start( $run, 0 ) );
		$state = $culprit->run_all();

		$this->assertSame( 'found', $state['result'] );
		$this->assertSame( 'h/h.php', $state['culprit'] );
		$this->assertCount( 5, $state['steps'] );
		$this->assertSame( array(), $state['rolled'] );
		foreach ( $slugs as $slug ) {
			$this->assertSame( '1.2', $this->version( $slug ), $slug );
		}
		$this->assertSame( 'found', $this->runs->get( $run )['summary']['culprit']['result'] );
		$this->assertFalse( Culprit::busy() );
	}

	public function test_when_rolling_back_everything_does_not_fix_it_nothing_is_blamed(): void {
		list( $culprit, $run ) = $this->setup_batch( array( 'a', 'b' ), 'not-in-the-batch' );
		$this->write_plugin( 'a', '1.2' );

		$culprit->start( $run, 0 );
		$state = $culprit->run_all();

		$this->assertSame( 'not_in_batch', $state['result'] );
		$this->assertSame( '1.2', $this->version( 'a' ) );
		$this->assertSame( '1.2', $this->version( 'b' ) );
	}

	public function test_aborting_puts_the_new_versions_back(): void {
		list( $culprit, $run ) = $this->setup_batch( array( 'a', 'b', 'c', 'd' ), 'd' );
		$culprit->start( $run, 0 );
		$culprit->step();
		$this->assertSame( '1.1', $this->version( 'a' ) );

		$state = $culprit->abort();

		$this->assertSame( 'aborted', $state['result'] );
		foreach ( array( 'a', 'b', 'c', 'd' ) as $slug ) {
			$this->assertSame( '1.2', $this->version( $slug ) );
		}
		$this->assertTrue( $culprit->abort() instanceof \WP_Error );
	}

	public function test_one_updated_item_is_not_searched_and_two_searches_do_not_overlap(): void {
		list( $culprit, $run ) = $this->setup_batch( array( 'a' ), 'a' );
		$this->assertSame( 'axle_smoke_test_culprit_few', $culprit->start( $run, 0 )->get_error_code() );

		list( $culprit, $run ) = $this->setup_batch( array( 'x', 'y' ), 'y' );
		$culprit->start( $run, 0 );
		$this->assertSame( 'axle_smoke_test_culprit_busy', $culprit->start( $run, 0 )->get_error_code() );
	}
}

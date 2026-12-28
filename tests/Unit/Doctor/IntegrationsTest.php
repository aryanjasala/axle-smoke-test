<?php
/**
 * Tests for Site Health, abilities, privacy, the schedule and results.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Abilities;
use AryanX\Axle\SmokeTest\Doctor\Alerts;
use AryanX\Axle\SmokeTest\Doctor\Autoload;
use AryanX\Axle\SmokeTest\Doctor\Compare\Library;
use AryanX\Axle\SmokeTest\Doctor\Checks\Check;
use AryanX\Axle\SmokeTest\Doctor\Checks\Context;
use AryanX\Axle\SmokeTest\Doctor\Checks\Registry;
use AryanX\Axle\SmokeTest\Doctor\Fixes;
use AryanX\Axle\SmokeTest\Doctor\Health\SiteHealth;
use AryanX\Axle\SmokeTest\Doctor\History;
use AryanX\Axle\SmokeTest\Doctor\Hosts;
use AryanX\Axle\SmokeTest\Doctor\PhpReleases;
use AryanX\Axle\SmokeTest\Doctor\Privacy;
use AryanX\Axle\SmokeTest\Doctor\Result;
use AryanX\Axle\SmokeTest\Doctor\Runner;
use AryanX\Axle\SmokeTest\Doctor\Sampler;
use AryanX\Axle\SmokeTest\Doctor\Scheduler;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class IntegrationsTest extends DoctorTestCase {

	private Settings $settings;
	private History $history;
	private Registry $registry;
	private Runner $runner;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = new Settings();
		$this->history  = new History( new Alerts( $this->settings ) );
		$this->registry = new Registry();
		$this->runner   = new Runner( $this->settings, $this->registry, new Hosts( $this->settings, array( 'software' => 'nginx' ) ), new Sampler( $this->settings ), new Autoload(), new PhpReleases(), $this->history );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
	}

	private function report(): array {
		return array(
			'time'    => 100,
			'host'    => array( 'id' => 'docker', 'label' => 'Docker' ),
			'sapi'    => 'web',
			'counts'  => array( 'critical' => 1 ),
			'results' => array(
				'opcache_coverage' => array(
					'id'       => 'opcache_coverage',
					'group'    => 'opcache',
					'label'    => 'OPcache coverage',
					'status'   => 'critical',
					'summary'  => 'OPcache is skipping wp-content',
					'value'    => 'Core cached, wp-content not cached',
					'expected' => 'Core and wp-content cached',
					'why'      => 'Because.',
					'details'  => array( 'line' ),
					'data'     => array(),
					'inferred' => false,
				),
			),
			'slow_queries' => array(
				'threshold_ms' => 50,
				'probed'       => array( 'https://example.com/' ),
				'digests'      => array(
					array( 'sql' => 'SELECT ?', 'component' => 'core', 'calls' => 3, 'total_ms' => 1.5, 'max_ms' => 0.9 ),
					array( 'sql' => 'SELECT * FROM t', 'component' => 'plugin:x', 'calls' => 1, 'total_ms' => 0.5, 'max_ms' => 0.5 ),
				),
			),
		);
	}

	public function test_site_health_tests_are_filtered_and_prefixed(): void {
		Functions\when( 'get_bloginfo' )->justReturn( '6.6.2' );
		$this->assertContains( 'opcache_enabled', SiteHealth::tests() );

		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		$this->assertNotContains( 'opcache_enabled', SiteHealth::tests() );

		Filters\expectApplied( 'axle_smoke_test_doctor_site_health_tests' )->once()->andReturn( array( 'php_branch', 'no_such_check' ) );
		$tests = ( new SiteHealth( $this->runner, $this->history, $this->registry ) )->add_tests( array( 'direct' => array( 'core' => array() ) ) );

		$this->assertSame( array( 'core', 'axle_smoke_test_doctor_php_branch', 'axle_smoke_test_doctor_timing' ), array_keys( $tests['direct'] ) );
		$this->assertSame( 'PHP support', $tests['direct']['axle_smoke_test_doctor_php_branch']['label'] );
	}

	public function test_site_health_maps_a_result(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_checks' )->andReturnUsing(
			static function ( $checks ) {
				return array( 'fs_uploads_php' => $checks['fs_uploads_php'] );
			}
		);
		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => '/nowhere' ) );
		Functions\when( 'get_filesystem_method' )->justReturn( 'direct' );
		Functions\when( 'wp_is_writable' )->justReturn( true );
		$health = new SiteHealth( new Runner( $this->settings, new Registry(), new Hosts( $this->settings, array() ), new Sampler( $this->settings ), new Autoload(), new PhpReleases(), $this->history ), $this->history, new Registry() );

		$result = $health->run( 'fs_uploads_php' );

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'axle_smoke_test_doctor_fs_uploads_php', $result['test'] );
		$this->assertSame( 'Security', $result['badge']['label'] );
		$this->assertStringContainsString( '#ard-check-fs_uploads_php', $result['actions'] );
	}

	private function cache_scan( string $answered ): array {
		return array(
			'time'  => 100,
			'pages' => array(
				array(
					'url'      => 'https://example.com/',
					'status'   => 200,
					'via'      => 'public',
					'cold_ms'  => 200,
					'warm_ms'  => 30,
					'cold'     => 'miss',
					'answered' => $answered,
					'by'       => array( 'Cloudflare' ),
					'signals'  => array( 'cf-cache-status: ' . strtoupper( $answered ) ),
					'dynamic'  => false,
					'blockers' => 'hit' === $answered ? array() : array(
						array(
							'type'     => 'cookie',
							'severity' => 'blocks',
							'names'    => array( 'a' ),
							'detail'   => 'The page sets a cookie for a visitor who is not logged in: a.',
						),
					),
					'cookies'  => array(),
					'trace'    => null,
					'error'    => '',
				),
			),
		);
	}

	public function test_site_health_reads_the_last_page_cache_test_and_sends_no_request(): void {
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		Functions\expect( 'wp_remote_get' )->never();
		$this->assertContains( 'page_cache', SiteHealth::tests() );
		$health = new SiteHealth( $this->runner, $this->history, $this->registry );

		$none = $health->run( 'page_cache' );
		$this->assertSame( 'good', $none['status'] );
		$this->assertSame( 'The page cache has not been tested yet', $none['label'] );

		$this->options['axle_smoke_test_doctor_page_cache'] = $this->cache_scan( 'miss' );
		$bad                                              = $health->run( 'page_cache' );
		$this->assertSame( 'critical', $bad['status'] );
		$this->assertSame( 'axle_smoke_test_doctor_page_cache', $bad['test'] );
		$this->assertStringContainsString( '#ard-check-page_cache', $bad['actions'] );

		$this->options['axle_smoke_test_doctor_page_cache'] = $this->cache_scan( 'hit' );
		$this->assertSame( 'good', $health->run( 'page_cache' )['status'] );
	}

	public function test_the_page_cache_ability_returns_the_last_test_or_says_there_is_none(): void {
		$abilities = $this->abilities();
		$empty     = $abilities->get_page_cache();
		$this->assertFalse( $empty['tested'] );
		$this->assertSame( array(), $empty['pages'] );

		$this->options['axle_smoke_test_doctor_page_cache'] = $this->cache_scan( 'miss' );
		$last                                             = $abilities->get_page_cache( array() );
		$this->assertTrue( $last['tested'] );
		$this->assertSame( 'critical', $last['status'] );
		$this->assertSame( 'cookie (a)', $last['pages'][0]['stops'] );
		$this->assertSame( '0 of 1 pages answered from a cache', $last['value'] );

		Filters\expectApplied( 'axle_smoke_test_doctor_page_cache_enabled' )->once()->andReturn( false );
		$this->assertFalse( $abilities->get_page_cache( array( 'refresh' => true ) )['tested'] );
	}

	public function test_the_run_checks_ability_stores_nothing(): void {
		$asked = array();
		Functions\when( 'wp_generate_password' )->justReturn( 'token' );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value, $url = '' ) {
				return $url . '?' . $key . '=' . $value;
			}
		);
		Functions\when( 'add_option' )->alias(
			static function ( $name, $value ) use ( &$asked ) {
				$asked[] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'wp_remote_post' )->justReturn( array() );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( (string) json_encode( $this->report() ) );
		$this->options[ History::REPORT ]    = $this->report();
		$this->options[ History::SNAPSHOTS ] = array( $this->report() );
		$before                              = $this->options;

		$result = ( new Abilities( new Runner( $this->settings, new Registry(), new Hosts( $this->settings, array() ), new Sampler( $this->settings ), new Autoload(), new PhpReleases(), $this->history ), $this->history, new Fixes(), new Hosts( $this->settings, array() ), new Registry(), new Library() ) )->run_checks();

		$this->assertSame( 'opcache_coverage', $result['results'][0]['id'] );
		$this->assertFalse( $asked[0]['args']['save'], 'The ability asks for a run that is not stored.' );
		$this->assertSame( $before[ History::REPORT ], $this->options[ History::REPORT ] );
		$this->assertSame( $before[ History::SNAPSHOTS ], $this->options[ History::SNAPSHOTS ] );
	}

	public function test_a_refreshed_page_cache_test_through_an_ability_is_not_kept(): void {
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'esc_url_raw' )->returnArg();
		Filters\expectApplied( 'axle_smoke_test_doctor_page_cache_urls' )->once()->andReturn( array() );
		$this->options['axle_smoke_test_doctor_page_cache'] = $this->cache_scan( 'miss' );
		$before                                           = $this->options['axle_smoke_test_doctor_page_cache'];

		$fresh = $this->abilities()->get_page_cache( array( 'refresh' => true ) );

		$this->assertTrue( $fresh['tested'] );
		$this->assertSame( $before, $this->options['axle_smoke_test_doctor_page_cache'] );
	}

	public function test_debug_information_lists_the_latest_report(): void {
		$health = new SiteHealth( $this->runner, $this->history, $this->registry );
		$empty  = $health->debug_information( array() );
		$this->assertArrayHasKey( 'none', $empty['axle-smoke-test-doctor']['fields'] );

		$this->options[ History::REPORT ] = $this->report();
		$info                             = $health->debug_information( array() );
		$this->assertSame( 'Docker', $info['axle-smoke-test-doctor']['fields']['host']['value'] );
		$this->assertSame( 'Critical: Core cached, wp-content not cached', $info['axle-smoke-test-doctor']['fields']['opcache_coverage']['value'] );
	}

	private function abilities(): Abilities {
		return new Abilities( $this->runner, $this->history, new Fixes(), new Hosts( $this->settings, array( 'files' => array( '/.dockerenv' ), 'software' => 'Apache' ) ), $this->registry, new Library() );
	}

	public function test_a_full_run_for_an_ability_changes_no_option(): void {
		$check = new class() implements Check {
			public function id(): string {
				return 'page_cache_reader';
			}

			public function group(): string {
				return 'php';
			}

			public function label(): string {
				return 'Reader';
			}

			public function needs_web(): bool {
				return false;
			}

			public function per_site(): bool {
				return false;
			}

			public function run( Context $context ): ?\AryanX\Axle\SmokeTest\Doctor\Result {
				$context->get( 'page_cache' );

				return null;
			}
		};
		Filters\expectApplied( 'axle_smoke_test_doctor_checks' )->andReturn( array( $check ) );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_theme_root' )->justReturn( '/var/www/html/wp-content/themes' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_generate_password' )->justReturn( 'token' );
		Functions\when( 'wp_remote_get' )->justReturn( array( 'code' => 200, 'headers' => array() ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_headers' )->alias( static fn( $r ) => $r['headers'] );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $name ) => $r['headers'][ $name ] ?? '' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value, $url ) {
				return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value;
			}
		);
		$before = $this->options;

		$this->runner->run_local(
			array(
				'source' => 'ability',
				'save'   => false,
				'sapi'   => 'web',
			)
		);

		$this->assertSame( $before, $this->options, 'A run an ability asked for stores nothing.' );
	}

	public function test_abilities_register_only_with_the_api(): void {
		$abilities = $this->abilities();
		Actions\expectAdded( 'wp_abilities_api_init' )->never();
		$abilities->register();

		Functions\when( 'wp_register_ability' )->justReturn( true );
		Actions\expectAdded( 'wp_abilities_api_init' )->once();
		$abilities->register();
	}

	public function test_abilities_have_the_right_annotations(): void {
		$registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( $name, $args ) use ( &$registered ) {
				$registered[ $name ] = $args;
			}
		);
		$this->abilities()->register_abilities();

		$this->assertSame( array( 'axle-smoke-test/doctor-run-checks', 'axle-smoke-test/doctor-get-report', 'axle-smoke-test/doctor-list-slow-queries', 'axle-smoke-test/doctor-get-page-cache', 'axle-smoke-test/doctor-get-fix', 'axle-smoke-test/doctor-export-report', 'axle-smoke-test/doctor-list-imported-reports', 'axle-smoke-test/doctor-compare-reports' ), array_keys( $registered ) );
		$this->assertTrue( $registered['axle-smoke-test/doctor-run-checks']['meta']['annotations']['readonly'] );
		$this->assertTrue( $registered['axle-smoke-test/doctor-get-fix']['meta']['mcp']['public'] );
		foreach ( array( 'export-report', 'list-imported-reports', 'compare-reports', 'get-page-cache' ) as $name ) {
			$this->assertTrue( $registered[ 'axle-smoke-test/doctor-' . $name ]['meta']['annotations']['readonly'], $name );
		}
		foreach ( $registered as $name => $args ) {
			$this->assertTrue( $args['meta']['annotations']['readonly'], $name );
		}
	}

	public function test_ability_permission_uses_the_filtered_capability(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_capability' )->once()->andReturn( 'manage_network' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_network' )->andReturn( false );

		$this->assertFalse( Abilities::can() );
	}

	public function test_get_report_list_slow_queries_and_get_fix(): void {
		$abilities = $this->abilities();
		$empty     = $abilities->get_report();
		$this->assertSame( 0, $empty['time'] );

		$this->options[ History::REPORT ] = $this->report();
		$report                           = $abilities->get_report();
		$this->assertSame( 'Docker', $report['host'] );
		$this->assertSame( 'opcache_coverage', $report['results'][0]['id'] );

		$slow = $abilities->list_slow_queries( array( 'limit' => 1 ) );
		$this->assertCount( 1, $slow['queries'] );
		$this->assertSame( array( 'https://example.com/' ), $slow['pages'] );

		$fix = $abilities->get_fix( array( 'check' => 'opcache_coverage', 'host' => 'pressable' ) );
		$this->assertSame( 'Pressable', $fix['host'] );
		$this->assertStringContainsString( 'OPcache is skipping wp-content', $fix['ticket'] );

		$apache = $abilities->get_fix( array( 'check' => 'opcache_coverage' ) );
		$this->assertSame( 'Docker', $apache['host'] );
		$this->assertStringContainsString( 'apachectl', implode( ' ', $apache['steps'] ) );

		$this->assertInstanceOf( \WP_Error::class, $abilities->get_fix( array( 'check' => 'nope' ) ) );
	}

	public function test_privacy_exports_and_erases_a_recipient(): void {
		Functions\when( 'wp_add_privacy_policy_content' )->justReturn( true );
		$this->options[ Settings::OPTION ] = array( 'recipients' => 'ops@example.com, sam@example.com' );
		$privacy                           = new Privacy( $this->settings );

		$export = $privacy->export( 'Sam@example.com' );
		$this->assertCount( 1, $export['data'] );
		$this->assertCount( 0, $privacy->export( 'nobody@example.com' )['data'] );

		$erase = $privacy->erase( 'sam@example.com' );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertSame( 'ops@example.com', $this->options[ Settings::OPTION ]['recipients'] );
		$this->assertFalse( $privacy->erase( 'sam@example.com' )['items_removed'] );
	}

	public function test_scheduler_schedules_on_the_main_site_only(): void {
		Functions\when( 'is_main_site' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->never();
		( new Scheduler( $this->runner ) )->schedule();
	}

	public function test_scheduler_adds_the_daily_event(): void {
		Functions\when( 'is_main_site' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'daily', Scheduler::HOOK );
		( new Scheduler( $this->runner ) )->schedule();
	}

	public function test_result_from_array_is_strict(): void {
		$result = Result::from_array(
			array(
				'id'      => 'x',
				'status'  => 'broken',
				'details' => array( 'a', array( 'b' ), 3 ),
				'value'   => array( 'not a string' ),
			)
		);

		$this->assertSame( 'info', $result->status );
		$this->assertSame( array( 'a', '3' ), $result->details );
		$this->assertSame( '', $result->value );
		$this->assertSame( 2, Result::rank( 'critical' ) );
		$this->assertSame( 0, Result::rank( 'info' ) );
		$this->assertSame( 'Recommended', Result::status_label( 'recommended' ) );
	}
}

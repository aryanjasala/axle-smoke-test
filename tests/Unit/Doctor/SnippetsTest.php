<?php
/**
 * Tests for the structured settings fixes.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Snippets;
use Brain\Monkey\Filters;

final class SnippetsTest extends DoctorTestCase {

	private function data(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/doctor/snippets.json' ), true );
	}

	private function plan( string $check, array $data, array $host, array $env = array(), string $status = 'recommended' ): ?array {
		return Snippets::plan(
			array(
				'id'     => $check,
				'status' => $status,
				'data'   => $data,
			),
			$host,
			$env + array(
				'data' => $this->data(),
				'sapi' => 'fpm-fcgi',
			)
		);
	}

	public function test_directives_for_each_check(): void {
		$cur = array(
			'opcache.memory_consumption'      => '128',
			'opcache.interned_strings_buffer' => '8',
			'memory_limit'                    => '128M',
			'post_max_size'                   => '8M',
			'upload_max_filesize'             => '64M',
		);

		$this->assertSame( array( 'opcache.memory_consumption' => '256' ), Snippets::directives( 'opcache_memory', array(), $cur ) );
		$this->assertSame( array( 'opcache.interned_strings_buffer' => '16' ), Snippets::directives( 'opcache_strings', array(), $cur ) );
		$this->assertSame( array( 'opcache.max_accelerated_files' => '20000' ), Snippets::directives( 'opcache_keys', array( 'data' => array( 'suggested' => 20000 ) ), $cur ) );
		$this->assertSame( array( 'memory_limit' => '256M' ), Snippets::directives( 'php_memory', array(), $cur ) );
		$this->assertSame( array( 'post_max_size' => '64M' ), Snippets::directives( 'php_uploads', array(), $cur ) );
		$this->assertSame( array( 'max_input_vars' => '5000' ), Snippets::directives( 'php_input_vars', array( 'data' => array( 'suggested' => 5000 ) ), $cur ) );
		$this->assertSame( array(), Snippets::directives( 'cron_mode', array(), $cur ) );
	}

	public function test_a_system_setting_goes_only_in_the_php_configuration(): void {
		$plan = $this->plan(
			'opcache_memory',
			array(),
			array( 'id' => 'nginx', 'type' => 'server', 'server' => 'nginx' ),
			array(
				'current' => array( 'opcache.memory_consumption' => '128' ),
				'access'  => array( 'opcache.memory_consumption' => 4 ),
			)
		);

		$this->assertSame( 'files', $plan['policy'] );
		$this->assertSame( array( 'php_ini' ), array_column( $plan['targets'], 'id' ), 'A system setting cannot go in .user.ini or Nginx' );
		$this->assertSame( 'opcache.memory_consumption = 256', $plan['targets'][0]['snippet'] );
		$this->assertStringContainsString( 'opcache.memory_consumption = 128', $plan['targets'][0]['rollback'] );
		$this->assertStringContainsString( 'systemctl reload', $plan['restart'] );
	}

	public function test_a_per_directory_setting_gets_htaccess_and_nginx_lines(): void {
		$env = array(
			'current' => array( 'memory_limit' => '64M' ),
			'access'  => array( 'memory_limit' => 7 ),
		);

		$apache = $this->plan( 'php_memory', array(), array( 'id' => 'apache', 'type' => 'server', 'server' => 'apache' ), $env + array( 'sapi' => 'apache2handler' ) );
		$this->assertSame( array( 'php_ini', 'htaccess' ), array_column( $apache['targets'], 'id' ) );
		$this->assertSame( 'php_value memory_limit 256M', $apache['targets'][1]['snippet'] );

		$nginx = $this->plan( 'php_memory', array(), array( 'id' => 'nginx', 'type' => 'server', 'server' => 'nginx' ), $env );
		$this->assertSame( 'fastcgi_param PHP_VALUE "memory_limit=256M";', $nginx['targets'][2]['snippet'] );
	}

	public function test_hosts_that_forbid_changes_get_words_not_a_snippet(): void {
		foreach ( array( 'wpengine', 'pressable', 'wpcom', 'vip', 'pantheon', 'flywheel' ) as $id ) {
			$plan = $this->plan( 'php_memory', array(), array( 'id' => $id, 'type' => 'managed', 'server' => 'nginx' ), array( 'current' => array( 'memory_limit' => '64M' ) ) );
			$this->assertSame( 'support', $plan['policy'], $id );
			$this->assertSame( array(), $plan['targets'], $id );
			$this->assertNotSame( '', $plan['note'], $id );
		}
	}

	public function test_panel_hosts_name_the_panel_and_some_have_no_files(): void {
		$cpanel = $this->plan( 'php_memory', array(), array( 'id' => 'cpanel', 'type' => 'panel', 'server' => 'apache' ), array( 'current' => array( 'memory_limit' => '64M' ) ) );
		$this->assertSame( 'panel', $cpanel['policy'] );
		$this->assertStringContainsString( 'Select PHP Version', $cpanel['panel'] );
		$this->assertNotEmpty( $cpanel['targets'] );

		$cloudways = $this->plan( 'php_memory', array(), array( 'id' => 'cloudways', 'type' => 'managed', 'server' => 'nginx' ), array( 'current' => array( 'memory_limit' => '64M' ) ) );
		$this->assertSame( 'panel', $cloudways['policy'] );
		$this->assertSame( array(), $cloudways['targets'] );
		$this->assertStringContainsString( 'PHP-FPM Settings', $cloudways['panel'] );

		$ddev = $this->plan( 'php_memory', array(), array( 'id' => 'ddev', 'type' => 'local', 'server' => 'nginx' ), array( 'current' => array( 'memory_limit' => '64M' ) ) );
		$this->assertStringContainsString( '.ddev/php', $ddev['targets'][0]['file'] );
	}

	public function test_every_host_in_the_data_is_a_known_host(): void {
		$known = array_keys( \AryanX\Axle\SmokeTest\Doctor\Hosts::detectors() );
		foreach ( array_keys( $this->data()['hosts'] ) as $id ) {
			$this->assertContains( $id, $known );
		}
	}

	public function test_no_plan_for_a_good_check_or_one_without_a_setting(): void {
		$this->assertNull( $this->plan( 'php_memory', array(), array( 'id' => 'nginx' ), array( 'current' => array( 'memory_limit' => '64M' ) ), 'good' ) );
		$this->assertNull( $this->plan( 'cron_mode', array(), array( 'id' => 'nginx' ) ) );
	}

	public function test_values_compare_the_way_php_reads_them(): void {
		$this->assertTrue( Snippets::same( 'memory_limit', '256M', '268435456' ) );
		$this->assertTrue( Snippets::same( 'opcache.memory_consumption', '256', '256' ) );
		$this->assertTrue( Snippets::same( 'display_errors', 'Off', '0' ) );
		$this->assertTrue( Snippets::same( 'display_errors', '', '0' ) );
		$this->assertFalse( Snippets::same( 'display_errors', '1', '0' ) );
		$this->assertFalse( Snippets::same( 'memory_limit', '128M', '256M' ) );
	}

	public function test_verify_reads_the_live_value(): void {
		$plan = array( 'directives' => array( array( 'key' => 'precision', 'value' => (string) ini_get( 'precision' ) ), array( 'key' => 'precision', 'value' => '99' ) ) );
		$rows = Snippets::verify( $plan );

		$this->assertTrue( $rows[0]['applied'] );
		$this->assertFalse( $rows[1]['applied'] );
	}

	public function test_the_directives_filter_can_change_a_value(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_snippet_directives' )->once()->andReturn( array( 'memory_limit' => '1G' ) );
		$this->assertSame( array( 'memory_limit' => '1G' ), Snippets::directives( 'php_memory', array(), array( 'memory_limit' => '64M' ) ) );
	}

	public function test_the_plan_filter_can_change_the_plan(): void {
		Filters\expectApplied( 'axle_smoke_test_doctor_snippet_plan' )->once()->andReturnUsing(
			static function ( $plan ) {
				$plan['note'] = 'Changed';

				return $plan;
			}
		);
		$plan = $this->plan( 'php_memory', array(), array( 'id' => 'kinsta', 'type' => 'panel' ), array( 'current' => array( 'memory_limit' => '64M' ) ) );

		$this->assertSame( 'Changed', $plan['note'] );
	}
}

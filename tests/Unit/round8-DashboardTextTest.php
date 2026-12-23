<?php
/**
 * Two Dashboards that differ only in widgets and notices must compare as the same page.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Analyzer;
use AryanX\Axle\SmokeTest\Structure;
use AryanX\Axle\SmokeTest\Verdict;
use Brain\Monkey\Filters;

final class round8_DashboardTextTest extends SmokeTestCase {

	private function dashboard( string $notice, string $widgets ): string {
		return '<!doctype html><html><head><title>Dashboard</title></head><body class="wp-admin wp-core-ui index-php">'
			. '<div id="adminmenu"><a href="index.php">Dashboard</a> <a href="edit.php">Posts</a> <a href="upload.php">Media</a> <a href="plugins.php">Plugins</a> <a href="users.php">Users</a> <a href="options-general.php">Settings</a></div>'
			. '<div class="wrap"><h1>Dashboard</h1>' . $notice
			. '<div id="dashboard-widgets-wrap"><div class="postbox"><h2>News</h2><p>' . $widgets . '</p></div></div></div></body></html>';
	}

	private function result( string $html ): array {
		$signals = Analyzer::analyse( $html, 'https://example.com/wp-admin/' );

		return array(
			'tier'             => 'server',
			'http_status'      => 200,
			'text_fingerprint' => $signals['fingerprint'],
			'meta'             => array(
				'kind'       => 'html',
				'text_bytes' => $signals['text_bytes'],
				'text_scope' => $signals['text_scope'],
				'structure'  => Structure::analyse( $html ),
			),
		);
	}

	public function test_widgets_and_notices_do_not_count_as_a_text_change(): void {
		$words = implode( ' ', array_map( static fn( $i ) => 'headline' . $i, range( 1, 900 ) ) );
		$base  = $this->result( $this->dashboard( '<div class="notice notice-warning"><p>Update available.</p></div>', $words ) );
		$now   = $this->result( $this->dashboard( '', 'The feed could not be loaded.' ) );

		$verdict = Verdict::evaluate(
			$now,
			$base,
			array(
				'text'   => 0.6,
				'layout' => 40,
				'blank'  => 40,
			)
		);

		$this->assertSame( array(), $verdict['reasons'] );
	}

	public function test_a_baseline_that_counted_widgets_is_not_compared_on_text(): void {
		$now          = $this->result( $this->dashboard( '', 'Quiet.' ) );
		$base         = $now['meta']['structure'];
		$base['text'] = 12000;
		unset( $base['text_scope'] );

		$this->assertSame( array(), Structure::compare( $now['meta']['structure'], $base ) );
	}

	public function test_a_front_end_page_is_still_compared_on_all_its_text(): void {
		$html = '<html><body class="page"><div class="notice">Sale today</div></body></html>';

		$this->assertSame( 'Sale today', Analyzer::comparable_text( $html )['text'] );
		$this->assertSame( '', Analyzer::comparable_text( $html )['scope'] );
	}

	public function test_the_ignored_parts_can_be_filtered(): void {
		Filters\expectApplied( 'axle_smoke_test_admin_text_ignore' )->andReturn( array( '.mine' ) );
		$html = '<html><body class="wp-admin"><div class="notice">Kept</div><div class="mine">Dropped</div></body></html>';

		$this->assertSame( 'Kept', Analyzer::comparable_text( $html )['text'] );
	}
}

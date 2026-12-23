<?php
/**
 * Tests for where backups are kept and found.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Backups;
use Brain\Monkey\Functions;

final class BackupsLocationTest extends SmokeTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( str_repeat( 'a', 32 ) );
		Functions\when( 'trailingslashit' )->alias(
			static function ( $path ) {
				return rtrim( $path, '/' ) . '/';
			}
		);
	}

	public function test_backups_are_written_under_uploads_only(): void {
		$this->assertSame( WP_CONTENT_DIR . '/uploads/axle-smoke-test-' . str_repeat( 'a', 32 ) . '/backups', Backups::dir() );
	}

	public function test_older_folders_in_wp_content_are_still_read(): void {
		$legacy = Backups::legacy_dirs();
		$this->assertSame( WP_CONTENT_DIR . '/axle-smoke-test-' . str_repeat( 'a', 32 ) . '/backups', $legacy[0] );
		$this->assertSame( WP_CONTENT_DIR . '/axle-smoke-test/backups', $legacy[1] );

		mkdir( $legacy[0], 0777, true );
		file_put_contents( $legacy[0] . '/shop.zip', 'zip' );
		try {
			$this->assertSame( $legacy[0] . '/shop.zip', Backups::path( array( 'file' => 'shop.zip' ) ) );
			$this->assertSame( Backups::dir() . '/other.zip', Backups::path( array( 'file' => 'other.zip' ) ) );
		} finally {
			unlink( $legacy[0] . '/shop.zip' );
			rmdir( $legacy[0] );
			rmdir( dirname( $legacy[0] ) );
		}
	}
}

<?php
/**
 * Tests for the git part of the code fingerprint.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Fingerprint;

final class FingerprintTest extends SmokeTestCase {

	/** @var string */
	private $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/axle-smoke-fp-' . uniqid();
		mkdir( $this->dir . '/.git/refs/heads', 0777, true );
		file_put_contents( $this->dir . '/.git/HEAD', "ref: refs/heads/main\n" );
		file_put_contents( $this->dir . '/.git/refs/heads/main', "aaaa\n" );
	}

	protected function tearDown(): void {
		( new \WP_Filesystem_Base() )->delete( $this->dir, true );
		parent::tearDown();
	}

	public function test_a_fast_forward_pull_changes_the_fingerprint(): void {
		$head   = $this->dir . '/.git/HEAD';
		$before = Fingerprint::git_parts( $head );
		$this->assertArrayHasKey( 'git-ref:' . $this->dir . '/.git/refs/heads/main', $before );

		// A pull moves the branch file and leaves HEAD alone.
		file_put_contents( $this->dir . '/.git/refs/heads/main', "bbbb\n" );
		$after = Fingerprint::git_parts( $head );

		$this->assertSame( $before[ 'git:' . $head ], $after[ 'git:' . $head ] );
		$this->assertSame( array( 'git-ref:' . $this->dir . '/.git/refs/heads/main' ), Fingerprint::diff( $before, $after ) );
	}

	public function test_packed_refs_count_and_a_missing_head_gives_nothing(): void {
		file_put_contents( $this->dir . '/.git/packed-refs', "aaaa refs/heads/main\n" );
		$this->assertArrayHasKey( 'git-packed:' . $this->dir . '/.git', Fingerprint::git_parts( $this->dir . '/.git/HEAD' ) );
		$this->assertSame( array(), Fingerprint::git_parts( $this->dir . '/nope/HEAD' ) );
	}

	public function test_a_ref_outside_the_git_folder_is_ignored(): void {
		file_put_contents( $this->dir . '/.git/HEAD', "ref: ../../secret\n" );
		$this->assertSame( array( 'git:' . $this->dir . '/.git/HEAD' ), array_keys( Fingerprint::git_parts( $this->dir . '/.git/HEAD' ) ) );
	}
}

<?php
/**
 * Tests for the WP-CLI synopses.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

/**
 * Checks the flags the commands declare.
 */
final class CliFlagsTest extends \PHPUnit\Framework\TestCase {

	public function test_no_command_declares_a_flag_wp_cli_keeps_for_itself(): void {
		// WP-CLI's global parameters: it takes these flags itself and never passes them to a command.
		$global = array( 'path', 'url', 'ssh', 'ssh-args', 'http', 'blog', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'alias', 'assume-https' );
		$clashes = array();
		foreach ( array_merge( (array) glob( dirname( __DIR__, 2 ) . '/src/Cli/*.php' ), (array) glob( dirname( __DIR__, 2 ) . '/src/Doctor/Cli/*.php' ) ) as $file ) {
			preg_match_all( '/^\s*\*\s\[?--(?:no-)?([a-z][a-z0-9-]*)/m', (string) file_get_contents( (string) $file ), $flags );
			foreach ( array_intersect( $flags[1], $global ) as $flag ) {
				$clashes[] = basename( (string) $file ) . ': --' . $flag;
			}
		}

		$this->assertSame( array(), $clashes );
	}
}

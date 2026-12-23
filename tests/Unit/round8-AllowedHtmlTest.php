<?php
/**
 * The list wp_kses() gets covers what the display helpers print.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Tests\Unit;

use AryanX\Axle\SmokeTest\Admin\Display;
use Brain\Monkey\Functions;

/**
 * Nothing the helpers print may be stripped at output.
 */
final class Round8_AllowedHtmlTest extends TestCase {

	public function test_every_tag_and_attribute_of_badge_and_time_is_allowed(): void {
		Functions\when( 'human_time_diff' )->justReturn( '1 hour' );
		Functions\when( 'wp_date' )->justReturn( '1 January 2026' );
		Functions\when( 'get_option' )->justReturn( 'Y' );

		$html = Display::badge( 'red' ) . Display::badge( '', 'queued' ) . Display::time( '2026-01-01 00:00:00' ) . Display::time( '' );
		preg_match_all( '/<([a-z]+)([^>]*)>/', $html, $tags, PREG_SET_ORDER );
		$allowed = Display::allowed_html();

		$this->assertNotEmpty( $tags );
		foreach ( $tags as $tag ) {
			$this->assertArrayHasKey( $tag[1], $allowed );
			preg_match_all( '/ ([a-z-]+)=/', $tag[2], $attributes );
			foreach ( $attributes[1] as $attribute ) {
				$this->assertArrayHasKey( $attribute, $allowed[ $tag[1] ] );
			}
		}
	}
}

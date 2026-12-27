<?php
/**
 * The few HTML tags the screens build themselves, for late escaping.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what wp_kses lets through where a helper returns a small piece of
 * markup: a time, a badge, an Undo link.
 */
final class Html {

	/**
	 * Allowed tags and attributes.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		return array(
			'span' => array(
				'class' => true,
			),
			'time' => array(
				'class'    => true,
				'datetime' => true,
				'title'    => true,
			),
			'a'    => array(
				'href'  => true,
				'class' => true,
			),
		);
	}

	/**
	 * Writes a file body to the download, untouched.
	 *
	 * @param string $body File contents.
	 */
	public static function output( string $body ): void {
		$out = fopen( 'php://output', 'w' );
		if ( $out ) {
			fwrite( $out, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- php://output, not a file.
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output, not a file.
		}
	}
}

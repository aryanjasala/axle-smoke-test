<?php
/**
 * Stand-ins for the WP-CLI pieces the commands use, so they run in unit tests.
 *
 * @package AryanX\Axle\SmokeTest
 */

// phpcs:ignoreFile

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		/**
		 * Records what a command printed. error() throws, as the real one exits.
		 */
		class WP_CLI {
			/** @var string[] */
			public static $lines = array();

			public static function reset() {
				self::$lines = array();
			}

			public static function line( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function log( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function print_value( $value, $args = array() ) {
				self::$lines[] = (string) json_encode( $value );
			}

			public static function success( $message ) {
				self::$lines[] = 'Success: ' . $message;
			}

			public static function warning( $message ) {
				self::$lines[] = 'Warning: ' . $message;
			}

			public static function error( $message ) {
				throw new \RuntimeException( (string) $message );
			}
		}
	}
}

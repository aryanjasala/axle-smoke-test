<?php
/**
 * Whether the object cache keeps a value from one request to the next.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the object cache keeps a value from one request to the next.
 */
final class ObjectCacheRoundtrip extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'object_cache_roundtrip';
	}

	/**
	 * The group the check is listed under.
	 *
	 * @return string
	 */
	public function group(): string {
		return 'object_cache';
	}

	/**
	 * The check's name on the screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Object cache roundtrip', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'A drop-in can be installed while Redis or Memcached is down. Many drop-ins then quietly fall back to memory that lasts one request, so the site runs as if it had no object cache, and slower than before, with nothing in the logs.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result
	 */
	public function run( Context $context ): Result {
		$cache = $context->arr( 'object_cache' );
		if ( empty( $cache['persistent'] ) ) {
			return $this->result(
				Result::INFO,
				__( 'Not persistent: each request starts with an empty object cache', 'axle-smoke-test' ),
				array(
					'value'    => __( 'Not persistent', 'axle-smoke-test' ),
					'expected' => __( 'A value written in one request is there in the next', 'axle-smoke-test' ),
				)
			);
		}

		$roundtrip = $context->arr( 'roundtrip' );
		if ( empty( $roundtrip['tested'] ) ) {
			return $this->result(
				Result::INFO,
				__( 'The roundtrip could not be tested', 'axle-smoke-test' ),
				array(
					'value'   => __( 'Not tested', 'axle-smoke-test' ),
					'details' => array_filter( array( (string) ( $roundtrip['error'] ?? '' ) ) ),
				)
			);
		}

		$fields = array(
			'expected' => __( 'A value written in one request is there in the next', 'axle-smoke-test' ),
		);

		if ( empty( $roundtrip['found'] ) ) {
			$fields['value'] = __( 'Written in one request, missing in the next', 'axle-smoke-test' );

			return $this->result( Result::CRITICAL, __( 'The object cache forgets everything between requests', 'axle-smoke-test' ), $fields );
		}

		$fields['value'] = __( 'Written in one request, read back in the next', 'axle-smoke-test' );

		return $this->result( Result::GOOD, __( 'The object cache keeps values between requests', 'axle-smoke-test' ), $fields );
	}
}

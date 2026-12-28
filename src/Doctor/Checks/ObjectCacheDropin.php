<?php
/**
 * Which persistent object cache the site uses.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Which persistent object cache the site uses.
 */
final class ObjectCacheDropin extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'object_cache_dropin';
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
		return __( 'Object cache drop-in', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'A persistent object cache (Redis, Memcached) keeps query results between requests. The drop-in in wp-content/object-cache.php decides which one, and its backend settings decide what happens when it fills up.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result
	 */
	public function run( Context $context ): Result {
		$cache = $context->arr( 'object_cache' );

		if ( empty( $cache['dropin'] ) ) {
			return $this->result(
				Result::INFO,
				__( 'No persistent object cache', 'axle-smoke-test' ),
				array(
					'value'   => __( 'None', 'axle-smoke-test' ),
					'details' => array( __( 'Site Health already suggests one when the site is big enough to need it.', 'axle-smoke-test' ) ),
				)
			);
		}

		$name    = '' !== (string) ( $cache['name'] ?? '' ) ? (string) $cache['name'] : __( 'Unknown drop-in', 'axle-smoke-test' );
		$backend = (string) ( $cache['backend'] ?? '' );
		$info    = isset( $cache['info'] ) && is_array( $cache['info'] ) ? $cache['info'] : array();
		$details = array();
		if ( ! empty( $cache['version'] ) ) {
			/* translators: %s: version. */
			$details[] = sprintf( __( 'Version: %s', 'axle-smoke-test' ), $cache['version'] );
		}
		foreach ( $info as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$details[] = $key . ': ' . $value;
			}
		}

		$fields = array(
			'value'   => '' !== $backend ? $name . ' (' . $backend . ')' : $name,
			'details' => $details,
			'data'    => array(
				'name'    => $name,
				'backend' => $backend,
			),
		);

		if ( isset( $info['maxmemory_policy'] ) && 'noeviction' === $info['maxmemory_policy'] ) {
			$fields['expected'] = __( 'An eviction policy such as allkeys-lru', 'axle-smoke-test' );

			return $this->result( Result::RECOMMENDED, __( 'The cache refuses writes when it is full', 'axle-smoke-test' ), $fields );
		}

		if ( empty( $cache['persistent'] ) ) {
			return $this->result( Result::RECOMMENDED, __( 'An object cache drop-in is installed but WordPress does not use it', 'axle-smoke-test' ), $fields );
		}

		/* translators: %s: drop-in name. */
		return $this->result( Result::GOOD, sprintf( __( 'Object cache: %s', 'axle-smoke-test' ), $name ), $fields );
	}
}

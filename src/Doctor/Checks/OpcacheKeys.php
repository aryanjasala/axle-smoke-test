<?php
/**
 * Whether OPcache has a slot for every PHP file.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Whether OPcache has a slot for every PHP file.
 */
final class OpcacheKeys extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'opcache_keys';
	}

	/**
	 * The group the check is listed under.
	 *
	 * @return string
	 */
	public function group(): string {
		return 'opcache';
	}

	/**
	 * The check's name on the screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'OPcache file slots', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'opcache.max_accelerated_files caps how many files OPcache holds. When WordPress, its plugins and theme have more PHP files than that, the rest are compiled again on every request.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result|null
	 */
	public function run( Context $context ): ?Result {
		$opcache = $context->arr( 'opcache' );
		$stats   = $opcache['status']['opcache_statistics'] ?? null;
		if ( ! is_array( $stats ) || empty( $stats['max_cached_keys'] ) ) {
			return null;
		}

		$keys    = (int) ( $stats['num_cached_keys'] ?? 0 );
		$max     = (int) $stats['max_cached_keys'];
		$setting = (int) $context->ini( 'opcache.max_accelerated_files' );
		$files   = $context->get( 'php_files' );
		$pct     = self::percent( $keys, $max );
		$limit   = $context->threshold( 'opcache_keys_pct' );
		$details = array(
			/* translators: %d: number. */
			sprintf( __( 'opcache.max_accelerated_files: %d', 'axle-smoke-test' ), $setting ),
		);
		if ( is_int( $files ) ) {
			/* translators: %d: number of files. */
			$details[] = sprintf( __( 'PHP files under the WordPress folder: %d', 'axle-smoke-test' ), $files );
		}

		$fields = array(
			/* translators: 1: used slots, 2: all slots, 3: percentage. */
			'value'    => sprintf( __( '%1$d of %2$d slots used (%3$s%%)', 'axle-smoke-test' ), $keys, $max, $pct ),
			/* translators: %s: percentage. */
			'expected' => sprintf( __( 'Under %s%%, and more slots than PHP files', 'axle-smoke-test' ), $limit ),
			'details'  => $details,
			'data'     => array(
				'keys'      => $keys,
				'max'       => $max,
				'php_files' => $files,
				'suggested' => is_int( $files ) ? (int) max( 10000, ceil( $files * 1.5 / 1000 ) * 1000 ) : 0,
			),
		);

		if ( is_int( $files ) && $files > $max ) {
			return $this->result( Result::RECOMMENDED, __( 'OPcache has fewer slots than WordPress has PHP files', 'axle-smoke-test' ), $fields );
		}
		if ( $pct >= $limit ) {
			return $this->result( Result::RECOMMENDED, __( 'OPcache file slots are almost full', 'axle-smoke-test' ), $fields );
		}

		return $this->result( Result::GOOD, __( 'OPcache has a slot for every file', 'axle-smoke-test' ), $fields );
	}
}

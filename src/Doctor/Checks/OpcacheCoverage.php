<?php
/**
 * Whether OPcache caches wp-content as well as core.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Asks OPcache whether files this request certainly included are cached: a
 * core file, this plugin's main file, the theme's functions.php and a
 * must-use plugin. Core cached and wp-content not, in two requests in a row,
 * means OPcache is skipping wp-content, and the result says why.
 */
final class OpcacheCoverage extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'opcache_coverage';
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
		return __( 'OPcache coverage', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'OPcache can be on for WordPress core and still skip wp-content, through a blacklist file or a host policy. Then every plugin and theme file is compiled again on each request, which often costs a full second per page while every dashboard says OPcache is on.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result|null
	 */
	public function run( Context $context ): ?Result {
		$opcache = $context->arr( 'opcache' );
		if ( empty( $opcache['loaded'] ) || ( ! empty( $opcache['status'] ) && empty( $opcache['status']['opcache_enabled'] ) ) ) {
			return null;
		}

		$coverage = $context->arr( 'coverage' );
		$reasons  = isset( $coverage['reasons'] ) ? array_map( 'strval', (array) $coverage['reasons'] ) : array();

		if ( empty( $coverage['available'] ) ) {
			return $this->inferred( $context, $coverage, $reasons );
		}

		$observations = isset( $coverage['observations'] ) ? array_values( (array) $coverage['observations'] ) : array();
		if ( ! $observations ) {
			return $this->result( Result::INFO, __( 'OPcache coverage could not be read', 'axle-smoke-test' ) );
		}

		$details = array();
		foreach ( (array) ( $observations[0]['files'] ?? array() ) as $file => $cached ) {
			/* translators: 1: file path, 2: cached or not cached. */
			$details[] = sprintf( __( '%1$s: %2$s', 'axle-smoke-test' ), $file, $cached ? __( 'cached', 'axle-smoke-test' ) : __( 'not cached', 'axle-smoke-test' ) );
		}

		$skipping = 0;
		$core_off = 0;
		foreach ( $observations as $observation ) {
			if ( ! empty( $observation['core'] ) && isset( $observation['content'] ) && false === $observation['content'] ) {
				++$skipping;
			}
			if ( isset( $observation['core'] ) && false === $observation['core'] ) {
				++$core_off;
			}
		}

		$fields = array(
			'details' => array_merge( $details, $reasons ),
			'data'    => array(
				'files'   => $observations[0]['files'] ?? array(),
				'reasons' => $reasons,
			),
		);

		if ( $skipping >= 2 ) {
			return $this->result(
				Result::CRITICAL,
				__( 'OPcache is skipping wp-content', 'axle-smoke-test' ),
				array_merge(
					$fields,
					array(
						'value'    => __( 'Core cached, wp-content not cached (two requests in a row)', 'axle-smoke-test' ),
						'expected' => __( 'Core and wp-content cached', 'axle-smoke-test' ),
					)
				)
			);
		}

		if ( 1 === $skipping ) {
			return $this->result(
				Result::RECOMMENDED,
				__( 'OPcache skipped wp-content in one request', 'axle-smoke-test' ),
				array_merge(
					$fields,
					array(
						'value'    => __( 'Core cached, wp-content not cached once', 'axle-smoke-test' ),
						'expected' => __( 'Core and wp-content cached', 'axle-smoke-test' ),
						'details'  => array_merge( $fields['details'], array( __( 'The second request could not be made, so this is not confirmed. Run the checks again.', 'axle-smoke-test' ) ) ),
					)
				)
			);
		}

		if ( count( $observations ) === $core_off ) {
			return $this->result(
				Result::RECOMMENDED,
				__( 'OPcache did not cache this request\'s files', 'axle-smoke-test' ),
				array_merge(
					$fields,
					array(
						'value'    => __( 'Core and wp-content not cached', 'axle-smoke-test' ),
						'expected' => __( 'Core and wp-content cached', 'axle-smoke-test' ),
					)
				)
			);
		}

		return $this->result(
			Result::GOOD,
			__( 'OPcache caches core and wp-content', 'axle-smoke-test' ),
			array_merge(
				$fields,
				array(
					'value'    => __( 'Core and wp-content cached', 'axle-smoke-test' ),
					'expected' => __( 'Core and wp-content cached', 'axle-smoke-test' ),
				)
			)
		);
	}

	/**
	 * The result when opcache.restrict_api hides OPcache from this site: a
	 * timing probe instead, labelled inferred.
	 *
	 * @param Context  $context  Facts.
	 * @param array    $coverage Coverage facts.
	 * @param string[] $reasons  What could explain it.
	 * @return Result
	 */
	private function inferred( Context $context, array $coverage, array $reasons ): Result {
		$timing = isset( $coverage['timing'] ) && is_array( $coverage['timing'] ) ? $coverage['timing'] : array();
		$ms     = isset( $timing['second_ms'] ) ? (float) $timing['second_ms'] : -1.0;
		$limit  = $context->threshold( 'bootstrap_ms' );
		$value  = $ms >= 0
			/* translators: %d: milliseconds. */
			? sprintf( __( 'WordPress loaded its plugins in %d ms on a repeat request', 'axle-smoke-test' ), (int) round( $ms ) )
			: __( 'Unknown', 'axle-smoke-test' );
		$fields = array(
			'value'    => $value,
			/* translators: %d: milliseconds. */
			'expected' => sprintf( __( 'Under %d ms', 'axle-smoke-test' ), (int) $limit ),
			'details'  => array_merge( array( __( 'opcache.restrict_api keeps this site from asking OPcache which files it holds, so this result is inferred from timing.', 'axle-smoke-test' ) ), $reasons ),
			'inferred' => true,
			'data'     => array( 'timing' => $timing ),
		);

		if ( $ms > $limit ) {
			return $this->result( Result::RECOMMENDED, __( 'PHP seems to compile files on every request (inferred)', 'axle-smoke-test' ), $fields );
		}

		return $this->result( Result::INFO, __( 'OPcache coverage could not be read directly (inferred from timing)', 'axle-smoke-test' ), $fields );
	}
}

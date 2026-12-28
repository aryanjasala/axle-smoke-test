<?php
/**
 * Whether PHP prints errors into pages in production.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Whether PHP prints errors into pages in production.
 */
final class PhpDisplayErrors extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'php_display_errors';
	}

	/**
	 * The group the check is listed under.
	 *
	 * @return string
	 */
	public function group(): string {
		return 'php';
	}

	/**
	 * The check's name on the screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'display_errors', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'With display_errors on, PHP prints warnings into pages, with server paths. Visitors see them, JSON responses break, and attackers learn the layout of the server. Site Health checks WP_DEBUG_DISPLAY; this is the PHP setting under it.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result
	 */
	public function run( Context $context ): Result {
		$raw         = $context->ini( 'display_errors' );
		$environment = (string) $context->get( 'environment' );
		$on          = self::on( $raw ) || 'stderr' === strtolower( $raw ) || 'stdout' === strtolower( $raw );
		$fields      = array(
			'value'    => $on ? __( 'On', 'axle-smoke-test' ) : __( 'Off', 'axle-smoke-test' ),
			'expected' => __( 'Off in production', 'axle-smoke-test' ),
			/* translators: %s: environment type. */
			'details'  => array( sprintf( __( 'Environment type: %s', 'axle-smoke-test' ), $environment ) ),
		);

		if ( $on && 'production' === $environment ) {
			return $this->result( Result::RECOMMENDED, __( 'PHP shows errors to visitors', 'axle-smoke-test' ), $fields );
		}

		return $this->result( Result::GOOD, $on ? __( 'PHP shows errors, outside production', 'axle-smoke-test' ) : __( 'PHP does not show errors to visitors', 'axle-smoke-test' ), $fields );
	}
}

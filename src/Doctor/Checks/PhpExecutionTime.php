<?php
/**
 * The max_execution_time in the web server.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * The max_execution_time in the web server.
 */
final class PhpExecutionTime extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'php_execution_time';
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
		return __( 'Execution time', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'Imports, backups and updates can run past a short time limit and stop halfway. WP-CLI has no limit, so only a web request shows the real one.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result|null
	 */
	public function run( Context $context ): ?Result {
		$raw = $context->ini( 'max_execution_time' );
		if ( '' === $raw ) {
			return null;
		}

		$seconds = (int) $raw;
		$fields  = array(
			/* translators: %d: seconds. */
			'value'    => 0 === $seconds ? __( 'No limit', 'axle-smoke-test' ) : sprintf( __( '%d seconds', 'axle-smoke-test' ), $seconds ),
			'expected' => __( '30 seconds or more', 'axle-smoke-test' ),
			'data'     => array( 'seconds' => $seconds ),
		);

		if ( $seconds > 0 && $seconds < 30 ) {
			return $this->result( Result::RECOMMENDED, __( 'The PHP time limit is short', 'axle-smoke-test' ), $fields );
		}

		return $this->result( Result::GOOD, 0 === $seconds ? __( 'PHP has no time limit', 'axle-smoke-test' ) : __( 'The PHP time limit is fine', 'axle-smoke-test' ), $fields );
	}
}

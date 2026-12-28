<?php
/**
 * OPcache on or off, for WordPress before 7.0.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress 7.0 added its own "opcode cache" Site Health test. Before 7.0
 * nothing tells you OPcache is off, so this check fills in.
 */
final class OpcacheEnabled extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'opcache_enabled';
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
		return __( 'OPcache enabled', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'Without OPcache, PHP reads and compiles every WordPress file on every request. That alone can add half a second or more to each page.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result|null
	 */
	public function run( Context $context ): ?Result {
		if ( version_compare( (string) $context->get( 'wp_version' ), '7.0-alpha', '>=' ) ) {
			return null;
		}

		$opcache = $context->arr( 'opcache' );
		$on      = ! empty( $opcache['loaded'] ) && ( ! empty( $opcache['status']['opcache_enabled'] ) || ( ! empty( $opcache['restricted'] ) && self::on( $context->ini( 'opcache.enable' ) ) ) );

		if ( $on ) {
			return $this->result(
				Result::GOOD,
				__( 'OPcache is on', 'axle-smoke-test' ),
				array(
					'value'    => __( 'On', 'axle-smoke-test' ),
					'expected' => __( 'On', 'axle-smoke-test' ),
				) 
			);
		}

		return $this->result(
			Result::RECOMMENDED,
			empty( $opcache['loaded'] ) ? __( 'OPcache is not installed', 'axle-smoke-test' ) : __( 'OPcache is off', 'axle-smoke-test' ),
			array(
				'value'    => empty( $opcache['loaded'] ) ? __( 'Not installed', 'axle-smoke-test' ) : __( 'Off', 'axle-smoke-test' ),
				'expected' => __( 'On', 'axle-smoke-test' ),
			)
		);
	}
}

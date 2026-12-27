<?php
/**
 * Whether PHP can write to wp-content.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Checks;

use AryanX\Axle\SmokeTest\Doctor\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Whether PHP can write to wp-content.
 */
final class FsContentWritable extends BaseCheck {

	/**
	 * The check's unique ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'fs_content_writable';
	}

	/**
	 * The group the check is listed under.
	 *
	 * @return string
	 */
	public function group(): string {
		return 'filesystem';
	}

	/**
	 * The check's name on the screen.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'wp-content writable', 'axle-smoke-test' );
	}

	/**
	 * Why it matters.
	 *
	 * @return string
	 */
	protected function why(): string {
		return __( 'Updates, caches, logs and uploads all write under wp-content. Some hosts make it read-only on purpose; then updates have to come through deploys.', 'axle-smoke-test' );
	}

	/**
	 * Runs the check.
	 *
	 * @param Context $context Facts.
	 * @return Result|null
	 */
	public function run( Context $context ): ?Result {
		$fs = $context->arr( 'filesystem' );
		if ( ! isset( $fs['content_writable'] ) ) {
			return null;
		}

		$fields = array(
			'value'    => $fs['content_writable'] ? __( 'Writable', 'axle-smoke-test' ) : __( 'Not writable', 'axle-smoke-test' ),
			'expected' => __( 'Writable, unless the host deploys code another way', 'axle-smoke-test' ),
		);

		if ( ! $fs['content_writable'] ) {
			return $this->result( Result::RECOMMENDED, __( 'PHP cannot write to wp-content', 'axle-smoke-test' ), $fields );
		}

		return $this->result( Result::GOOD, __( 'PHP can write to wp-content', 'axle-smoke-test' ), $fields );
	}
}

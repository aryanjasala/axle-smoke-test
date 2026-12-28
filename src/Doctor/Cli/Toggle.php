<?php
/**
 * WP-CLI: turn the server checks on or off, and copy the old plugin's data.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Cli;

use AryanX\Axle\SmokeTest\Doctor\Import;
use AryanX\Axle\SmokeTest\Doctor\Module;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * The commands that work while the server checks are off.
 */
final class Toggle {

	/**
	 * Adds the commands next to the ones of the Command class.
	 */
	public static function register(): void {
		$commands = new self();
		foreach ( array( 'on', 'off', 'migrate' ) as $name ) {
			WP_CLI::add_command( 'axle-smoke-test doctor ' . $name, array( $commands, $name ) );
		}
	}

	/**
	 * Turns the server checks on.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-smoke-test doctor on
	 */
	public function on(): void {
		Module::set( true );
		WP_CLI::success( Module::old_plugin_active() ? 'The server checks are on. They start here once the Axle Runtime Doctor plugin is deactivated.' : 'The server checks are on.' );
	}

	/**
	 * Turns the server checks off. The reports are kept.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-smoke-test doctor off
	 */
	public function off(): void {
		Module::set( false );
		WP_CLI::success( 'The server checks are off. Earlier reports are kept.' );
	}

	/**
	 * Copies the settings, snapshots, timings and saved reports of the Axle Runtime Doctor plugin.
	 *
	 * Runs by itself the first time the checks start here. Running it again only fills what is empty.
	 *
	 * ## OPTIONS
	 *
	 * [--overwrite]
	 * : Replace what Smoke Test has already.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-smoke-test doctor migrate
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Flags.
	 */
	public function migrate( $args, $assoc_args ): void {
		if ( Module::old_plugin_active() ) {
			WP_CLI::error( 'Axle Runtime Doctor is still active. Run: wp plugin deactivate axle-runtime-doctor' );
		}
		$copied = Import::run( ! empty( $assoc_args['overwrite'] ) );
		WP_CLI::success( $copied ? 'Copied: ' . implode( ', ', $copied ) . '.' : 'Nothing to copy.' );
	}
}

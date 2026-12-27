<?php
/**
 * Plugin Name:       Axle Smoke Test
 * Plugin URI:        https://github.com/aryanjasala/axle-smoke-test
 * Description:       Checks your key pages after every update, theme switch or deploy. Finds fatals, PHP warnings, JavaScript errors, missing files and broken layouts, and rolls back the plugin or theme that broke the site. Also checks the server (OPcache, object cache, PHP, cron, page cache) and finds the update that made the site slower.
 * Version:           1.2.2
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Aryan Jasala
 * Author URI:        https://profiles.wordpress.org/aryanjasala/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       axle-smoke-test
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.2.2';
const PLUGIN_FILE = __FILE__;

// PSR-4: AryanX\Axle\SmokeTest\Foo\Bar lives in src/Foo/Bar.php.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

// Starts the PHP error collector as early as a plugin can, for smoke test requests only.
ErrorCollector::maybe_start();
// After a rollback from WP-CLI or cron, the web server drops the restored files from OPcache.
Rollback::maybe_clear_opcache_from_request();

register_activation_hook( __FILE__, array( Schema::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Schema::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );

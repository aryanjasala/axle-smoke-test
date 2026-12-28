// Helpers only this plugin's tests need: the must-use fixture, PHP settings in
// the web container, and WP-CLI runs that keep stderr and the exit code.
const { spawnSync } = require( 'child_process' );
const { COMPOSE_DIR } = require( './utils/config' );
const { wp, wpEval } = require( './utils/wp-cli' );

const OPTIONS = [ 'axle_smoke_test_doctor_settings', 'axle_smoke_test_doctor_snapshots', 'axle_smoke_test_doctor_report', 'axle_smoke_test_doctor_samples', 'axle_smoke_test_doctor_notice', 'axle_smoke_test_doctor_imports', 'ard_e2e_mail', 'ard_e2e_loopback', 'ard_e2e_public', 'ard_e2e_direct', 'ard_e2e_cache', 'axle_smoke_test_doctor_page_cache', 'axle_smoke_test_doctor_updates', 'axle_smoke_test_doctor_timings', 'axle_smoke_test_doctor_confirmations', 'axle_smoke_test_doctor_timing_lock', 'ard_e2e_slow_ms', 'ard_e2e_timing_pages', 'axle_smoke_test_doctor_markers', 'axle_smoke_test_doctor_cron_lag' ];
const FIXTURES = '/var/www/html/wp-content/plugins/axle-smoke-test/tests/e2e/fixtures';

/**
 * Runs WP-CLI and returns stdout, stderr and the exit code, without throwing.
 *
 * @param {...string} args WP-CLI arguments.
 * @return {{stdout: string, stderr: string, status: number}} Result.
 */
function wpRun( ...args ) {
	const run = spawnSync( 'docker', [ 'compose', 'exec', '-T', 'cli', 'wp', ...args ], { cwd: COMPOSE_DIR, encoding: 'utf8' } );
	return { stdout: ( run.stdout || '' ).trim(), stderr: ( run.stderr || '' ).trim(), status: run.status };
}

/**
 * Runs a shell command as root in the web server container.
 *
 * @param {string} command Shell command.
 * @return {string} Output.
 */
function webRoot( command ) {
	const run = spawnSync( 'docker', [ 'compose', 'exec', '-T', '-u', 'root', 'wp', 'sh', '-c', command ], { cwd: COMPOSE_DIR, encoding: 'utf8' } );
	if ( 0 !== run.status ) {
		throw new Error( `${ command } failed: ${ run.stderr }` );
	}
	return ( run.stdout || '' ).trim();
}

/**
 * Restarts the web server container, so PHP reads its ini files again and OPcache
 * starts empty. A graceful Apache restart can crash mod_php when OPcache settings change.
 */
function reloadPhp() {
	const run = spawnSync( 'docker', [ 'compose', 'restart', 'wp' ], { cwd: COMPOSE_DIR, encoding: 'utf8' } );
	if ( 0 !== run.status ) {
		throw new Error( `Restarting the web server failed: ${ run.stderr }` );
	}
	for ( let i = 0; i < 60; i++ ) {
		const up = spawnSync( 'docker', [ 'compose', 'exec', '-T', 'wp', 'php', '-r', 'echo @file_get_contents( "http://localhost/wp-login.php" ) ? "up" : "";' ], { cwd: COMPOSE_DIR, encoding: 'utf8' } );
		if ( 'up' === ( up.stdout || '' ).trim() ) {
			return;
		}
		Atomics.wait( new Int32Array( new SharedArrayBuffer( 4 ) ), 0, 0, 500 );
	}
	throw new Error( 'The web server did not come back.' );
}

/** Makes OPcache skip wp-content, through a blacklist file, like a host policy would. */
function blacklistWpContent() {
	webRoot( `cp ${ FIXTURES }/opcache-blacklist.ini /usr/local/etc/php/conf.d/zz-ard-blacklist.ini && cp ${ FIXTURES }/ard-blacklist.txt /usr/local/etc/php/ard-blacklist.txt` );
	reloadPhp();
}

/** Removes the OPcache blacklist. */
function unblacklist() {
	webRoot( 'rm -f /usr/local/etc/php/conf.d/zz-ard-blacklist.ini /usr/local/etc/php/ard-blacklist.txt' );
	reloadPhp();
}

/** Installs the must-use fixture: loopback through the Docker network, captured mail. */
function installFixture() {
	wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . '/axle-smoke-test/tests/e2e/fixtures/ard-e2e.php', WPMU_PLUGIN_DIR . '/ard-e2e.php' ); touch( WPMU_PLUGIN_DIR . '/ard-e2e.php', time() - 60 );` );
	return '';
}

/**
 * Installs and activates the slow fixture plugin (a plugin that sleeps on init and marks the footer).
 * Its version goes back to 1.0.0 each time.
 */
function installSlowPlugin() {
	wpEval( `wp_mkdir_p( WP_PLUGIN_DIR . '/ard-slow-plugin' ); copy( WP_PLUGIN_DIR . '/axle-smoke-test/tests/e2e/fixtures/ard-slow-plugin.php', WP_PLUGIN_DIR . '/ard-slow-plugin/ard-slow-plugin.php' );` );
	wpRun( 'plugin', 'activate', 'ard-slow-plugin' );
}

/** Removes the slow fixture plugin. */
function removeSlowPlugin() {
	wpRun( 'plugin', 'deactivate', 'ard-slow-plugin' );
	wpEval( `@unlink( WP_PLUGIN_DIR . '/ard-slow-plugin/ard-slow-plugin.php' ); @rmdir( WP_PLUGIN_DIR . '/ard-slow-plugin' );` );
}

/** Installs and activates a stand-in for Axle Runtime Doctor: its two constants and some of its data. */
function installOldPlugin() {
	wpEval( `wp_mkdir_p( WP_PLUGIN_DIR . '/axle-runtime-doctor' ); copy( WP_PLUGIN_DIR . '/axle-smoke-test/tests/e2e/fixtures/old-runtime-doctor.php', WP_PLUGIN_DIR . '/axle-runtime-doctor/axle-runtime-doctor.php' );` );
	wpRun( 'plugin', 'activate', 'axle-runtime-doctor' );
	// The request that activates it still runs the new plugin, which has not seen the old one yet and saves its own options.
	reset();
	wpEval( `update_option( 'axle_runtime_doctor_settings', array( 'host' => 'kinsta', 'confirm' => true ), false ); update_option( 'axle_runtime_doctor_snapshots', array( array( 'time' => time() - DAY_IN_SECONDS, 'host' => 'kinsta', 'results' => array(), 'counts' => array() ) ), false ); delete_option( 'axle_smoke_test_doctor' );` );
	return '';
}

/** Removes the stand-in and its data. */
function removeOldPlugin() {
	wpRun( 'plugin', 'deactivate', 'axle-runtime-doctor' );
	wpEval( `@unlink( WP_PLUGIN_DIR . '/axle-runtime-doctor/axle-runtime-doctor.php' ); @rmdir( WP_PLUGIN_DIR . '/axle-runtime-doctor' ); delete_option( 'axle_runtime_doctor_settings' ); delete_option( 'axle_runtime_doctor_snapshots' );` );
	reset();
	return '';
}

/** Whether the must-use loader of "Confirm it" is in place. */
function loaderInstalled() {
	return '1' === wpEval( "echo file_exists( WPMU_PLUGIN_DIR . '/axle-smoke-test-doctor-confirm.php' ) ? 1 : 0;" );
}

/**
 * Simulates a plugin update the way core reports it: the version in the file changes
 * between upgrader_pre_install and upgrader_process_complete.
 *
 * @param {string} file Plugin file.
 * @param {string} from Version before.
 * @param {string} to   Version after.
 */
function simulateUpdate( file = 'ard-slow-plugin/ard-slow-plugin.php', from = '1.0.0', to = '1.1.0' ) {
	wpEval( `
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$file = ${ JSON.stringify( file ) };
		apply_filters( 'upgrader_pre_install', true, array( 'plugin' => $file ) );
		$path = WP_PLUGIN_DIR . '/' . $file;
		file_put_contents( $path, str_replace( 'Version: ${ from }', 'Version: ${ to }', file_get_contents( $path ) ) );
		do_action( 'upgrader_process_complete', null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( $file ) ) );
	` );
	return '';
}

/**
 * A site where an update made the home page slower: a first timing, a plugin that
 * got slow in a new version, and the timing that ran after the update.
 * "Confirm it" is on and the alert email goes to ops@example.com.
 */
function seedSlowdown() {
	reset();
	installFixture();
	installSlowPlugin();
	wp( 'option', 'update', 'ard_e2e_slow_ms', '0' );
	wp( 'axle-smoke-test', 'doctor', 'settings', '--recipients=ops@example.com', '--confirm=on' );
	wp( 'axle-smoke-test', 'doctor', 'timing', 'run' );
	wp( 'option', 'update', 'ard_e2e_slow_ms', '450' );
	simulateUpdate();
	wp( 'cron', 'event', 'run', 'axle_smoke_test_doctor_timing_run' );
	// The run above is the queued one: drop what is left, so WP-Cron does not time the pages again during a test.
	wpRun( 'cron', 'event', 'delete', 'axle_smoke_test_doctor_timing_run' );
	return '';
}

/** Undoes seedSlowdown. */
function cleanupSlowdown() {
	wpRun( 'axle-smoke-test', 'doctor', 'settings', '--confirm=off' );
	removeSlowPlugin();
	reset();
	return '';
}

/** Deletes the plugin's options and the fixture's, and what the Compare tab keeps for the admin. */
function reset() {
	for ( const option of OPTIONS ) {
		wpRun( 'option', 'delete', option );
	}
	wpRun( 'transient', 'delete', 'axle_smoke_test_doctor_import_trash', '--network' );
	wpRun( 'transient', 'delete', 'axle_smoke_test_doctor_import_trash' );
	for ( const key of [ 'axle_smoke_test_doctor_flash', 'axle_smoke_test_doctor_compare_state', 'axle_smoke_test_doctor_cache_flash', 'axle_smoke_test_doctor_cache_state', 'axle_smoke_test_doctor_timeline_flash', 'axle_smoke_test_doctor_notice_dismissed' ] ) {
		wpRun( 'user', 'meta', 'delete', '1', key );
	}
}

/**
 * The stored report.
 *
 * @return {Object|null} Report.
 */
function report() {
	const out = wpRun( 'option', 'get', 'axle_smoke_test_doctor_report', '--format=json' );
	return 0 === out.status ? JSON.parse( out.stdout ) : null;
}

/**
 * Runs every check from WP-CLI (through the probe) and returns the report.
 *
 * @return {Object} Report.
 */
function runChecks() {
	wpRun( 'axle-smoke-test', 'doctor', 'check' );
	return report();
}

/**
 * Whether WordPress is older than a version.
 *
 * @param {string} version Version.
 * @return {boolean} Older.
 */
function wpOlderThan( version ) {
	return '1' === wpEval( `echo version_compare( get_bloginfo( 'version' ), '${ version }', '<' ) ? 1 : 0;` );
}

/**
 * Creates a menu with many items straight in the database (the API takes a minute for 1,200).
 *
 * @param {string} name  Menu name.
 * @param {number} count Items.
 * @return {string} Menu term ID.
 */
function bigMenu( name, count ) {
	return wpEval( `
		global $wpdb;
		$menu = wp_create_nav_menu( ${ JSON.stringify( name ) } );
		$tt   = (int) get_term( $menu, 'nav_menu' )->term_taxonomy_id;
		$rows = array();
		for ( $i = 0; $i < ${ count }; $i++ ) {
			$rows[] = $wpdb->prepare( '( 1, NOW(), NOW(), %s, %s, %s, %s, %s, %d )', '', 'Link ' . $i, 'publish', 'nav_menu_item', '', $i );
		}
		$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_author, post_date, post_date_gmt, post_content, post_title, post_status, post_type, post_excerpt, menu_order ) VALUES " . implode( ',', $rows ) );
		$first = (int) $wpdb->insert_id;
		$links = array();
		for ( $i = 0; $i < ${ count }; $i++ ) {
			$links[] = '(' . ( $first + $i ) . ',' . $tt . ')';
		}
		$wpdb->query( "INSERT INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id ) VALUES " . implode( ',', $links ) );
		wp_update_term_count_now( array( $tt ), 'nav_menu' );
		clean_term_cache( $menu, 'nav_menu' );
		echo $menu;
	` );
}

/**
 * Deletes a menu made by bigMenu().
 *
 * @param {string} menu Menu term ID.
 */
function deleteBigMenu( menu ) {
	wpEval( `
		global $wpdb;
		$tt = (int) get_term( ${ Number( menu ) }, 'nav_menu' )->term_taxonomy_id;
		$wpdb->query( $wpdb->prepare( "DELETE p, r FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID WHERE r.term_taxonomy_id = %d", $tt ) );
		wp_delete_term( ${ Number( menu ) }, 'nav_menu' );
	` );
}

/**
 * Stores a page cache test result, so a screen can be checked without sending requests.
 *
 * @param {string} kind blocked (a cookie, traced), hit (a cache answers) or failed (nothing could be tested).
 */
function seedPageCache( kind ) {
	const page = {
		url: 'http://localhost:8917/',
		status: 200,
		via: 'public',
		cold_ms: 420,
		warm_ms: 380,
		cold: 'none',
		answered: 'none',
		by: [],
		signals: [],
		dynamic: false,
		blockers: [],
		cookies: [],
		trace: null,
		error: '',
	};
	let pages;
	if ( 'hit' === kind ) {
		pages = [ { ...page, cold: 'miss', answered: 'hit', by: [ 'Kinsta cache' ], signals: [ 'x-kinsta-cache: HIT' ], warm_ms: 35 }, { ...page, url: 'http://localhost:8917/hello-world/', cold: 'miss', answered: 'hit', by: [ 'Kinsta cache' ], warm_ms: 41 } ];
	} else if ( 'failed' === kind ) {
		pages = [ { ...page, status: 0, error: 'cURL error 28: Operation timed out after 10001 milliseconds' }, { ...page, url: 'http://localhost:8917/about/', error: 'The page redirects to http://localhost:8917/about-us/. Use the final address.' } ];
	} else {
		const blocker = { type: 'cookie', severity: 'blocks', names: [ 'wp_woocommerce_session_abc' ], detail: 'The page sets a cookie for a visitor who is not logged in: wp_woocommerce_session_abc. Most caches do not store a response that sets a cookie.' };
		const trace = { ran: true, reached: true, signals: [ { type: 'cookie', name: 'wp_woocommerce_session_abc', where: 'init', suspects: [ 'plugin:woocommerce' ], certain: false }, { type: 'nocache_headers', name: 'nocache_headers()', where: 'template_redirect:start', suspects: [ 'plugin:bad-cache' ], certain: true } ] };
		pages = [ { ...page, cold: 'miss', answered: 'miss', by: [ 'Pressable or WordPress.com edge cache' ], signals: [ 'x-ac: 3.fra _atomic_fra BYPASS' ], cookies: [ 'wp_woocommerce_session_abc' ], blockers: [ blocker ], trace }, { ...page, url: 'http://localhost:8917/hello-world/', cold: 'miss', answered: 'miss', by: [ 'Pressable or WordPress.com edge cache' ], signals: [ 'x-ac: 3.fra _atomic_fra BYPASS' ], cookies: [ 'wp_woocommerce_session_abc' ], blockers: [ blocker ] } ];
	}
	const scan = { time: Math.floor( Date.now() / 1000 ) - 120, pages };
	wpEval( `update_option( 'axle_smoke_test_doctor_page_cache', json_decode( '${ JSON.stringify( scan ).replace( /\\/g, '\\\\' ).replace( /'/g, "\\'" ) }', true ), false );` );
	return '';
}

module.exports = { seedPageCache, wpRun, webRoot, reloadPhp, blacklistWpContent, unblacklist, installFixture, installSlowPlugin, removeSlowPlugin, installOldPlugin, removeOldPlugin, loaderInstalled, simulateUpdate, seedSlowdown, cleanupSlowdown, reset, report, runChecks, wpOlderThan, bigMenu, deleteBigMenu, OPTIONS };

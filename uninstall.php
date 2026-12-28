<?php
/**
 * Removes everything Axle Smoke Test stored, on every site: both tables,
 * options, transients, cron events, the backups and thumbnails folders and
 * the early must-use plugin.
 *
 * @package AryanX\Axle\SmokeTest
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// WP-CLI can uninstall while the plugin is still loaded: the server checks may not write after this.
defined( 'AXLE_SMOKE_TEST_DOCTOR_UNINSTALLED' ) || define( 'AXLE_SMOKE_TEST_DOCTOR_UNINSTALLED', true );

/**
 * Deletes a folder and everything in it.
 *
 * @param string $dir Folder.
 */
function axle_smoke_test_uninstall_dir( string $dir ): void {
	global $wp_filesystem;

	if ( ! is_dir( $dir ) ) {
		return;
	}
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( ! $wp_filesystem && 'direct' === get_filesystem_method() ) {
		WP_Filesystem();
	}
	if ( $wp_filesystem ) {
		$wp_filesystem->delete( $dir, true );
	}
}

/**
 * The options of the server checks, without 'axle_smoke_test_doctor'.
 *
 * @return string[]
 */
function axle_smoke_test_uninstall_doctor_options(): array {
	return array( '', '_settings', '_snapshots', '_report', '_samples', '_php_releases', '_notice', '_imports', '_page_cache', '_updates', '_timings', '_confirmations', '_timing_lock', '_cron_lag', '_markers' );
}

/**
 * Removes Axle Smoke Test data from the current site.
 */
function axle_smoke_test_uninstall_site(): void {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-off cleanup on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}axle_smoke_runs" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}axle_smoke_results" );

	foreach ( array( 'settings', 'urls', 'fingerprint', 'db_version', 'backups', 'alert_log', 'notice', 'rules', 'accepted', 'coverage', 'capabilities', 'capabilities_pending', 'store_key', 'culprit' ) as $name ) {
		delete_option( 'axle_smoke_test_' . $name );
	}
	foreach ( axle_smoke_test_uninstall_doctor_options() as $name ) {
		delete_option( 'axle_smoke_test_doctor' . $name );
	}
	delete_metadata( 'user', 0, 'axle_smoke_test_steps_dismissed', '', true );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_axle_smoke_test_' ) . '%', $wpdb->esc_like( '_transient_timeout_axle_smoke_test_' ) . '%' ) );
	// Probe tokens and probe output of the server checks.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'axle_smoke_test_doctor_probe_' ) . '%' ) );
	wp_cache_delete( 'samples', 'axle_smoke_test_doctor' );
	delete_transient( 'axle_smoke_test_doctor_php_files' );
	// phpcs:enable

	foreach ( array( 'axle_smoke_test_run', 'axle_smoke_test_deploy_check', 'axle_smoke_test_cleanup', 'axle_smoke_test_daily', 'axle_smoke_test_coverage_scan', 'axle_smoke_test_culprit_step', 'axle_smoke_test_doctor_daily', 'axle_smoke_test_doctor_timing_run' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	$uploads = wp_get_upload_dir();
	axle_smoke_test_uninstall_dir( trailingslashit( $uploads['basedir'] ) . 'axle-smoke-test' );
	foreach ( (array) glob( trailingslashit( $uploads['basedir'] ) . 'axle-smoke-test-*', GLOB_ONLYDIR ) as $axle_smoke_test_folder ) {
		axle_smoke_test_uninstall_dir( $axle_smoke_test_folder );
	}
}

if ( is_multisite() ) {
	$axle_smoke_test_offset = 0;
	do {
		$axle_smoke_test_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $axle_smoke_test_offset,
			)
		);

		foreach ( $axle_smoke_test_sites as $axle_smoke_test_site ) {
			switch_to_blog( $axle_smoke_test_site );
			axle_smoke_test_uninstall_site();
			restore_current_blog();
		}

		$axle_smoke_test_offset += 100;
	} while ( $axle_smoke_test_sites );
} else {
	axle_smoke_test_uninstall_site();
}

// The test users of "check as a role", which belong to every site of the network.
$axle_smoke_test_users = get_users(
	array(
		'blog_id'    => 0,
		'meta_key'   => 'axle_smoke_test_role_user', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A handful of users at most, on uninstall.
		'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		'fields'     => 'ID',
	)
);
if ( $axle_smoke_test_users ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	if ( is_multisite() ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
	}
	foreach ( $axle_smoke_test_users as $axle_smoke_test_user ) {
		if ( is_multisite() ) {
			wpmu_delete_user( (int) $axle_smoke_test_user );
		} else {
			wp_delete_user( (int) $axle_smoke_test_user );
		}
	}
}

// Shared by every site: the backups folder and the early must-use plugin.
axle_smoke_test_uninstall_dir( WP_CONTENT_DIR . '/axle-smoke-test' );
foreach ( (array) glob( WP_CONTENT_DIR . '/axle-smoke-test-*', GLOB_ONLYDIR ) as $axle_smoke_test_folder ) {
	axle_smoke_test_uninstall_dir( $axle_smoke_test_folder );
}
if ( file_exists( WPMU_PLUGIN_DIR . '/axle-smoke-test-early.php' ) ) {
	wp_delete_file( WPMU_PLUGIN_DIR . '/axle-smoke-test-early.php' );
}

// The must-use file of "Confirm it", when it is ours.
$axle_smoke_test_loader = WPMU_PLUGIN_DIR . '/axle-smoke-test-doctor-confirm.php';
if ( is_readable( $axle_smoke_test_loader ) ) {
	$axle_smoke_test_head = file_get_contents( $axle_smoke_test_loader, false, null, 0, 2048 ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the first lines of our own file.
	if ( is_string( $axle_smoke_test_head ) && false !== strpos( $axle_smoke_test_head, 'AXLE_SMOKE_TEST_DOCTOR_CONFIRM_LOADER 1' ) ) {
		wp_delete_file( $axle_smoke_test_loader );
	}
}

// What each person saw last or hid on the Server tab.
foreach ( array( 'flash', 'compare_state', 'cache_flash', 'cache_state', 'timeline_flash', 'notice_dismissed' ) as $axle_smoke_test_name ) {
	delete_metadata( 'user', 0, 'axle_smoke_test_doctor_' . $axle_smoke_test_name, '', true );
}

// The server is shared on a network, so its data is kept once for all sites.
delete_site_transient( 'axle_smoke_test_doctor_import_trash' );
if ( is_multisite() ) {
	foreach ( axle_smoke_test_uninstall_doctor_options() as $axle_smoke_test_name ) {
		delete_site_option( 'axle_smoke_test_doctor' . $axle_smoke_test_name );
	}
}

// Tables of sites deleted while the plugin was not loaded.
if ( is_multisite() ) {
	require_once __DIR__ . '/src/SiteTables.php';
	\AryanX\Axle\SmokeTest\SiteTables::drop_orphaned();
}

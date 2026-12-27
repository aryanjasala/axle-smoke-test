const path = require( 'path' );

module.exports = {
	SLUG: 'axle-smoke-test',
	// Each plugin has its own port, so its site can run next to the others.
	// WP_PORT moves it (start the site with the same WP_PORT), WP_BASE_URL points the tests elsewhere.
	BASE_URL: process.env.WP_BASE_URL || `http://localhost:${ process.env.WP_PORT || 8917 }`,
	// Test-only credentials for the throwaway Docker site.
	USERNAME: process.env.WP_USERNAME || 'admin',
	PASSWORD: process.env.WP_PASSWORD || 'admin',
	STORAGE_STATE: path.join( __dirname, '..', '.auth', 'admin.json' ),
	// This plugin's own Docker site by default. A shared site can be used by pointing WP_COMPOSE_DIR at its compose folder.
	COMPOSE_DIR: process.env.WP_COMPOSE_DIR || path.join( __dirname, '..', 'env' ),
	// Options the plugin stores, cleared before each run.
	OPTIONS: ['axle_smoke_test_settings', 'axle_smoke_test_urls', 'axle_smoke_test_fingerprint', 'axle_smoke_test_backups', 'axle_smoke_test_alert_log', 'axle_smoke_test_notice', 'axle_smoke_test_rules', 'axle_smoke_test_accepted', 'axle_smoke_test_doctor', 'axle_smoke_test_doctor_settings', 'axle_smoke_test_doctor_snapshots', 'axle_smoke_test_doctor_report', 'axle_smoke_test_doctor_samples', 'axle_smoke_test_doctor_php_releases', 'axle_smoke_test_doctor_notice', 'axle_smoke_test_doctor_imports', 'axle_smoke_test_doctor_page_cache', 'axle_smoke_test_doctor_updates', 'axle_smoke_test_doctor_timings', 'axle_smoke_test_doctor_confirmations', 'axle_smoke_test_doctor_timing_lock', 'axle_smoke_test_doctor_cron_lag', 'axle_smoke_test_doctor_markers'],
};

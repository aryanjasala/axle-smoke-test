const { test, expect, wp, wpEval } = require( './utils' );
const h = require( './doctor-helpers' );

const PAGE = '/wp-admin/tools.php?page=axle-smoke-test&tab=server';

test.describe( 'Axle Smoke Test: cron lag', () => {
	test.beforeAll( () => {
		h.installFixture();
	} );

	test.beforeEach( () => {
		h.reset();
	} );

	test.afterAll( () => {
		h.reset();
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/ard-e2e.php' );` );
	} );

	test( 'cron lag is measured and shown by WP-CLI and as a check', async ( { page } ) => {
		wpEval( `( new \\AryanX\\Axle\\SmokeTest\\Doctor\\CronLag() )->record( array( time() - 7200 => array( 'ard_e2e_hook' => array( 'k' => array() ) ) ), time() );` );

		const lag = JSON.parse( wp( 'axle-smoke-test', 'doctor', 'cron-lag', '--format=json' ) );
		expect( lag.events ).toBe( 1 );
		expect( lag.late ).toBe( 1 );
		expect( lag.hooks[ 0 ].hook ).toBe( 'ard_e2e_hook' );

		await page.goto( PAGE );
		const row = page.locator( '#ard-check-cron_lag' );
		await expect( row ).toContainText( 'Scheduled events wait too long', { timeout: 30_000 } );
		await expect( row ).toContainText( 'ard_e2e_hook' );
	} );
} );

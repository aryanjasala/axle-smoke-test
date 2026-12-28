// Regenerates .wordpress-org/screenshot-N.png (readme.txt "== Screenshots ==" and README.md).
// Run on demand: npm run screenshots
const { test, expect, wp } = require( './utils' );
const { STORAGE_STATE } = require( './utils/config' );
const { prepareSite, shot } = require( './utils/media' );
const { seedScreens, offer, setFixture, settleRuns, resetRuns } = require( './seed' );
const h = require( './doctor-helpers' );

const SCREEN = '/wp-admin/tools.php?page=axle-smoke-test';

test.describe( 'Screenshots', () => {
	let context;
	let page;
	let seeded;

	test.beforeAll( async ( { browser } ) => {
		test.setTimeout( 120_000 );
		prepareSite( 'Bean There Coffee' );
		seeded = seedScreens();
		context = await browser.newContext( { storageState: STORAGE_STATE, viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 } );
		page = await context.newPage();
	} );

	test.afterAll( async () => {
		await context.close();
		offer( '' );
		setFixture( '1.1' );
		resetRuns();
		h.unblacklist();
		h.cleanupSlowdown();
		h.reset();
	} );

	test( '1: a red run after an update, with the rollback', async () => {
		await page.goto( `${ SCREEN }&run=${ seeded.red }` );
		await expect( page.locator( '.ast-problems' ) ).toBeVisible();
		await shot( page, 1, { fullPage: true } );
	} );

	test( '2: the runs list', async () => {
		await page.goto( SCREEN );
		await expect( page.locator( '.ast-runs tbody tr' ) ).toHaveCount( 3 );
		await shot( page, 2 );
	} );

	test( '3: the check right after an update on the Plugins screen', async () => {
		test.setTimeout( 120_000 );
		settleRuns();
		offer( '1.2' );
		await page.goto( '/wp-admin/plugins.php?plugin_status=upgrade' );
		await page.locator( 'tr.plugin-update-tr[data-slug="smoke-fixture"] a.update-link' ).click();
		await expect( page.locator( '.ast-panel' ) ).toHaveAttribute( 'data-verdict', 'red', { timeout: 90_000 } );
		offer( '' );
		await shot( page, 3 );
		setFixture( '1.1' );
	} );

	test( '4: an amber run with a JavaScript error from the browser check', async () => {
		await page.goto( `${ SCREEN }&run=${ seeded.amber }` );
		await page.locator( '.ast-result-amber[data-tier="browser"]' ).scrollIntoViewIfNeeded();
		await shot( page, 4 );
	} );

	test( '5: settings', async () => {
		wp( 'axle-smoke-test', 'urls', 'add', '/checkout/', '--expect=200,302', '--label=Checkout' );
		await page.goto( `${ SCREEN }&tab=settings` );
		await shot( page, 5 );
		wp( 'option', 'delete', 'axle_smoke_test_urls' );
	} );

	test( '6: the server checks, with OPcache skipping wp-content', async () => {
		test.setTimeout( 180_000 );
		h.installFixture();
		h.reset();
		wp( 'axle-smoke-test', 'doctor', 'settings', '--host=pressable' );
		h.blacklistWpContent();
		h.runChecks();
		await page.goto( `${ SCREEN }&tab=server` );
		await expect( page.locator( '#ard-check-opcache_coverage .ard-badge' ) ).toHaveText( 'Critical' );
		await page.locator( '#ard-check-opcache_coverage .ard-why summary' ).click();
		await shot( page, 6 );
		h.unblacklist();
	} );

	test( '7: which update made the site slower, with Confirm it', async () => {
		test.setTimeout( 180_000 );
		// Seeding the runs queued a timing of its own. Left in the schedule, it would run between the update and the timing this picture is about.
		h.wpRun( 'cron', 'event', 'delete', 'axle_smoke_test_doctor_timing_run' );
		h.seedSlowdown();
		await page.goto( `${ SCREEN }&tab=server&section=compare&view=day` );
		await page.locator( '.ard-slowdown' ).getByRole( 'button', { name: /Confirm it/ } ).click();
		await expect( page.locator( '.ard-confirm-result--confirmed' ).first() ).toBeVisible();
		await page.evaluate( () => document.querySelector( '.ard-wrap h2' ).scrollIntoView( { block: 'start' } ) );
		await page.evaluate( () => window.scrollBy( 0, -60 ) );
		await shot( page, 7 );
		h.cleanupSlowdown();
	} );

	test( '8: the page cache test, with the cookie that makes every page skip the cache', async () => {
		h.seedPageCache( 'blocked' );
		await page.goto( `${ SCREEN }&tab=server&section=page-cache` );
		await expect( page.locator( '.ard-cache-pages' ) ).toBeVisible();
		await page.evaluate( () => document.querySelector( '#ard-cache-run' ).scrollIntoView( { block: 'start' } ) );
		await page.evaluate( () => window.scrollBy( 0, -60 ) );
		await shot( page, 8 );
	} );
} );

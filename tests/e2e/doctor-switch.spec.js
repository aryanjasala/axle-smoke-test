// The switch of the server checks, and the move from the old Axle Runtime Doctor plugin.
const { test, expect, wp } = require( './utils' );
const h = require( './doctor-helpers' );

const PAGE = '/wp-admin/tools.php?page=axle-smoke-test';
const SETTINGS = `${ PAGE }&tab=settings&section=server`;
const cronHooks = () => wp( 'cron', 'event', 'list', '--field=hook' );

test.describe( 'Server checks: on, off and moving over', () => {
	test.describe.configure( { mode: 'serial', timeout: 120_000 } );

	test.beforeAll( () => {
		h.removeOldPlugin();
		wp( 'axle-smoke-test', 'doctor', 'on' );
	} );

	test.afterAll( () => {
		h.removeOldPlugin();
		wp( 'axle-smoke-test', 'doctor', 'on' );
	} );

	test( 'turning them off removes the tab, the schedule and the REST routes, and on brings them back', async ( { page, request } ) => {
		await page.goto( `${ PAGE }&tab=server` );
		await expect( page.locator( '.nav-tab' ) ).toHaveText( [ 'Runs', 'Server', 'Settings' ] );
		expect( cronHooks() ).toContain( 'axle_smoke_test_doctor_daily' );

		await page.goto( SETTINGS );
		await page.getByRole( 'button', { name: 'Turn server checks off' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Server checks are off' );
		await expect( page.locator( '.nav-tab' ) ).toHaveText( [ 'Runs', 'Settings' ] );
		await expect( page.locator( '.ard-settings' ) ).toHaveCount( 0 );
		expect( cronHooks() ).not.toContain( 'axle_smoke_test_doctor_' );
		const routes = Object.keys( ( await ( await request.get( '/index.php?rest_route=/' ) ).json() ).routes );
		expect( routes.filter( ( route ) => route.includes( '/doctor' ) ) ).toEqual( [] );

		await page.getByRole( 'button', { name: 'Turn server checks on' } ).click();
		await expect( page.locator( '.nav-tab' ) ).toHaveText( [ 'Runs', 'Server', 'Settings' ] );
		await expect( page.locator( '.ard-settings' ) ).toBeVisible();
	} );

	test( 'WP-CLI turns them off and on, and the other commands are gone while they are off', () => {
		expect( wp( 'axle-smoke-test', 'doctor', 'off' ) ).toContain( 'The server checks are off.' );
		expect( h.wpRun( 'axle-smoke-test', 'doctor', 'hosts' ).status ).not.toBe( 0 );
		expect( wp( 'axle-smoke-test', 'doctor', 'on' ) ).toContain( 'The server checks are on.' );
		expect( h.wpRun( 'axle-smoke-test', 'doctor', 'hosts' ).status ).toBe( 0 );
	} );

	test( 'while the old plugin is active it does the job, and only the Server tab and its settings say so', async ( { page } ) => {
		h.reset();
		h.installOldPlugin();

		await page.goto( `${ PAGE }&tab=server` );
		await expect( page.locator( '.ard-conflict' ) ).toContainText( 'Axle Runtime Doctor runs these checks now' );
		await expect( page.locator( '.ard-run' ) ).toHaveCount( 0 );
		expect( h.wpRun( 'option', 'get', 'axle_smoke_test_doctor_settings' ).status ).not.toBe( 0 );
		expect( h.wpRun( 'axle-smoke-test', 'doctor', 'migrate' ).stderr ).toContain( 'still active' );

		for ( const url of [ PAGE, '/wp-admin/index.php', '/wp-admin/plugins.php' ] ) {
			await page.goto( url );
			await expect( page.locator( '.ard-conflict' ) ).toHaveCount( 0 );
		}
	} );

	test( 'the card links to the Deactivate action of WordPress and has no button of its own', async ( { page } ) => {
		await page.goto( `${ PAGE }&tab=server` );
		await expect( page.locator( '.ard-conflict form' ) ).toHaveCount( 0 );
		const link = page.locator( '.ard-conflict' ).getByRole( 'link', { name: 'Deactivate Runtime Doctor' } );
		await expect( link ).toHaveAttribute( 'href', /plugins\.php\?action=deactivate&plugin=axle-runtime-doctor%2Faxle-runtime-doctor\.php&_wpnonce=/ );
	} );

	test( 'deactivating it copies its data on the next request and the tab says what was left behind', async ( { page } ) => {
		await page.goto( `${ PAGE }&tab=server` );
		await page.locator( '.ard-conflict' ).getByRole( 'link', { name: 'Deactivate Runtime Doctor' } ).click();
		await expect( page ).toHaveURL( /plugins\.php/ );
		expect( h.wpRun( 'plugin', 'is-active', 'axle-runtime-doctor' ).status ).not.toBe( 0 );

		await page.goto( `${ PAGE }&tab=server` );
		await expect( page.locator( '.ard-moved.notice-warning' ) ).toContainText( 'Runtime Doctor is no longer active and its data is here' );
		await expect( page.locator( '.ard-moved.notice-warning' ) ).toContainText( 'Left behind: "Confirm it" is off' );
		await expect( page.locator( '.ard-conflict' ) ).toHaveCount( 0 );

		const settings = JSON.parse( wp( 'option', 'get', 'axle_smoke_test_doctor_settings', '--format=json' ) );
		expect( settings.host ).toBe( 'kinsta' );
		expect( settings.confirm ).toBe( false );
		expect( h.loaderInstalled() ).toBe( false );
		// The old data stays.
		expect( JSON.parse( wp( 'option', 'get', 'axle_runtime_doctor_settings', '--format=json' ) ).host ).toBe( 'kinsta' );
		// The old plugin switched "Confirm it" off as it was deactivated, so the message could not rely on its option.
		expect( JSON.parse( wp( 'option', 'get', 'axle_runtime_doctor_settings', '--format=json' ) ).confirm ).toBe( false );
		expect( wp( 'axle-smoke-test', 'doctor', 'migrate' ) ).toContain( 'Nothing to copy' );

		// One message: it does not come back.
		await page.reload();
		await expect( page.locator( '.ard-moved.notice-warning' ) ).toHaveCount( 0 );
	} );
} );

// Which update made the site slower: the update log, the timing run, the email,
// "Confirm it", and the guarantees around the must-use loader behind it.
const { test, expect, wp, wpEval, logInAs } = require( './utils' );
const h = require( './doctor-helpers' );

const PAGE = '/wp-admin/tools.php?page=axle-smoke-test&tab=server';
const DAY = `${ PAGE }&section=compare&view=day`;
const SLOW = 'ard-slow-plugin/ard-slow-plugin.php';
const MARKER = '<!-- ard-slow-plugin-loaded -->';
const PROBE = 'X-Axle-Smoke-Test-Doctor-Probe';
const json = ( ...args ) => JSON.parse( wp( ...args ) );

/** A token the way the plugin issues it for a request that leaves the slow plugin out. */
function issueToken( without = SLOW ) {
	return wpEval( `
		$token = \\AryanX\\Axle\\SmokeTest\\Doctor\\Probe::issue( 'timed' );
		\\AryanX\\Axle\\SmokeTest\\Doctor\\Timing\\Loader::allow( $token, ${ JSON.stringify( without ) } );
		echo $token;
	` );
}

test.describe( 'Which update made the site slower', () => {
	test.describe.configure( { mode: 'serial', timeout: 240_000 } );

	test.beforeAll( () => {
		h.reset();
		h.installFixture();
		h.installSlowPlugin();
	} );

	test.afterAll( () => {
		h.cleanupSlowdown();
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/ard-e2e.php' );` );
	} );

	test( 'an update is logged, the next timing names it, the email names it, and Confirm it points at the plugin', async ( { page, browser } ) => {
		// Probe rows other specs left behind (tokens that were issued and never used) are not this test's business.
		wpEval( "global $wpdb; $wpdb->query( \"DELETE FROM {$wpdb->options} WHERE option_name LIKE 'axle_smoke_test_doctor_probe_%'\" );" );
		h.seedSlowdown();

		// The update went on the log with the versions before and after.
		const updates = json( 'option', 'get', 'axle_smoke_test_doctor_updates', '--format=json' );
		expect( updates ).toHaveLength( 1 );
		expect( updates[ 0 ] ).toMatchObject( { type: 'plugin', name: 'Slow Fixture', from: '1.0.0', to: '1.1.0', file: SLOW } );

		// Two timings: the baseline and the one after the update, which matched the slowdown to it.
		const runs = json( 'option', 'get', 'axle_smoke_test_doctor_timings', '--format=json' );
		expect( runs ).toHaveLength( 2 );
		expect( runs[ 1 ].source ).toBe( 'update' );
		expect( runs[ 1 ].updates ).toEqual( [ updates[ 0 ].id ] );
		expect( runs[ 1 ].regressions ).toHaveLength( 1 );
		expect( runs[ 1 ].regressions[ 0 ].delta ).toBeGreaterThan( 300 );
		expect( runs[ 1 ].regressions[ 0 ].summary ).toMatch( /^Home page server time went from \d+ ms to \d+ ms after Slow Fixture 1\.0\.0 to 1\.1\.0 on \w+day\.$/ );
		expect( runs[ 0 ].pages[ '/' ].samples ).toHaveLength( 5 );
		expect( runs[ 0 ].pages[ '/' ].cached ).toBe( false );

		// The email says which update.
		const mail = json( 'option', 'get', 'ard_e2e_mail', '--format=json' );
		expect( mail ).toHaveLength( 1 );
		expect( mail[ 0 ].to ).toEqual( [ 'ops@example.com' ] );
		expect( mail[ 0 ].subject ).toContain( 'A page got slower: Home page server time went from' );
		expect( mail[ 0 ].subject ).toContain( 'after Slow Fixture 1.0.0 to 1.1.0' );

		// The screen shows it, and the update is on the timeline.
		await page.goto( DAY );
		await expect( page.locator( '.ard-slowdown' ) ).toContainText( 'after Slow Fixture 1.0.0 to 1.1.0' );
		await expect( page.locator( '.ard-timings tr[data-page="/"]' ) ).toContainText( 'Home page' );
		await expect( page.locator( '.ard-tl--update' ) ).toContainText( 'Slow Fixture 1.0.0 to 1.1.0' );
		await expect( page.locator( '.ard-tl--run' ) ).toHaveCount( 2 );

		// Confirm it: the page is loaded once without the plugin, and the plugin is named.
		await page.locator( '.ard-slowdown' ).getByRole( 'button', { name: /Confirm it/ } ).click();
		await expect( page.locator( '.ard-notice' ) ).toContainText( 'so Slow Fixture adds about' );
		await expect( page.locator( '.ard-slowdown .ard-confirm-result--confirmed' ) ).toBeVisible();
		const kept = json( 'option', 'get', 'axle_smoke_test_doctor_confirmations', '--format=json' );
		const result = kept[ updates[ 0 ].id ];
		expect( result.verdict ).toBe( 'confirmed' );
		expect( result.with_ms - result.without_ms ).toBeGreaterThan( 300 );
		expect( result.status ).toBe( 200 );

		// Nothing was switched off: the plugin is still active and every visitor still gets it.
		expect( h.wpRun( 'plugin', 'is-active', 'ard-slow-plugin' ).status ).toBe( 0 );
		expect( json( 'option', 'get', 'active_plugins', '--format=json' ) ).toContain( SLOW );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		expect( await ( await visitor.request.get( '/' ) ).text() ).toContain( MARKER );
		await visitor.close();
		// The one-time rows are gone.
		expect( wpEval( "global $wpdb; echo implode( ',', $wpdb->get_col( \"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'axle_smoke_test_doctor_probe_%'\" ) );" ) ).toBe( '' );
	} );

	test( 'WP-CLI lists the timings and the updates, and confirms an update', () => {
		const timing = JSON.parse( h.wpRun( 'axle-smoke-test', 'doctor', 'timing', 'list', '--format=json' ).stdout );
		expect( timing ).toHaveLength( 2 );
		expect( timing[ 0 ] ).toMatchObject( { page: '/', slower: 'yes', source: 'update' } );

		const updates = JSON.parse( h.wpRun( 'axle-smoke-test', 'doctor', 'updates', '--format=json' ).stdout );
		expect( updates[ 0 ] ).toMatchObject( { name: 'Slow Fixture', from: '1.0.0', to: '1.1.0' } );

		const confirm = JSON.parse( h.wpRun( 'axle-smoke-test', 'doctor', 'confirm', updates[ 0 ].id, '--format=json' ).stdout );
		expect( confirm[ 0 ] ).toMatchObject( { plugin: 'Slow Fixture', verdict: 'confirmed' } );

		const unknown = h.wpRun( 'axle-smoke-test', 'doctor', 'confirm', 'nosuchid' );
		expect( unknown.status ).toBe( 1 );
		expect( unknown.stderr ).toContain( 'not a plugin that is active now' );

		// --page picks the page. WP-CLI keeps --url for itself, so that flag never reached the command.
		const picked = `${ wp( 'option', 'get', 'home' ).replace( /\/$/, '' ) }/?ard-e2e=page`;
		const onPage = JSON.parse( h.wpRun( 'axle-smoke-test', 'doctor', 'confirm', updates[ 0 ].id, `--page=${ picked }`, '--format=json' ).stdout );
		expect( onPage[ 0 ] ).toMatchObject( { plugin: 'Slow Fixture' } );
		expect( json( 'option', 'get', 'axle_smoke_test_doctor_confirmations', '--format=json' )[ updates[ 0 ].id ].url ).toBe( picked );
		const outside = h.wpRun( 'axle-smoke-test', 'doctor', 'confirm', updates[ 0 ].id, '--page=https://example.org/' );
		expect( outside.status ).toBe( 1 );
		expect( outside.stderr ).toContain( 'not a page of this site' );
	} );

	test( 'a plugin that is not the cause is cleared', () => {
		// The page is as fast with the plugin as without it, so leaving the plugin out saves nothing.
		wp( 'option', 'update', 'ard_e2e_slow_ms', '0' );
		const update = json( 'option', 'get', 'axle_smoke_test_doctor_updates', '--format=json' )[ 0 ].id;
		const confirm = JSON.parse( h.wpRun( 'axle-smoke-test', 'doctor', 'confirm', update, '--format=json' ).stdout );
		expect( confirm[ 0 ].verdict ).toBe( 'not' );
		expect( json( 'option', 'get', 'axle_smoke_test_doctor_confirmations', '--format=json' )[ update ].message ).toContain( 'is not the cause' );
	} );

	test( 'a forged, malformed, expired or reused token never changes a front-end request', async ( { browser } ) => {
		wp( 'option', 'update', 'ard_e2e_slow_ms', '0' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const get = async ( headers = {}, method = 'get' ) => ( await visitor.request[ method ]( '/', { headers } ) ).text();

		// A visitor: every plugin loads.
		expect( await get() ).toContain( MARKER );
		// A made-up token, a token of the wrong shape, an empty one.
		expect( await get( { [ PROBE ]: 'F'.repeat( 40 ) } ) ).toContain( MARKER );
		expect( await get( { [ PROBE ]: 'short' } ) ).toContain( MARKER );
		expect( await get( { [ PROBE ]: ' ' } ) ).toContain( MARKER );

		// A real token works once: the first request leaves the plugin out, the second, with the same token, does not.
		const token = issueToken();
		expect( token ).toMatch( /^[A-Za-z0-9]{40}$/ );
		expect( await get( { [ PROBE ]: token } ) ).not.toContain( MARKER );
		expect( await get( { [ PROBE ]: token } ) ).toContain( MARKER );
		expect( await get() ).toContain( MARKER );

		// An expired token does nothing, and a token that is only valid for a POST request does nothing either.
		const old = issueToken();
		wpEval( `$n = \\AryanX\\Axle\\SmokeTest\\Doctor\\Timing\\Loader::row_name( ${ JSON.stringify( old ) } ); $r = get_option( $n ); $r['expires'] = time() - 5; update_option( $n, $r );` );
		expect( await get( { [ PROBE ]: old } ) ).toContain( MARKER );
		const post = issueToken();
		expect( await get( { [ PROBE ]: post }, 'post' ) ).toContain( MARKER );

		// A token for a plugin that does not exist, and for this plugin: nothing is left out.
		expect( await get( { [ PROBE ]: issueToken( 'nothing/nothing.php' ) } ) ).toContain( MARKER );
		const self = issueToken( 'axle-smoke-test/axle-smoke-test.php' );
		expect( await get( { [ PROBE ]: self } ) ).toContain( MARKER );
		expect( h.wpRun( 'plugin', 'is-active', 'axle-smoke-test' ).status ).toBe( 0 );

		// A forged token on the REST probe is refused as before.
		const rest = await visitor.request.post( '/index.php?rest_route=/axle-smoke-test/v1/doctor/probe', { headers: { [ PROBE ]: 'F'.repeat( 40 ) }, data: {} } );
		expect( rest.status() ).toBe( 401 );
		await visitor.close();
	} );

	test( 'a page loaded without a plugin changes nothing for the next visitor, even right after', async ( { browser } ) => {
		wp( 'option', 'update', 'ard_e2e_slow_ms', '0' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const token = issueToken();
		const [ without, plain ] = await Promise.all( [
			visitor.request.get( '/', { headers: { [ PROBE ]: token } } ).then( ( r ) => r.text() ),
			visitor.request.get( '/' ).then( ( r ) => r.text() ),
		] );
		expect( without ).not.toContain( MARKER );
		expect( plain ).toContain( MARKER );
		await visitor.close();
	} );
} );

test.describe( 'The Confirm it loader is opt-in and goes away', () => {
	test.describe.configure( { mode: 'serial', timeout: 240_000 } );

	test.beforeAll( () => {
		h.reset();
		h.installFixture();
		h.installSlowPlugin();
	} );

	test.afterAll( () => {
		h.cleanupSlowdown();
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/ard-e2e.php' );` );
	} );

	test( 'it is not written until the setting is on, and it is removed when the setting goes off', () => {
		expect( h.loaderInstalled() ).toBe( false );
		wp( 'axle-smoke-test', 'doctor', 'settings', '--confirm=on' );
		expect( h.loaderInstalled() ).toBe( true );
		expect( wpEval( "echo file_get_contents( WPMU_PLUGIN_DIR . '/axle-smoke-test-doctor-confirm.php' );" ) ).toContain( 'AXLE_SMOKE_TEST_DOCTOR_CONFIRM_LOADER' );
		wp( 'axle-smoke-test', 'doctor', 'settings', '--confirm=off' );
		expect( h.loaderInstalled() ).toBe( false );
	} );

	test( 'with it off, a token row does nothing and Confirm it refuses', () => {
		const token = issueToken();
		expect( wpEval( `echo get_option( \\AryanX\\Axle\\SmokeTest\\Doctor\\Timing\\Loader::row_name( ${ JSON.stringify( token ) } ) ) ? 'row' : 'none';` ) ).toBe( 'none' );
		const refused = h.wpRun( 'axle-smoke-test', 'doctor', 'confirm', 'abc' );
		expect( refused.status ).toBe( 1 );
		expect( refused.stderr ).toContain( 'Turn on "Confirm it"' );
	} );

	test( 'it is removed, and stays off, when the plugin is deactivated', () => {
		wp( 'axle-smoke-test', 'doctor', 'settings', '--confirm=on' );
		expect( h.loaderInstalled() ).toBe( true );
		wp( 'plugin', 'deactivate', 'axle-smoke-test' );
		expect( h.loaderInstalled() ).toBe( false );
		wp( 'plugin', 'activate', 'axle-smoke-test' );
		expect( h.loaderInstalled() ).toBe( false );
		expect( json( 'option', 'get', 'axle_smoke_test_doctor_settings', '--format=json' ).confirm ).toBe( false );
	} );

	test( 'it is removed on uninstall, with the data the feature kept', () => {
		h.seedSlowdown();
		expect( h.loaderInstalled() ).toBe( true );
		wpEval( "define( 'WP_UNINSTALL_PLUGIN', 'axle-smoke-test/axle-smoke-test.php' ); include WP_PLUGIN_DIR . '/axle-smoke-test/uninstall.php';" );
		expect( h.loaderInstalled() ).toBe( false );
		for ( const option of [ 'axle_smoke_test_doctor_updates', 'axle_smoke_test_doctor_timings', 'axle_smoke_test_doctor_confirmations', 'axle_smoke_test_doctor_settings' ] ) {
			expect( h.wpRun( 'option', 'get', option ).status ).toBe( 1 );
		}
		expect( h.wpRun( 'cron', 'event', 'list', '--format=csv' ).stdout ).not.toContain( 'axle_smoke_test_doctor_timing_run' );
	} );

	test( 'someone without the capability cannot time the pages or confirm an update', async ( { browser } ) => {
		h.seedSlowdown();
		const update = json( 'option', 'get', 'axle_smoke_test_doctor_updates', '--format=json' )[ 0 ].id;
		h.wpRun( 'user', 'delete', 'ard-editor', '--yes' );
		wp( 'user', 'create', 'ard-editor', 'ard-editor@example.com', '--role=editor', '--user_pass=ard-editor-pass' );
		try {
			const { context, page } = await logInAs( browser, 'ard-editor', 'ard-editor-pass' );
			for ( const action of [ 'axle_smoke_test_doctor_confirm', 'axle_smoke_test_doctor_measure' ] ) {
				const response = await page.request.post( '/wp-admin/admin-post.php', { form: { action, event: update } } );
				expect( response.status() ).toBe( 403 );
			}
			const screen = await page.request.get( DAY );
			expect( screen.status() ).toBe( 403 );
			await context.close();
		} finally {
			wp( 'user', 'delete', 'ard-editor', '--yes' );
		}
		// The admin without a valid nonce is refused too.
		const admin = await browser.newContext( { storageState: require( 'path' ).join( __dirname, '.auth', 'admin.json' ) } );
		const response = await admin.request.post( '/wp-admin/admin-post.php', { form: { action: 'axle_smoke_test_doctor_confirm', event: update } } );
		expect( response.status() ).toBe( 403 );
		await admin.close();
		expect( h.wpRun( 'option', 'get', 'axle_smoke_test_doctor_confirmations' ).status ).toBe( 1 );
	} );

	test( 'only the last Smoke Test result of a run starts a timing', () => {
		h.reset();
		wpEval( "do_action( 'axle_smoke_test_run_finished', array( 'id' => 'r1', 'verdict' => 'green', 'source' => 'manual', 'finished' => time(), 'final' => false ), array() );" );
		expect( h.wpRun( 'cron', 'event', 'list', '--format=csv' ).stdout ).not.toContain( 'axle_smoke_test_doctor_timing_run' );
		wpEval( "do_action( 'axle_smoke_test_run_finished', array( 'id' => 'r1', 'verdict' => 'green', 'source' => 'manual', 'finished' => time(), 'final' => true ), array() );" );
		expect( h.wpRun( 'cron', 'event', 'list', '--format=csv' ).stdout ).toContain( 'axle_smoke_test_doctor_timing_run' );
	} );

	test( 'the Server tab has four sections', async ( { page } ) => {
		h.seedSlowdown();
		h.runChecks();
		await page.goto( PAGE );
		await expect( page.locator( '.nav-tab' ) ).toHaveText( [ 'Runs', 'Server', 'Settings' ] );

		await page.goto( `${ PAGE }&section=compare` );
		await expect( page.locator( '.subsubsub a.current' ) ).toHaveText( 'Compare with another day' );
		await expect( page.locator( '#ard-timeline' ) ).toBeVisible();
		await page.locator( '.subsubsub' ).getByRole( 'link', { name: 'Compare with another site' } ).click();
		await expect( page.locator( '#ard-compare' ) ).toBeVisible();

		// A row of "Each check over time" opens its check.
		await page.goto( DAY );
		await page.locator( '.ard-history-checks tr[data-check="php_branch"] th a' ).click();
		await expect( page ).toHaveURL( /section=checks.*#ard-check-php_branch/ );
		await expect( page.locator( '#ard-check-php_branch' ) ).toBeVisible();
	} );

	test( 'the tables of History, Slow queries and the autoload list scroll inside their card at 360 px', async ( { page } ) => {
		h.runChecks();
		await page.setViewportSize( { width: 360, height: 800 } );
		await page.goto( DAY );
		for ( const table of [ '.ard-history-checks', '.ard-snapshots' ] ) {
			await expect( page.locator( `.axle-scroll ${ table }` ) ).toHaveCount( 1 );
		}
		await page.goto( PAGE );
		await page.locator( '#ard-check-db_slow_queries .ard-slow-details summary' ).click();
		await expect( page.locator( '.axle-scroll .ard-slow' ) ).toHaveCount( 1 );
		const overflow = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
		expect( overflow ).toBeLessThanOrEqual( 1 );
	} );
} );

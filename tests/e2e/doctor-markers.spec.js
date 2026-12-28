const { test, expect, wp } = require( './utils' );
const h = require( './doctor-helpers' );

const PAGE = '/wp-admin/tools.php?page=axle-smoke-test&tab=server';

test.describe( 'Axle Smoke Test: server change markers', () => {
	test.beforeAll( () => {
		h.installFixture();
	} );

	test.beforeEach( () => {
		h.reset();
	} );

	test.afterAll( () => {
		h.reset();
	} );

	test( 'a PHP version change between runs lands on the timeline', async ( { page } ) => {
		wp( 'option', 'update', 'axle_smoke_test_doctor_markers', JSON.stringify( { markers: { php: '5.6.0', server: 'old', object_cache: '', opcache: '1' }, logged: {} } ), '--format=json' );

		await page.goto( PAGE );
		await expect( page.locator( '.ard-summary' ) ).toBeVisible( { timeout: 30_000 } );

		const updates = JSON.parse( wp( 'axle-smoke-test', 'doctor', 'updates', '--format=json' ) );
		const php = updates.find( ( row ) => 'php' === row.type );
		expect( php ).toBeTruthy();
		expect( php.from ).toBe( '5.6.0' );
	} );
} );

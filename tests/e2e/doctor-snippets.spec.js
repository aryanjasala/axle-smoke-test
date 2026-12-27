const { test, expect, wpEval } = require( './utils' );
const h = require( './doctor-helpers' );

const PAGE = '/wp-admin/tools.php?page=axle-smoke-test&tab=server';

test.describe( 'Axle Smoke Test: settings snippets', () => {
	test.beforeAll( () => {
		h.installFixture();
	} );

	test.beforeEach( () => {
		h.reset();
	} );

	test.afterAll( () => {
		h.reset();
	} );

	test( 'a failing PHP setting shows the exact lines, and Test again runs the check', async ( { page } ) => {
		await page.goto( PAGE );
		await expect( page.locator( '.ard-summary' ) ).toBeVisible( { timeout: 30_000 } );
		wpEval( `
			$report = get_site_option( 'axle_smoke_test_doctor_report' );
			$report['results']['php_memory']['status']  = 'recommended';
			$report['results']['php_memory']['summary'] = 'Memory is tight';
			update_site_option( 'axle_smoke_test_doctor_report', $report );
		` );

		await page.goto( PAGE );
		const card = page.locator( '#ard-check-php_memory .ard-fix' );
		await card.locator( '> summary' ).click();
		await expect( card.locator( '.ard-snippet-table' ) ).toContainText( 'memory_limit' );
		await expect( card.locator( 'textarea.code' ).first() ).toHaveValue( /memory_limit = (256|512)M/ );

		await card.getByRole( 'button', { name: 'Test again after you applied it' } ).click();
		await expect( page.locator( '.ard-notice' ) ).toContainText( 'checked again' );
	} );
} );

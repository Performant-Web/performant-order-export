import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
const JOB = 'a'.repeat( 32 );
const API = /perfexport(\/|%2F)v1(\/|%2F)exports/;

// Cancel clicked while the last progress poll is in flight and the job has just finished: the screen
// must show one Download button, not one per answer it received.
test.describe( 'Export screen: cancel after the job finished', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'shows one Download button when Cancel is refused with 409', async ( { page } ) => {
		const done = { id: JOB, status: 'done', total: 3, written: 3, rows: 3, percent: 100, file_id: 'f', download_url: 'http://localhost/x.csv' };
		await page.route( API, async ( route ) => {
			// apiFetch sends DELETE as a POST with this override header.
			const method = route.request().headers()[ 'x-http-method-override' ] ?? route.request().method();
			const json = ( status: number, body: object ) => route.fulfill( { status, contentType: 'application/json', body: JSON.stringify( body ) } );
			if ( route.request().url().includes( 'current' ) ) {
				return route.fulfill( { status: 204 } );
			}
			if ( 'POST' === method ) {
				return json( 200, { ...done, status: 'running', written: 0, rows: 0, percent: 0 } );
			}
			if ( 'DELETE' === method ) {
				return json( 409, { code: 'perfexport_not_running', message: 'This export is not running.' } );
			}
			// The poll answers slowly, so Cancel is clicked while it is in flight.
			await new Promise( ( resolve ) => setTimeout( resolve, 1500 ) );
			return json( 200, done );
		} );

		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
		const cancel = page.getByRole( 'button', { name: 'Cancel' } );
		await expect( cancel ).toBeVisible();
		// The first poll fires 2 s after the start; click Cancel 0.5 s into its answer.
		await page.waitForTimeout( 2500 );
		await cancel.click( { force: true } );

		await expect( page.locator( '#perfexport-message' ) ).toContainText( 'Done: 3 orders, 3 rows.', { timeout: 10000 } );
		await page.waitForTimeout( 2500 );
		await expect( page.locator( '#perfexport-result a.button', { hasText: 'Download' } ) ).toHaveCount( 1 );
	} );
} );

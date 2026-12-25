import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
const JOB = 'a'.repeat( 32 );
const API = /perfexport(\/|%2F)v1(\/|%2F)exports/;
// The first progress poll (held in flight) answers with HELD_URL; the poll that Cancel's refusal
// triggers answers at once with FIRST_URL. The last answer to land must be the one that is shown.
const HELD_URL = 'http://localhost/held.csv';
const FIRST_URL = 'http://localhost/first.csv';

// Cancel clicked while the last progress poll is in flight and the job has just finished: the screen
// must show one Download button, not one per answer it received.
test.describe( 'Export screen: cancel after the job finished', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'shows one Download button when Cancel is refused with 409', async ( { page } ) => {
		const done = ( download_url: string ) => ( { id: JOB, status: 'done', total: 3, written: 3, rows: 3, percent: 100, file_id: 'f', download_url } );
		// Resolved when the first poll arrives; the test releases the held answer with `release`.
		let markPollArrived!: () => void;
		const pollArrived = new Promise< void >( ( resolve ) => {
			markPollArrived = resolve;
		} );
		let release!: () => void;
		const released = new Promise< void >( ( resolve ) => {
			release = resolve;
		} );
		// Resolved when the poll that the refused Cancel triggers arrives.
		let markSecondPollArrived!: () => void;
		const secondPollArrived = new Promise< void >( ( resolve ) => {
			markSecondPollArrived = resolve;
		} );
		let polls = 0;

		await page.route( API, async ( route ) => {
			// apiFetch sends DELETE as a POST with this override header.
			const method = route.request().headers()[ 'x-http-method-override' ] ?? route.request().method();
			const json = ( status: number, body: object ) => route.fulfill( { status, contentType: 'application/json', body: JSON.stringify( body ) } );
			if ( route.request().url().includes( 'current' ) ) {
				return route.fulfill( { status: 204 } );
			}
			if ( 'POST' === method ) {
				return json( 200, { ...done( FIRST_URL ), status: 'running', written: 0, rows: 0, percent: 0 } );
			}
			if ( 'DELETE' === method ) {
				return json( 409, { code: 'perfexport_not_running', message: 'This export is not running.' } );
			}
			polls++;
			if ( 1 === polls ) {
				// Hold the first poll in flight until the test has clicked Cancel and seen it refused.
				markPollArrived();
				await released;
				return json( 200, done( HELD_URL ) );
			}
			markSecondPollArrived();
			return json( 200, done( FIRST_URL ) );
		} );

		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
		const cancel = page.getByRole( 'button', { name: 'Cancel' } );
		await expect( cancel ).toBeVisible();
		// Registered before the first poll is sent, so it resolves with the held poll's answer.
		const heldPoll = page.waitForResponse( ( response ) => 'GET' === response.request().method() && ! response.url().includes( 'current' ) );
		await pollArrived;
		const refused = page.waitForResponse( ( response ) => 409 === response.status() );
		await cancel.click( { force: true } );
		await refused;
		// The refusal makes the screen poll again; let that answer land first, so the held answer is applied last.
		await secondPollArrived;
		const downloads = page.locator( '#perfexport-result a.button', { hasText: 'Download' } );
		await expect( downloads.last() ).toHaveAttribute( 'href', FIRST_URL );

		release();
		await expect( page.locator( '#perfexport-message' ) ).toContainText( 'Done: 3 orders, 3 rows.', { timeout: 10000 } );
		await heldPoll;
		await expect( downloads.last() ).toHaveAttribute( 'href', HELD_URL );
		await expect( downloads ).toHaveCount( 1 );
	} );
} );

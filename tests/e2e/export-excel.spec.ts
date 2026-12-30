import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
// A currency no other spec uses, so the filters match only this spec's order.
const CURRENCY = 'NOK';

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

// SPEC §9 v0.3: choose Excel in the profile, export and download → an .xlsx zip (F11).
test.describe( 'Excel export', () => {
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { Performant\\OrderExport\\ExportJob::cancel( $id ); }' );
		orderId = Number(
			phpEval( `$o = wc_create_order(); $o->set_currency( "${ CURRENCY }" ); $o->set_total( "12.50" ); $o->set_date_paid( time() ); $o->set_status( "completed" ); $o->save(); echo $o->get_id();` )
		);
	} );

	test.afterAll( () => {
		phpEval( `$o = wc_get_order( ${ orderId } ); if ( $o ) { $o->delete( true ); } delete_option( "perfexport_profiles" );` );
		testsCli( 'rm -rf wp-content/uploads/performant-order-export' );
	} );

	test( 'an Excel profile downloads an .xlsx file', async ( { page } ) => {
		const today = phpEval( 'echo wp_date( "Y-m-d" );' );
		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByRole( 'link', { name: 'New profile' } ).click();
		await page.getByLabel( 'Name', { exact: true } ).fill( 'Excel flow' );
		await expect( page.locator( '#perfexport-file-delimiter' ) ).toBeVisible();
		await page.getByLabel( 'Excel (.xlsx)' ).check();
		await expect( page.locator( '#perfexport-file-delimiter' ) ).toBeHidden();
		await page.getByRole( 'button', { name: 'Save profile' } ).click();
		await expect( page.getByText( 'Profile saved.' ) ).toBeVisible();

		await page.getByLabel( 'From', { exact: true } ).fill( today );
		await page.getByLabel( 'To', { exact: true } ).fill( today );
		await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );
		await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
		const download = page.locator( '#perfexport-download' );
		// Run the batches directly instead of waiting on WP-Cron (see summary-by-product.spec.ts).
		await expect( async () => {
			const ran = phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { as_unschedule_all_actions( Performant\\OrderExport\\ExportJob::HOOK, array( $id ), Performant\\OrderExport\\ExportJob::GROUP ); Performant\\OrderExport\\ExportJob::run_batch( $id ); echo "ran"; }' );
			expect( ran ).toBe( 'ran' );
		} ).toPass( { timeout: 15000 } );
		await expect( download ).toBeVisible( { timeout: 30000 } );

		const response = await page.request.get( ( await download.getAttribute( 'href' ) ) ?? '' );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'content-disposition' ] ).toMatch( /filename="[^"]+\.xlsx"/ );
		expect( ( await response.body() ).subarray( 0, 2 ).toString( 'latin1' ) ).toBe( 'PK' );
	} );
} );

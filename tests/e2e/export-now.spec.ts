import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
// A currency no other spec uses, so the filters match only this spec's orders.
const CURRENCY = 'ISK';
const TOTALS = [ '12.34', '56.78', '90.12' ];

type Order = { id: number; number: string; total: string };

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

/** Three completed orders, created today in the spec's currency, through WooCommerce's API. */
function createOrders(): Order[] {
	const php = [
		'$out = array();',
		`foreach ( array( ${ TOTALS.map( ( t ) => `'${ t }'` ).join( ', ' ) } ) as $total ) {`,
		`$o = wc_create_order(); $o->set_currency( '${ CURRENCY }' ); $o->set_total( $total );`,
		'$o->set_date_paid( time() ); $o->set_status( "completed" ); $o->save();',
		'$out[] = array( "id" => $o->get_id(), "number" => $o->get_order_number(), "total" => $total );',
		'}',
		'echo wp_json_encode( $out );',
	].join( ' ' );
	return JSON.parse( phpEval( php ) );
}

function parseCsv( body: string ): string[][] {
	const lines = body.replace( /^﻿/, '' ).split( /\r?\n/ ).filter( ( line ) => line.trim() );
	const delimiter = lines[ 0 ].includes( ';' ) && ! lines[ 0 ].includes( ',' ) ? ';' : ',';
	return lines.map( ( line ) => line.split( delimiter ).map( ( cell ) => cell.replace( /^"|"$/g, '' ) ) );
}

// SPEC §9: Export now with the starter profile → the downloaded file's rows match the fixture orders (F1).
test.describe( 'Export now', () => {
	let orders: Order[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		// A job left running by an earlier attempt would hold the screen.
		phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { Performant\\OrderExport\\ExportJob::cancel( $id ); }' );
		orders = createOrders();
	} );

	test.afterAll( () => {
		phpEval( `foreach ( array( ${ orders.map( ( o ) => o.id ).join( ', ' ) } ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }` );
		testsCli( 'rm -rf wp-content/uploads/performant-order-export' );
	} );

	test( 'Bookkeeping: preview, export and download match the orders', async ( { page } ) => {
		const today = phpEval( 'echo wp_date( "Y-m-d" );' );
		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await expect( page.getByRole( 'heading', { name: 'Order Export' } ) ).toBeVisible();
		await expect( page.getByLabel( 'Profile', { exact: true } ) ).toHaveValue( 'bookkeeping' );

		await page.getByLabel( 'From', { exact: true } ).fill( today );
		await page.getByLabel( 'To', { exact: true } ).fill( today );
		await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );

		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( page.locator( '#perfexport-result table tbody tr' ) ).toHaveCount( 3 );

		await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
		const download = page.locator( '#perfexport-download' );
		await expect( async () => {
			if ( ! ( await download.isVisible() ) ) {
				// Nudge Action Scheduler through WP-Cron in a web request: WP-CLI on the dev stack starts
				// near its 128 MB limit and runs out of memory running a batch.
				await page.request.get( '/wp-cron.php?doing_wp_cron' );
			}
			await expect( download ).toBeVisible( { timeout: 3000 } );
		} ).toPass( { timeout: 60000 } );
		await expect( page.locator( '#perfexport-message' ) ).toContainText( 'Done: 3 orders, 3 rows.' );

		// The Past exports section is swapped in after Done (refreshHistory()), newest first, while the
		// Done notice and its Download button stay.
		const newest = page.locator( '#perfexport-history tbody tr' ).first();
		await expect( newest ).toContainText( /Expires in/ );
		await expect( newest.locator( 'td' ).nth( 2 ) ).toHaveText( '3' );
		await expect( newest.locator( 'td' ).nth( 3 ) ).toHaveText( '3' );
		await expect( newest.getByRole( 'link', { name: 'Download' } ) ).toBeVisible();
		await expect( page.locator( '#perfexport-message' ) ).toContainText( 'Done: 3 orders, 3 rows.' );
		await expect( download ).toBeVisible();

		const response = await page.request.get( ( await download.getAttribute( 'href' ) ) ?? '' );
		expect( response.status() ).toBe( 200 );
		const [ header, ...rows ] = parseCsv( await response.text() );
		const number = header.indexOf( 'Order number' );
		const total = header.indexOf( 'Total' );
		expect( rows.map( ( row ) => [ row[ number ], Number( row[ total ] ) ] ) ).toEqual(
			[ ...orders ].sort( ( a, b ) => a.id - b.id ).map( ( o ) => [ o.number, Number( o.total ) ] )
		);
	} );
} );

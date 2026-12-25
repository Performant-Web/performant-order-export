import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
// A currency no other spec uses, so the filters match only this spec's orders.
const CURRENCY = 'SEK';
const NAME = 'Summary flow';

type Expected = [ string, string, string, string, string ];

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

function parseCsv( body: string ): string[][] {
	const lines = body.replace( /^﻿/, '' ).split( /\r?\n/ ).filter( ( line ) => line.trim() );
	return lines.map( ( line ) => line.split( ',' ).map( ( cell ) => cell.replace( /^"|"$/g, '' ) ) );
}

// SPEC §9 v0.2: choose Summary by product, preview and export → totals per product and currency (F10).
test.describe( 'Summary by product', () => {
	let orderIds: number[] = [];
	let productIds: number[] = [];
	let expected: Expected[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { Performant\\OrderExport\\ExportJob::cancel( $id ); }' );
		const php = [
			'$products = array();',
			'foreach ( array( "Zeta mug", "Alpha mug" ) as $name ) { $p = new WC_Product_Simple(); $p->set_name( $name ); $p->set_regular_price( "10" ); $p->save(); $products[ $name ] = $p; }',
			'$orders = array();',
			'foreach ( array( array( "Alpha mug" => 2, "Zeta mug" => 1 ), array( "Alpha mug" => 1 ) ) as $lines ) {',
			`$o = wc_create_order(); $o->set_currency( "${ CURRENCY }" );`,
			'foreach ( $lines as $name => $qty ) { $o->add_product( $products[ $name ], $qty ); }',
			'$o->calculate_totals( false ); $o->set_date_paid( time() ); $o->set_status( "completed" ); $o->save(); $orders[] = $o->get_id(); }',
			'$rows = array();',
			'foreach ( array( "Alpha mug" => 3, "Zeta mug" => 1 ) as $name => $qty ) {',
			`$rows[] = array( (string) $products[ $name ]->get_id(), $name, "${ CURRENCY }", (string) $qty, number_format( 10 * $qty, wc_get_price_decimals(), ".", "" ) );`,
			'}',
			'echo wp_json_encode( array( "orders" => $orders, "products" => array_map( static fn( $p ) => $p->get_id(), array_values( $products ) ), "rows" => $rows ) );',
		].join( ' ' );
		const data = JSON.parse( phpEval( php ) );
		orderIds = data.orders;
		productIds = data.products;
		expected = data.rows;
	} );

	test.afterAll( () => {
		phpEval( `foreach ( array( ${ orderIds.join( ', ' ) } ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } } foreach ( array( ${ productIds.join( ', ' ) } ) as $id ) { wp_delete_post( $id, true ); } delete_option( "perfexport_profiles" );` );
		testsCli( 'rm -rf wp-content/uploads/performant-order-export' );
	} );

	test( 'a summary profile previews and exports totals per product and currency', async ( { page } ) => {
		const today = phpEval( 'echo wp_date( "Y-m-d" );' );
		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByRole( 'link', { name: 'New profile' } ).click();
		await page.getByLabel( 'Name', { exact: true } ).fill( NAME );
		await expect( page.locator( '#perfexport-picker' ) ).toBeVisible();

		await page.getByLabel( 'Summary by product' ).check();
		await expect( page.locator( '#perfexport-picker' ) ).toBeHidden();
		await expect( page.locator( '#perfexport-summary-note' ) ).toContainText( 'Summary by product has fixed columns: Product ID, Product, Currency' );
		await page.getByRole( 'button', { name: 'Save profile' } ).click();
		await expect( page.getByText( 'Profile saved.' ) ).toBeVisible();

		await page.getByLabel( 'From', { exact: true } ).fill( today );
		await page.getByLabel( 'To', { exact: true } ).fill( today );
		await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		const table = page.locator( '#perfexport-result table' );
		await expect( table.locator( 'thead th' ) ).toHaveCount( 8 );
		await expect( table.locator( 'tbody tr' ) ).toHaveCount( 2 );
		await expect( page.locator( '#perfexport-result' ) ).toContainText( 'Preview totals cover at most the first 50 matching orders.' );

		await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
		const download = page.locator( '#perfexport-download' );
		// Run the job's batches directly instead of waiting on WP-Cron: its 60 s lock, held by an
		// earlier spawned run, can leave the nudge doing nothing. The screen then polls to Done.
		await expect( async () => {
			const ran = phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { as_unschedule_all_actions( Performant\\OrderExport\\ExportJob::HOOK, array( $id ), Performant\\OrderExport\\ExportJob::GROUP ); Performant\\OrderExport\\ExportJob::run_batch( $id ); echo "ran"; }' );
			expect( ran ).toBe( 'ran' );
		} ).toPass( { timeout: 15000 } );
		await expect( download ).toBeVisible( { timeout: 30000 } );

		const response = await page.request.get( ( await download.getAttribute( 'href' ) ) ?? '' );
		expect( response.status() ).toBe( 200 );
		const [ header, ...rows ] = parseCsv( await response.text() );
		expect( header[ 0 ] ).toBe( 'Product ID' );
		// Product-name order: Alpha mug before Zeta mug.
		expect( rows.map( ( row ) => row.slice( 0, 5 ) ) ).toEqual( [ expected[ 0 ], expected[ 1 ] ] );
	} );
} );

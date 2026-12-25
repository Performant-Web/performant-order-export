import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
// A currency no other spec uses, so the filters match only this spec's orders.
const CURRENCY = 'DKK';
const CODE = 'FILTERSPRING';

type Order = { id: number; number: string };

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

/** Four orders: code+flat rate, code only, flat rate only, neither. Returns them in creation order. */
function createOrders(): Order[] {
	const php = [
		'$out = array();',
		'foreach ( array( array( 1, 1 ), array( 1, 0 ), array( 0, 1 ), array( 0, 0 ) ) as $uses ) {',
		`$o = wc_create_order(); $o->set_currency( '${ CURRENCY }' ); $o->set_total( "10.00" );`,
		`if ( $uses[0] ) { $c = new WC_Order_Item_Coupon(); $c->set_code( '${ CODE.toLowerCase() }' ); $o->add_item( $c ); }`,
		'if ( $uses[1] ) { $s = new WC_Order_Item_Shipping(); $s->set_method_id( "flat_rate" ); $s->set_method_title( "Flat rate" ); $o->add_item( $s ); }',
		'$o->set_date_paid( time() ); $o->set_status( "completed" ); $o->save();',
		'$out[] = array( "id" => $o->get_id(), "number" => $o->get_order_number() );',
		'}',
		'echo wp_json_encode( $out );',
	].join( ' ' );
	return JSON.parse( phpEval( php ) );
}

// SPEC §9 v0.2: the coupon and shipping-method filters are this screen's main flow (F9).
test.describe( 'Export filters: coupon codes and shipping methods', () => {
	let orders: Order[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { Performant\\OrderExport\\ExportJob::cancel( $id ); }' );
		orders = createOrders();
	} );

	test.afterAll( () => {
		phpEval( `foreach ( array( ${ orders.map( ( o ) => o.id ).join( ', ' ) } ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }` );
		testsCli( 'wp user delete filters-sub --yes || true' );
		testsCli( 'rm -rf wp-content/uploads/performant-order-export' );
	} );

	test( 'a code and a method narrow the preview and the file; an unused code matches nothing', async ( { page } ) => {
		const today = phpEval( 'echo wp_date( "Y-m-d" );' );
		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByLabel( 'From', { exact: true } ).fill( today );
		await page.getByLabel( 'To', { exact: true } ).fill( today );
		await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );
		await page.getByLabel( 'Coupon codes' ).fill( CODE.toLowerCase() );
		await page.getByRole( 'checkbox', { name: 'Flat rate' } ).check();

		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( page.locator( '#perfexport-result table tbody tr' ) ).toHaveCount( 1 );

		await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
		const download = page.locator( '#perfexport-download' );
		await expect( async () => {
			if ( ! ( await download.isVisible() ) ) {
				await page.request.get( '/wp-cron.php?doing_wp_cron' );
			}
			await expect( download ).toBeVisible( { timeout: 3000 } );
		} ).toPass( { timeout: 60000 } );
		const response = await page.request.get( ( await download.getAttribute( 'href' ) ) ?? '' );
		const lines = ( await response.text() ).replace( /^﻿/, '' ).split( /\r?\n/ ).filter( ( l ) => l.trim() );
		const header = lines[ 0 ].split( ',' ).map( ( c ) => c.replace( /^"|"$/g, '' ) );
		const number = header.indexOf( 'Order number' );
		const numbers = lines.slice( 1 ).map( ( l ) => l.split( ',' )[ number ].replace( /^"|"$/g, '' ) );
		expect( numbers ).toEqual( [ orders[ 0 ].number ] );

		await page.getByLabel( 'Coupon codes' ).fill( 'nobody-used-this' );
		await expect( page.getByRole( 'button', { name: 'Export', exact: true } ) ).toBeEnabled();
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( page.locator( '#perfexport-message' ) ).toContainText( 'No orders match these filters.' );
		await expect( page.getByRole( 'button', { name: 'Export', exact: true } ) ).toBeDisabled();
		await page.getByLabel( 'Coupon codes' ).fill( CODE );
		await expect( page.getByRole( 'button', { name: 'Export', exact: true } ) ).toBeEnabled();
	} );

	test( 'a user without the capability cannot open the screen', async ( { browser, baseURL } ) => {
		testsCli( 'wp user create filters-sub filters-sub@example.com --role=subscriber --user_pass=Sub-pass-123' );
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, 'filters-sub', 'Sub-pass-123' );
		const response = await page.goto( '/wp-admin/admin.php?page=perfexport' );
		expect( response?.status() ).toBe( 403 );
		await expect( page.getByLabel( 'Coupon codes' ) ).toHaveCount( 0 );
		await context.close();
	} );
} );

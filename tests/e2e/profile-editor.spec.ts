import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
// A currency no other spec uses, so the preview shows only this spec's order.
const CURRENCY = 'NOK';
const EMAIL = 'profile-editor@example.com';
// A fixed name: afterAll deletes the profiles option, so runs never collide.
const NAME = 'Editor flow';

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

// SPEC §9: add personal columns → they appear and are marked (F2, F4, Must never 2).
test.describe( 'Profile editor', () => {
	let orderId = 0;
	// The order's own date, so a run that crosses midnight still finds it.
	let orderDate = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const [ id, date ] = phpEval(
			`$o = wc_create_order(); $o->set_currency( "${ CURRENCY }" ); $o->set_billing_email( "${ EMAIL }" ); $o->set_total( "12.50" ); $o->set_status( "completed" ); $o->save(); echo $o->get_id() . " " . $o->get_date_created()->date( "Y-m-d" );`
		).split( ' ' );
		orderId = Number( id );
		orderDate = date;
	} );

	test.afterAll( () => {
		phpEval( `$o = wc_get_order( ${ orderId } ); if ( $o ) { $o->delete( true ); } delete_option( "perfexport_profiles" );` );
	} );

	test( 'a new profile with a personal column, renamed and reordered, previews in that order', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByRole( 'link', { name: 'New profile' } ).click();
		await expect( page.getByRole( 'heading', { name: 'New profile' } ) ).toBeVisible();

		const email = page.locator( '#perfexport-picker label', { hasText: 'Billing email' } );
		await expect( email ).toContainText( 'Personal data' );
		await expect( page.locator( '#perfexport-picker label', { hasText: /^\s*Total\s*$/ } ) ).not.toContainText( 'Personal data' );

		await page.getByLabel( 'Name', { exact: true } ).fill( NAME );
		await page.getByRole( 'checkbox', { name: 'Order number', exact: true } ).check();
		await page.getByRole( 'checkbox', { name: 'Total', exact: true } ).check();
		await email.getByRole( 'checkbox' ).check();

		const rows = page.locator( '#perfexport-chosen .perfexport-chosen-row' );
		await expect( rows ).toHaveCount( 3 );
		await rows.nth( 1 ).locator( '.perfexport-label' ).fill( 'Amount' );
		await rows.nth( 1 ).getByRole( 'button', { name: 'Move up' } ).click();
		await expect( rows.nth( 0 ).locator( '.perfexport-label' ) ).toHaveValue( 'Amount' );

		await page.getByRole( 'button', { name: 'Save profile' } ).click();
		await expect( page.getByText( 'Profile saved.' ) ).toBeVisible();
		await expect( page.locator( '#profile option:checked' ) ).toHaveText( NAME );

		await page.getByLabel( 'From', { exact: true } ).fill( orderDate );
		await page.getByLabel( 'To', { exact: true } ).fill( orderDate );
		await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );
		await page.getByRole( 'button', { name: 'Preview' } ).click();

		const table = page.locator( '#perfexport-result table' );
		await expect( table.locator( 'thead th' ) ).toHaveText( [ 'Amount', 'Order number', 'Billing email' ] );
		await expect( table.locator( 'tbody tr' ) ).toHaveCount( 1 );
		await expect( table.locator( 'tbody td' ).nth( 2 ) ).toHaveText( EMAIL );
	} );
} );

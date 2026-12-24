import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
// A currency no other spec uses, so the preview shows only this spec's order.
const CURRENCY = 'SEK';

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

// Issue #78: at 390 px the page must not scroll sideways; wide tables scroll inside it.
test.describe( 'Narrow screen', () => {
	test.use( { viewport: { width: 390, height: 800 } } );

	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		orderId = Number(
			phpEval( `$o = wc_create_order(); $o->set_currency( "${ CURRENCY }" ); $o->set_total( "9.99" ); $o->set_date_paid( time() ); $o->set_status( "completed" ); $o->save(); echo $o->get_id();` )
		);
	} );

	test.afterAll( () => {
		phpEval( `$o = wc_get_order( ${ orderId } ); if ( $o ) { $o->delete( true ); }` );
	} );

	async function expectNoSidewaysScroll( page: import( '@playwright/test' ).Page ) {
		const widths = await page.evaluate( () => ( {
			scroll: document.documentElement.scrollWidth,
			inner: window.innerWidth,
		} ) );
		expect( widths.scroll ).toBeLessThanOrEqual( widths.inner );
	}

	test( 'export screen with a preview does not scroll sideways', async ( { page } ) => {
		const today = phpEval( 'echo wp_date( "Y-m-d" );' );
		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		await page.getByLabel( 'From', { exact: true } ).fill( today );
		await page.getByLabel( 'To', { exact: true } ).fill( today );
		await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( page.locator( '#perfexport-result table tbody tr' ) ).toHaveCount( 1 );
		await expectNoSidewaysScroll( page );
	} );

	test( 'profile editor does not scroll sideways', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=perfexport&view=profile' );
		await expect( page.getByRole( 'heading', { name: 'New profile' } ) ).toBeVisible();
		await expectNoSidewaysScroll( page );
	} );
} );

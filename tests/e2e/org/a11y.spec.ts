import path from 'node:path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';

const PLUGIN = 'performant-order-export-for-woocommerce/performant-order-export-for-woocommerce';

// Org pain suite, accessibility (QUALITY §3, STANDARDS §5): axe-core on each of our admin screens
// (SPEC §8) fails on any serious or critical WCAG 2.2 AA violation. Only our markup is checked, the
// element each screen is scoped to, so WordPress's or WooCommerce's own violations do not count.
// axe-core comes from node_modules (a dependency of @wordpress/scripts), so no new package is needed.
const AXE_PATH = require.resolve( path.join( 'axe-core', 'axe.min.js' ) );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAILING_IMPACTS = [ 'serious', 'critical' ];

const SCREENS = [
	{ name: 'export screen', url: '/wp-admin/admin.php?page=perfexport', scope: '#perfexport-screen' },
	{ name: 'profile editor', url: '/wp-admin/admin.php?page=perfexport&view=profile', scope: '#perfexport-profile-editor' },
	{ name: 'support view', url: '/wp-admin/admin.php?page=perfexport&view=support', scope: '#perfexport-support' },
	// WooCommerce → Orders. wc-orders redirects to the posts list when HPOS is off, so one URL serves both.
	{ name: 'Orders with our bulk action', url: '/wp-admin/admin.php?page=wc-orders', scope: '#bulk-action-selector-top' },
];

test.describe( 'Accessibility of our admin screens', () => {
	// WooCommerce draws the bulk-action selector only when the Orders list has an order, so make one.
	let orderId = 0;
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		orderId = Number(
			testsCli( 'wp eval \'$o = wc_create_order(); $o->set_status( "completed" ); $o->save(); echo $o->get_id();\'' ).trim()
		);
	} );

	test.afterAll( () => {
		testsCli( `wp eval '$o = wc_get_order( ${ orderId } ); if ( $o ) { $o->delete( true ); }'` );
	} );

	for ( const { name, url, scope } of SCREENS ) {
		test( `${ name } has no serious or critical axe violations`, async ( { page } ) => {
			const response = await page.goto( url );
			expect( response?.status(), `${ name } loads` ).toBeLessThan( 400 );
			await expect( page.locator( scope ), `${ name } shows its ${ scope } markup` ).toBeVisible();
			if ( scope === '#bulk-action-selector-top' ) {
				await expect( page.locator( `${ scope } option[value="perfexport_export"]` ), 'our bulk action is offered' ).toHaveCount( 1 );
			}

			await page.addScriptTag( { path: AXE_PATH } );
			const violations = await page.evaluate(
				async ( { context, tags } ) => {
					const axe = ( window as unknown as { axe: { run: Function } } ).axe;
					const result = await axe.run( context, { runOnly: { type: 'tag', values: tags } } );
					return result.violations.map( ( v: { id: string; impact: string; help: string; nodes: { target: string[] }[] } ) => ( {
						id: v.id,
						impact: v.impact,
						help: v.help,
						targets: v.nodes.map( ( n ) => n.target.join( ' ' ) ),
					} ) );
				},
				{ context: scope, tags: TAGS }
			);

			const failing = violations.filter( ( v: { impact: string } ) => FAILING_IMPACTS.includes( v.impact ) );
			expect( JSON.stringify( failing, null, 2 ), `${ name }: serious or critical axe violations` ).toBe( '[]' );
		} );
	}
} );

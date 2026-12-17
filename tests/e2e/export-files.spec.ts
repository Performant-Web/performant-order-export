import { request as playwright } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SLUG = 'performant-order-export-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
const SECRET = 'jane@example.com,555-0100';

// SPEC Must never 4: an export file must never be served to someone who requests its URL directly.
// The file is written by Files itself, as an export would write it, holding a line of customer data.
test.describe( 'Export files', () => {
	let id = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const php = [
			'$id = Performant\\OrderExport\\Files::new_id();',
			'$h = Performant\\OrderExport\\Files::open( $id );',
			'if ( is_wp_error( $h ) ) { WP_CLI::error( $h->get_error_message() ); }',
			`fwrite( $h, '${ SECRET }' . "\\n" );`,
			'fclose( $h );',
			'echo $id;',
		].join( ' ' );
		id = testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
	} );

	// Remove the folder: this spec may write it as another user than the web server's.
	test.afterAll( () => {
		testsCli( 'rm -rf wp-content/uploads/performant-order-export' );
	} );

	test( 'a file is refused when its URL is requested directly', async ( { baseURL } ) => {
		expect( id ).toMatch( /^export-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}\.csv\.php$/ );

		// A visitor: no saved login.
		const request = await playwright.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await request.get( `/wp-content/uploads/performant-order-export/${ id }` );
		const body = await response.text();
		expect( body ).not.toContain( SECRET );
		if ( 200 === response.status() ) {
			expect( body.trim() ).toBe( '' );
		} else {
			expect( response.status() ).toBe( 403 );
		}

		// The folder doesn't list its files either.
		const listing = await request.get( '/wp-content/uploads/performant-order-export/' );
		expect( await listing.text() ).not.toContain( id );
		await request.dispose();
	} );
} );

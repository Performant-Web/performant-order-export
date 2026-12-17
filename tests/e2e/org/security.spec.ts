import { request as playwrightRequest, type APIRequestContext } from '@playwright/test';
import { test, expect, RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §10): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [
	'/perfexport/v1',
	'/perfexport/v1/exports',
	'/perfexport/v1/exports/current',
	'/perfexport/v1/exports/(?P<id>[0-9a-f]{32})',
	'/perfexport/v1/preview',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfexport_download' ];

// Each export route with a request that would act if it were let through ('/perfexport/v1' only lists
// the routes, as every REST namespace does). The id is well formed but unknown.
const JOB = '0123456789abcdef0123456789abcdef';
const CALLS: { method: 'GET' | 'POST' | 'DELETE'; route: string }[] = [
	{ method: 'POST', route: '/perfexport/v1/exports' },
	{ method: 'GET', route: '/perfexport/v1/exports/current' },
	{ method: 'GET', route: `/perfexport/v1/exports/${ JOB }` },
	{ method: 'DELETE', route: `/perfexport/v1/exports/${ JOB }` },
	{ method: 'POST', route: '/perfexport/v1/preview' },
];

/** Send each call, with the nonce when given, and return `METHOD route: status` lines. */
async function statuses( request: APIRequestContext, nonce?: string ): Promise< string[] > {
	const lines: string[] = [];
	for ( const { method, route } of CALLS ) {
		const response = await request.fetch( `/index.php?rest_route=${ encodeURIComponent( route ) }`, {
			method,
			headers: nonce === undefined ? {} : { 'X-WP-Nonce': nonce },
			data: { profile: 'bookkeeping' },
		} );
		lines.push( `${ method } ${ route }: ${ response.status() }` );
	}
	return lines;
}

/** The same lines, each with the expected status. */
function expected( status: number ): string[] {
	return CALLS.map( ( { method, route } ) => `${ method } ${ route }: ${ status }` );
}

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'REST routes refuse anonymous users, subscribers and a missing or wrong nonce, and start nothing', async ( {
		page,
		requestUtils,
		baseURL,
	} ) => {
		const anonymous = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		expect( await statuses( anonymous ), 'anonymous' ).toEqual( expected( 401 ) );
		await anonymous.dispose();

		const username = `perfexport-subscriber-${ Date.now() }`;
		const password = 'subscriber-password';
		const user = await requestUtils.createUser( { username, email: `${ username }@example.com`, password, roles: [ 'subscriber' ] } );
		const subscriberContext = await playwrightRequest.newContext( { baseURL } );
		const subscriber = new RequestUtils( subscriberContext, { user: { username, password } } );
		const { nonce: subscriberNonce } = await subscriber.setupRest();
		expect( await statuses( subscriberContext, subscriberNonce ), 'a subscriber with their own nonce' ).toEqual( expected( 403 ) );
		await subscriberContext.dispose();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );

		// Cookie auth without a nonce makes the request anonymous; a wrong nonce is refused outright.
		expect( await statuses( page.request ), 'the administrator without a nonce' ).toEqual( expected( 401 ) );
		expect( await statuses( page.request, 'wrong-nonce' ), 'the administrator with a wrong nonce' ).toEqual( expected( 403 ) );

		const probe = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
		const { nonce } = ( await probe.json() ) as Probe;
		const current = await page.request.get( '/index.php?rest_route=/perfexport/v1/exports/current', { headers: { 'X-WP-Nonce': nonce } } );
		expect( current.status(), 'no export was started' ).toBe( 204 );
	} );
} );

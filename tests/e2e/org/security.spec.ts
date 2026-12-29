import { request as playwrightRequest, type APIRequestContext, type APIResponse } from '@playwright/test';
import { test, expect, RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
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
const ADMIN_POST: string[] = [
	'admin_post_perfexport_delete_export',
	'admin_post_perfexport_delete_profile',
	'admin_post_perfexport_download',
	'admin_post_perfexport_keep_data',
	'admin_post_perfexport_save_profile',
];
// The Orders list's bulk action, on both order stores (src/Admin/BulkExport.php).
const BULK: string[] = [
	'bulk_actions-edit-shop_order',
	'bulk_actions-woocommerce_page_wc-orders',
	'handle_bulk_actions-edit-shop_order',
	'handle_bulk_actions-woocommerce_page_wc-orders',
];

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

/**
 * The profile editor's save and delete (#26), each as it would act if let through: save a new profile,
 * delete Bookkeeping. Returns `action: status` lines; redirects are not followed.
 */
async function profileActions( request: APIRequestContext, nonce?: string ): Promise< string[] > {
	const withNonce = nonce === undefined ? {} : { _wpnonce: nonce };
	const save = await request.post( '/wp-admin/admin-post.php', {
		form: { action: 'perfexport_save_profile', name: 'Security probe', 'pick[]': 'total', ...withNonce },
		maxRedirects: 0,
	} );
	const del = await request.get( '/wp-admin/admin-post.php', {
		params: { action: 'perfexport_delete_profile', profile: 'bookkeeping', ...withNonce },
		maxRedirects: 0,
	} );
	return [ `save: ${ refused( save.status() ) }`, `delete: ${ refused( del.status() ) }` ];
}

/** "refused" for a 4xx (admin-post.php answers 400 to anonymous users, our guard 403), else the status. */
function refused( status: number ): string {
	return status >= 400 && status < 500 ? 'refused' : String( status );
}

/**
 * "refused" for a 4xx, a redirect to the login screen (what an admin screen gives anonymous users), or a
 * WordPress error page (wp_die: WooCommerce's Orders screen answers 500 with one to a subscriber, before
 * any of our code runs). Anything else gives the status. The callers also check that nothing changed.
 */
async function refusedOrLogin( response: APIResponse ): Promise< string > {
	const location = response.headers()[ 'location' ] ?? '';
	const toLogin = response.status() >= 300 && response.status() < 400 && location.includes( 'wp-login.php' );
	if ( toLogin || ( response.status() >= 400 && response.status() < 500 ) ) {
		return 'refused';
	}
	const wpDie = response.status() >= 500 && ( await response.text() ).includes( 'id="error-page"' );
	return wpDie ? 'refused' : String( response.status() );
}

/** Whether WooCommerce stores orders in its own tables (HPOS), which decides the Orders list's URL and nonce. */
function hposOn(): boolean {
	return wpCli( 'option get woocommerce_custom_orders_table_enabled' ).trim() === 'yes';
}

/** The ticked ids the admin's selection holds, as JSON, read through our own API. */
function selectionOf( adminId: string ): string {
	return wpCli( `eval 'echo wp_json_encode( Performant\\OrderExport\\Admin\\BulkExport::selection( ${ adminId } ) );'` );
}

/**
 * What a refused bulk request could change besides the selection: the history Past exports reads, the
 * running-job flag, and every file in the exports folder (recursively, sorted). Read through our own code.
 */
function exportState(): string {
	return wpCli(
		"eval '$d = Performant\\OrderExport\\Files::dir(); $files = array(); if ( is_dir( $d ) ) { foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $d, FilesystemIterator::SKIP_DOTS ) ) as $f ) { $files[] = substr( $f->getPathname(), strlen( $d ) ); } } sort( $files ); echo wp_json_encode( array( get_option( \"perfexport_history\", null ), get_option( \"perfexport_job_running\", null ), $files ) );'"
	).trim();
}

const REFUSED = [ 'save: refused', 'delete: refused' ];

/**
 * The "Keep data" save (#49), as it would act if let through: tick the box. Returns "refused" for a 4xx,
 * else the status; redirects are not followed.
 */
async function keepDataAction( request: APIRequestContext, nonce?: string ): Promise< string > {
	const withNonce = nonce === undefined ? {} : { _wpnonce: nonce };
	const response = await request.post( '/wp-admin/admin-post.php', {
		form: { action: 'perfexport_keep_data', keep_data: '1', ...withNonce },
		maxRedirects: 0,
	} );
	return refused( response.status() );
}

/**
 * The Orders list's bulk action on each order store. The list URL, the id field and the nonce action
 * are what WooCommerce's bulk form uses on that store (src/Admin/BulkExport.php hooks both).
 */
const STORES = [
	{ name: 'HPOS', hpos: 'yes', list: '/wp-admin/admin.php?page=wc-orders', idField: 'id[]', bulkNonce: 'bulk-orders' },
	{ name: 'posts', hpos: 'no', list: '/wp-admin/edit.php?post_type=shop_order', idField: 'post[]', bulkNonce: 'bulk-posts' },
] as const;

type Probe = { ajax: string[]; admin_post: string[]; bulk: string[]; rest: string[]; nonce: string };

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
		expect( found.bulk, 'Orders bulk-action hooks of ours (add them to this spec)' ).toEqual( BULK );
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

	test( 'profile save and delete refuse anonymous users, subscribers and a missing or wrong nonce, and change nothing', async ( {
		page,
		requestUtils,
		baseURL,
	} ) => {
		const before = wpCli( 'option get perfexport_profiles --format=json' );

		const anonymous = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		expect( await profileActions( anonymous ), 'anonymous' ).toEqual( REFUSED );
		await anonymous.dispose();

		const username = `perfexport-subscriber-${ Date.now() }`;
		const password = 'subscriber-password';
		const user = await requestUtils.createUser( { username, email: `${ username }@example.com`, password, roles: [ 'subscriber' ] } );
		const subscriberContext = await playwrightRequest.newContext( { baseURL } );
		const subscriber = new RequestUtils( subscriberContext, { user: { username, password } } );
		await subscriber.setupRest();
		const own = await subscriberContext.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfexport_save_profile' );
		const { nonce: subscriberNonce } = ( await own.json() ) as Probe;
		expect( await profileActions( subscriberContext, subscriberNonce ), 'a subscriber with their own nonce' ).toEqual( REFUSED );
		await subscriberContext.dispose();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );

		expect( await profileActions( page.request ), 'the administrator without a nonce' ).toEqual( REFUSED );
		expect( await profileActions( page.request, 'wrong-nonce' ), 'the administrator with a wrong nonce' ).toEqual( REFUSED );

		expect( wpCli( 'option get perfexport_profiles --format=json' ), 'no profile was saved or deleted' ).toBe( before );
	} );

	test( 'Keep data refuses anonymous users, subscribers and a missing or wrong nonce, and changes nothing', async ( {
		page,
		requestUtils,
		baseURL,
	} ) => {
		// Unticked, the default, so a request let through would tick it.
		wpCli( 'option delete perfexport_keep_data' );

		const anonymous = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		expect( await keepDataAction( anonymous ), 'anonymous' ).toBe( 'refused' );
		await anonymous.dispose();

		const username = `perfexport-subscriber-${ Date.now() }`;
		const password = 'subscriber-password';
		const user = await requestUtils.createUser( { username, email: `${ username }@example.com`, password, roles: [ 'subscriber' ] } );
		const subscriberContext = await playwrightRequest.newContext( { baseURL } );
		const subscriber = new RequestUtils( subscriberContext, { user: { username, password } } );
		await subscriber.setupRest();
		const own = await subscriberContext.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfexport_keep_data' );
		const { nonce: subscriberNonce } = ( await own.json() ) as Probe;
		expect( await keepDataAction( subscriberContext, subscriberNonce ), 'a subscriber with their own nonce' ).toBe( 'refused' );
		await subscriberContext.dispose();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );

		expect( await keepDataAction( page.request ), 'the administrator without a nonce' ).toBe( 'refused' );
		expect( await keepDataAction( page.request, 'wrong-nonce' ), 'the administrator with a wrong nonce' ).toBe( 'refused' );

		expect( wpCli( 'option get perfexport_keep_data' ).trim(), 'Keep data is still unticked' ).toBe( '' );
	} );

	test( '"Choose orders by filter instead" refuses anonymous users and subscribers, forgets nothing without a valid nonce', async ( {
		page,
		requestUtils,
		baseURL,
	} ) => {
		const adminId = tickTwoOrders();
		const before = selectionOf( adminId );
		expect( before, 'the administrator has ticked orders to protect' ).toBe( '[101,102]' );

		const forget = ( request: APIRequestContext, nonce?: string ): Promise< APIResponse > =>
			request.get( '/wp-admin/admin.php', {
				params: { page: 'perfexport', selection: '0', ...( nonce === undefined ? {} : { _wpnonce: nonce } ) },
				maxRedirects: 0,
			} );

		const anonymous = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		expect( await refusedOrLogin( await forget( anonymous ) ), 'anonymous' ).toBe( 'refused' );
		await anonymous.dispose();

		const username = `perfexport-subscriber-${ Date.now() }`;
		const password = 'subscriber-password';
		const user = await requestUtils.createUser( { username, email: `${ username }@example.com`, password, roles: [ 'subscriber' ] } );
		const subscriberContext = await playwrightRequest.newContext( { baseURL } );
		const subscriber = new RequestUtils( subscriberContext, { user: { username, password } } );
		await subscriber.setupRest();
		const own = await subscriberContext.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfexport_forget_selection' );
		const { nonce: subscriberNonce } = ( await own.json() ) as Probe;
		expect( await refusedOrLogin( await forget( subscriberContext, subscriberNonce ) ), 'a subscriber with their own nonce' ).toBe( 'refused' );
		await subscriberContext.dispose();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );

		// The screen still renders for the administrator (200); only the forgetting is refused.
		expect( ( await forget( page.request ) ).status(), 'the administrator without a nonce' ).toBe( 200 );
		expect( ( await forget( page.request, 'wrong-nonce' ) ).status(), 'the administrator with a wrong nonce' ).toBe( 200 );
		expect( selectionOf( adminId ), 'the ticked orders are still remembered' ).toBe( before );

		// The control: with the administrator's own nonce the same request does forget them.
		const probe = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfexport_forget_selection' );
		const { nonce } = ( await probe.json() ) as Probe;
		expect( ( await forget( page.request, nonce ) ).status(), 'with a valid nonce' ).toBe( 200 );
		expect( selectionOf( adminId ), 'with a valid nonce the selection is forgotten' ).toBe( '[]' );
	} );

	for ( const store of STORES ) {
		test( `the Orders bulk action on ${ store.name } refuses anonymous users, subscribers and a missing or wrong nonce, and changes no selection, history or exports folder`, async ( {
			page,
			requestUtils,
			baseURL,
		} ) => {
			const original = wpCli( 'option get woocommerce_custom_orders_table_enabled' ).trim();
			wpCli( `option update woocommerce_custom_orders_table_enabled ${ store.hpos }` );
			let adminId = '';
			let subscriberId: number | undefined;
			try {
				expect( hposOn(), `WooCommerce keeps orders on the ${ store.name } store` ).toBe( store.hpos === 'yes' );

				adminId = tickTwoOrders();
				const selectionBefore = selectionOf( adminId );
				expect( selectionBefore, 'the administrator has ticked orders to protect' ).toBe( '[101,102]' );
				const stateBefore = exportState();

				const bulk = ( request: APIRequestContext, nonce?: string ): Promise< APIResponse > =>
					request.post( store.list, {
						form: { action: 'perfexport_export', [ store.idField ]: '101', ...( nonce === undefined ? {} : { _wpnonce: nonce } ) },
						maxRedirects: 0,
					} );

				const anonymous = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
				expect( await refusedOrLogin( await bulk( anonymous ) ), 'anonymous' ).toBe( 'refused' );
				await anonymous.dispose();

				const username = `perfexport-subscriber-${ Date.now() }`;
				const password = 'subscriber-password';
				const user = await requestUtils.createUser( { username, email: `${ username }@example.com`, password, roles: [ 'subscriber' ] } );
				subscriberId = user.id;
				const subscriberContext = await playwrightRequest.newContext( { baseURL } );
				const subscriber = new RequestUtils( subscriberContext, { user: { username, password } } );
				await subscriber.setupRest();
				const own = await subscriberContext.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ store.bulkNonce }` );
				const { nonce: subscriberNonce } = ( await own.json() ) as Probe;
				expect( await refusedOrLogin( await bulk( subscriberContext, subscriberNonce ) ), 'a subscriber with their own nonce' ).toBe( 'refused' );
				await subscriberContext.dispose();

				expect( await refusedOrLogin( await bulk( page.request ) ), 'the administrator without a nonce' ).toBe( 'refused' );
				expect( await refusedOrLogin( await bulk( page.request, 'wrong-nonce' ) ), 'the administrator with a wrong nonce' ).toBe( 'refused' );

				expect( selectionOf( String( subscriberId ) ), "the subscriber's selection is empty" ).toBe( '[]' );
				expect( selectionOf( adminId ), 'the ticked orders are unchanged' ).toBe( selectionBefore );
				expect( exportState(), 'no history entry, no running job and no new file in the exports folder' ).toBe( stateBefore );

				// The control: with the administrator's own nonce the same request does remember the order it names.
				const probe = await page.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ store.bulkNonce }` );
				const { nonce } = ( await probe.json() ) as Probe;
				const control = await bulk( page.request, nonce );
				expect( control.headers()[ 'location' ] ?? '', 'with a valid nonce the list redirects to the export screen' ).toContain( 'selection=1' );
				expect( selectionOf( adminId ), 'with a valid nonce the selection is changed' ).toBe( '[101]' );
			} finally {
				if ( adminId !== '' ) {
					forgetSelection( adminId );
				}
				if ( subscriberId !== undefined ) {
					await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ subscriberId }`, params: { force: true, reassign: 1 } } );
				}
				wpCli(
					original === ''
						? 'option delete woocommerce_custom_orders_table_enabled'
						: `option update woocommerce_custom_orders_table_enabled ${ original }`
				);
			}
		} );
	}

} );

/** Ticks two orders for the administrator, as the Orders list's bulk action does, and returns the admin's id. */
function tickTwoOrders(): string {
	const adminId = wpCli( `user get ${ process.env.WP_USERNAME ?? 'admin' } --field=ID` ).trim();
	wpCli( `eval 'Performant\\OrderExport\\Admin\\BulkExport::remember( ${ adminId }, array( 101, 102 ) );'` );
	return adminId;
}

/** Forgets the administrator's ticked orders, so the next test starts with none. */
function forgetSelection( adminId: string ): void {
	wpCli( `eval 'Performant\\OrderExport\\Admin\\BulkExport::forget( ${ adminId } );'` );
}

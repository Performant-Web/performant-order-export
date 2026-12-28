import { test, expect, type Page } from '@playwright/test';
import { testsCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

/*
 * QUALITY §9.2 accuracy (#121): every figure our screens show about the site, compared with its source.
 *
 * Known state: export A (1 order) run through the screen by the tests' administrator, export B (3 orders)
 * by a second administrator with a known display name; then A's file is aged past its 24 hours and the
 * plugin's clean-up (Files::prune(), what the daily perfexport_prune_files event runs) deletes it.
 *
 * Claims covered, each against its source:
 * - Past exports, every row: When (History's `finished`, as wp_date() with the site's formats), Orders and
 *   Rows (History), Size (filesize() of the stored file, less the PHP stub, as size_format()), Who (the
 *   user record's display_name), Expires ("Expires in" the file's mtime + 24 h, as human_time_diff(), or
 *   "Expired" once the file is gone, with no Download link).
 * - Copy diagnostics and Site Health → Info, the same facts: plugin and WooCommerce versions (`wp plugin
 *   get`), HPOS (`wp option get woocommerce_custom_orders_table_enabled`), last export status, orders,
 *   rows, started and finished (the job's option), exports folder writable, protected and file count (the
 *   folder on disk), batch queue pending, failed and oldest due (Action Scheduler), next file clean-up
 *   (WP-Cron's schedule).
 */

const SLUG = 'performant-order-export-for-woocommerce';
// A currency no other spec uses, so the filters match only this spec's orders.
const CURRENCY = 'CHF';
const SECOND = { login: 'perfexport_accuracy', name: 'Accuracy Second Admin', password: `pw-${ Date.now() }-accuracy` };

type Entry = { file_id: string; finished: number; orders: number; rows: number; bytes: number; user_id: number };

function phpEval( php: string ): string {
	return testsCli( `wp eval '${ php.replace( /'/g, `'"'"'` ) }'` ).trim();
}

function wp( args: string ): string {
	return testsCli( `wp ${ args }` ).trim();
}

function createOrders( count: number ): number[] {
	return JSON.parse(
		phpEval(
			`$ids = array(); for ( $i = 0; $i < ${ count }; $i++ ) { $o = wc_create_order(); $o->set_currency( "${ CURRENCY }" ); $o->set_total( "20.00" ); $o->set_date_paid( time() ); $o->set_status( "completed" ); $o->save(); $ids[] = $o->get_id(); } echo wp_json_encode( $ids );`
		)
	);
}

function history(): Entry[] {
	return JSON.parse( phpEval( 'echo wp_json_encode( Performant\\OrderExport\\History::all() );' ) );
}

/** Run Export on the screen with today's orders in CURRENCY and wait for Done. */
async function exportOnScreen( page: Page, orders: number ): Promise< void > {
	// The last export's WP-Cron run leaves core's doing_cron lock for up to 60 s; the next nudge would wait it out.
	testsCli( 'wp transient delete doing_cron >/dev/null 2>&1 || true' );
	const today = phpEval( 'echo wp_date( "Y-m-d" );' );
	await page.goto( '/wp-admin/admin.php?page=perfexport' );
	await page.getByLabel( 'From', { exact: true } ).fill( today );
	await page.getByLabel( 'To', { exact: true } ).fill( today );
	await page.getByLabel( 'Currency', { exact: true } ).selectOption( CURRENCY );
	await page.getByRole( 'button', { name: 'Export', exact: true } ).click();
	const download = page.locator( '#perfexport-download' );
	await expect( async () => {
		if ( ! ( await download.isVisible() ) ) {
			// Action Scheduler through WP-Cron in a web request, as export-now.spec.ts does.
			await page.request.get( '/wp-cron.php?doing_wp_cron' );
		}
		await expect( download ).toBeVisible( { timeout: 3000 } );
	} ).toPass( { timeout: 120000 } );
	await expect( page.locator( '#perfexport-message' ) ).toContainText( `Done: ${ orders } order` );
}

/** "Label: value" lines of the Copy diagnostics block, or Site Health's label and value cells, as a map. */
function factsFromText( text: string ): Map< string, string > {
	const facts = new Map< string, string >();
	for ( const line of text.split( '\n' ) ) {
		const at = line.indexOf( ': ' );
		if ( at > 0 && ! facts.has( line.slice( 0, at ) ) ) {
			facts.set( line.slice( 0, at ), line.slice( at + 2 ) );
		}
	}
	return facts;
}

/** Each fact's value from its source, by the label the screens use. */
function expectedFacts(): Record< string, string > {
	const id = wp( 'option get perfexport_job_running' );
	const job = JSON.parse( wp( `option get perfexport_job_${ id } --format=json` ) );
	const utc = ( time: number ): string => ( time > 0 ? `${ new Date( time * 1000 ).toISOString().slice( 0, 19 ).replace( 'T', ' ' ) } UTC` : 'never' );
	const dir = 'wp-content/uploads/performant-order-export';
	const files = testsCli( `ls -1 ${ dir } 2>/dev/null || true` ).split( '\n' )
		.filter( ( name ) => /^export-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}(?:\.csv|\.totals)\.php$/.test( name ) );
	const queue = JSON.parse(
		phpEval(
			'$q = array( "hook" => Performant\\OrderExport\\ExportJob::HOOK, "per_page" => -1, "orderby" => "date", "order" => "ASC" ); $p = as_get_scheduled_actions( $q + array( "status" => "pending" ) ); $first = reset( $p ); echo wp_json_encode( array( "pending" => count( $p ), "failed" => count( as_get_scheduled_actions( $q + array( "status" => "failed" ), "ids" ) ), "oldest" => $first ? $first->get_schedule()->get_date()->getTimestamp() : 0 ) );'
		)
	);
	const cron = JSON.parse( wp( 'cron event list --format=json --fields=hook,time' ) ) as { hook: string; time: number }[];
	const prune = cron.find( ( event ) => 'perfexport_prune_files' === event.hook );
	return {
		Version: wp( `plugin get ${ SLUG } --field=version` ),
		WooCommerce: wp( 'plugin get woocommerce --field=version' ),
		HPOS: 'yes' === wp( 'option get woocommerce_custom_orders_table_enabled' ) ? 'on' : 'off',
		'Last export status': String( job.status ),
		'Last export orders': `${ job.written } written of ${ job.total }`,
		'Last export rows': String( job.rows ),
		'Last export started': utc( Number( job.started ) ),
		'Last export finished': utc( Number( job.finished ) ),
		// A folder not created yet counts as writable when its parent is (it is made at the first export).
		'Exports folder writable': testsCli( `{ test -d ${ dir } && test -w ${ dir }; } || { ! test -e ${ dir } && test -w $( dirname ${ dir } ); } && echo yes || echo no` ).trim(),
		'Exports folder protected': testsCli( `! test -d ${ dir } && echo 'not created yet' || { test -f ${ dir }/.htaccess && test -f ${ dir }/index.php && echo yes || echo no; }` ).trim(),
		'Export files': String( files.length ),
		'Pending batch actions': String( queue.pending ),
		'Failed batch actions': String( queue.failed ),
		'Oldest pending batch due': queue.oldest ? utc( queue.oldest ) : 'none',
		'Next file clean-up': prune ? utc( Number( prune.time ) ) : 'not scheduled',
	};
}

test.describe( 'Accuracy: screen figures match their sources', () => {
	// The second test reads the state the first builds: a retry runs both again.
	test.describe.configure( { mode: 'serial' } );

	const orderIds: number[] = [];
	let adminName = '';
	let secondId = 0;
	let older: Entry;
	let olderSize = '';

	test.beforeAll( () => {
		wp( `plugin activate ${ SLUG }` );
		phpEval( '$id = Performant\\OrderExport\\ExportJob::current(); if ( $id ) { Performant\\OrderExport\\ExportJob::cancel( $id ); }' );
		wp( 'option delete perfexport_history || true' );
		adminName = wp( `user get ${ process.env.WP_USERNAME ?? 'admin' } --field=display_name` );
		testsCli( `wp user delete ${ SECOND.login } --yes >/dev/null 2>&1 || true` );
		secondId = Number(
			wp( `user create ${ SECOND.login } ${ SECOND.login }@example.org --role=administrator --display_name='${ SECOND.name }' --user_pass='${ SECOND.password }' --porcelain` )
		);
	} );

	test.afterAll( () => {
		phpEval( `foreach ( array( ${ orderIds.join( ', ' ) } ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }` );
		testsCli( `wp user delete ${ SECOND.login } --yes >/dev/null 2>&1 || true` );
		testsCli( 'wp option delete perfexport_history >/dev/null 2>&1 || true; rm -rf wp-content/uploads/performant-order-export' );
	} );

	test( 'Past exports: every row against History, the files and the users', async ( { page, browser } ) => {
		// Two exports through the screen, each waiting on Action Scheduler.
		test.setTimeout( 300_000 );
		orderIds.push( ...createOrders( 1 ) );
		await exportOnScreen( page, 1 );

		orderIds.push( ...createOrders( 2 ) );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const second = await context.newPage();
		await submitLoginForm( second, SECOND.login, SECOND.password );
		await exportOnScreen( second, 3 );
		await context.close();

		const [ newer, oldest ] = history();
		older = oldest;
		expect( [ newer.user_id, newer.orders, older.orders ] ).toEqual( [ secondId, 3, 1 ] );

		// Size from the files on disk, before A's is deleted; then A expires as the daily clean-up would.
		const sizes = JSON.parse(
			phpEval(
				`$out = array(); foreach ( array( "${ newer.file_id }", "${ older.file_id }" ) as $id ) { $path = Performant\\OrderExport\\Files::path_for( $id ); $out[] = size_format( filesize( $path ) - strlen( Performant\\OrderExport\\Files::STUB ) ); } echo wp_json_encode( $out );`
			)
		) as string[];
		olderSize = sizes[ 1 ];
		phpEval( `touch( Performant\\OrderExport\\Files::path_for( "${ older.file_id }" ), time() - DAY_IN_SECONDS - 60 ); Performant\\OrderExport\\Files::prune();` );
		expect( phpEval( `echo is_file( Performant\\OrderExport\\Files::dir() . "/${ older.file_id }" ) ? "there" : "gone";` ) ).toBe( 'gone' );

		await page.goto( '/wp-admin/admin.php?page=perfexport' );
		const expected = JSON.parse(
			phpEval(
				`$f = get_option( "date_format" ) . " " . get_option( "time_format" ); $out = array(); foreach ( Performant\\OrderExport\\History::all() as $e ) { $path = Performant\\OrderExport\\Files::path_for( $e["file_id"] ); $user = get_userdata( $e["user_id"] ); $out[] = array( "when" => wp_date( $f, $e["finished"] ), "who" => $user ? $user->display_name : "", "expires" => is_file( $path ) ? "Expires in " . human_time_diff( time(), filemtime( $path ) + DAY_IN_SECONDS ) : "Expired" ); } echo wp_json_encode( $out );`
			)
		) as { when: string; who: string; expires: string }[];
		expect( expected.map( ( row ) => row.who ) ).toEqual( [ SECOND.name, adminName ] );

		const rows = page.locator( '#perfexport-history tbody tr' );
		await expect( rows ).toHaveCount( 2 );
		const entries = [ newer, older ];
		const size = [ sizes[ 0 ], olderSize ];
		for ( let i = 0; i < 2; i++ ) {
			const cells = rows.nth( i ).locator( 'td' );
			await expect( cells.nth( 0 ) ).toHaveText( expected[ i ].when );
			await expect( cells.nth( 2 ) ).toHaveText( String( entries[ i ].orders ) );
			await expect( cells.nth( 3 ) ).toHaveText( String( entries[ i ].rows ) );
			await expect( cells.nth( 4 ) ).toHaveText( size[ i ] );
			await expect( cells.nth( 5 ) ).toHaveText( expected[ i ].who );
			await expect( cells.nth( 6 ) ).toHaveText( expected[ i ].expires );
		}
		await expect( rows.nth( 0 ).getByRole( 'link', { name: 'Download' } ) ).toBeVisible();
		await expect( rows.nth( 1 ).locator( 'td' ).nth( 6 ) ).toHaveText( 'Expired' );
		await expect( rows.nth( 1 ).getByRole( 'link', { name: 'Download' } ) ).toHaveCount( 0 );
	} );

	test( 'Copy diagnostics and Site Health: each fact against its source', async ( { page } ) => {
		const expected = expectedFacts();
		// Sanity: the known state is the one the facts describe.
		expect( expected[ 'Last export orders' ] ).toBe( '3 written of 3' );

		await page.goto( '/wp-admin/admin.php?page=perfexport&view=support' );
		const block = factsFromText( await page.locator( '#perfexport-diagnostics' ).inputValue() );
		for ( const [ label, value ] of Object.entries( expected ) ) {
			expect( block.get( label ), `Copy diagnostics: ${ label }` ).toBe( value );
		}

		await page.goto( '/wp-admin/site-health.php?tab=debug' );
		const section = page.locator( '#health-check-accordion-block-performant-order-export' );
		await page.locator( '[aria-controls="health-check-accordion-block-performant-order-export"]' ).click();
		await expect( section ).toBeVisible();
		const lines = await section.locator( 'tr' ).evaluateAll( ( trs ) =>
			trs.map( ( tr ) => Array.from( tr.querySelectorAll( 'td, th' ) ).map( ( cell ) => ( cell.textContent ?? '' ).trim() ).join( ': ' ) )
		);
		const health = factsFromText( lines.join( '\n' ) );
		for ( const [ label, value ] of Object.entries( expected ) ) {
			expect( health.get( label ), `Site Health: ${ label }` ).toBe( value );
		}
	} );
} );

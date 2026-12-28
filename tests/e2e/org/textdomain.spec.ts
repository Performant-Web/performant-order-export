import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, testsCli } from '../utils/debug-log';

// Org pain suite, text domain (QUALITY §3, PRINCIPLES P6): with a non-English locale, our screens and
// a front-end page must not trigger WordPress's "_load_textdomain_just_in_time" notice for our domain.
// That notice fires when a string is translated before `init` and a translation file exists. The
// plugin loads its strings on `plugins_loaded`, so it should stay quiet. The German translation is a
// test-only file (tests/e2e/fixtures/), so WordPress has something to load; the translated export
// heading shows that the file was used. Right-to-left and untranslatable strings are covered by
// admin-visual.spec.ts and PHPCS's i18n sniffs.
const DOMAIN = 'performant-order-export-for-woocommerce';
const LOCALE = 'de_DE';
const FIXTURE = `wp-content/plugins/${ DOMAIN }/tests/e2e/fixtures/${ DOMAIN }-${ LOCALE }.l10n.php`;
const TARGET = `wp-content/languages/plugins/${ DOMAIN }-${ LOCALE }.l10n.php`;
// WordPress accepts a locale for the site only when core's .mo for it exists; the test site has none,
// so an empty placeholder stands in (core strings stay English, our domain is still translated).
const CORE_MO = `wp-content/languages/${ LOCALE }.mo`;
const SCREENS = [
	'/wp-admin/admin.php?page=perfexport',
	'/wp-admin/admin.php?page=perfexport&view=profile',
	'/wp-admin/admin.php?page=perfexport&view=support',
	'/wp-admin/index.php',
];
const FRONT_END = '/';

// The option's value before the spec, so the site's locale is put back as it was.
function siteLocale(): string {
	return testsCli( 'wp option get WPLANG 2>/dev/null || true' ).trim();
}

function setSiteLocale( locale: string ): void {
	testsCli( locale ? `wp option update WPLANG ${ locale }` : 'wp option delete WPLANG' );
}

function ourTextDomainNotices( log: string ): string[] {
	return log
		.split( '\n' )
		.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( DOMAIN ) );
}

test.describe( 'Org pain suite: text domain', () => {
	let previousLocale = '';
	let placeholderMade = false;

	test.beforeAll( () => {
		previousLocale = siteLocale();
		// The languages folder is absent on a fresh test site, so make it before anything goes into it.
		testsCli( 'mkdir -p wp-content/languages/plugins' );
		placeholderMade = testsCli( `test -e ${ CORE_MO } && echo kept || { touch ${ CORE_MO } && echo made; }` ).trim() === 'made';
		testsCli( `cp ${ FIXTURE } ${ TARGET }` );
		setSiteLocale( LOCALE );
	} );

	test.afterAll( () => {
		setSiteLocale( previousLocale );
		testsCli( `rm -f ${ TARGET }${ placeholderMade ? ` ${ CORE_MO }` : '' }` );
	} );

	test( `no text-domain loading notice for our domain in ${ LOCALE }; our heading is translated`, async ( { page } ) => {
		clearDebugLog();

		for ( const url of SCREENS ) {
			const response = await page.goto( url );
			expect( response?.status(), `${ url } loads` ).toBeLessThan( 400 );
		}
		await page.goto( `/wp-admin/admin.php?page=perfexport` );
		await expect(
			page.locator( '#perfexport-screen h1' ),
			'the export screen heading comes from the German file, so the file was loaded'
		).toHaveText( 'Bestellexport' );

		const front = await page.goto( FRONT_END );
		expect( front?.status(), 'the front end loads' ).toBeLessThan( 400 );

		const notices = ourTextDomainNotices( readDebugLog() );
		expect( notices, 'no _load_textdomain_just_in_time notice for our domain' ).toEqual( [] );
	} );
} );

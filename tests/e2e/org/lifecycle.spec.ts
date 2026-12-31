import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §10): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. A second run ticks "Keep data"
// and finds the settings still there but the export files gone (#162).
function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-order-export-for-woocommerce/tests/e2e/fixtures/leftovers.php' ) );
}

// The exports folder, as the first export makes it, so the scan proves uninstall removes it.
function makeExportsFolder(): void {
	wpCli( 'eval "Performant\\\\OrderExport\\\\Files::ensure_dir();"' );
}

function uninstall(): string {
	return wpCli( 'plugin uninstall performant-order-export-for-woocommerce --skip-delete' );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000, mode: 'serial' } );

	test.afterAll( async ( { requestUtils } ) => {
		wpCli( 'option delete perfexport_keep_data' );
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'with Keep data ticked, uninstall leaves the settings but deletes the export files', async ( { page, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		makeExportsFolder();
		await page.goto( OUR_SCREEN as string );
		await page.getByLabel( 'Keep profiles and past exports when the plugin is deleted' ).check();
		await page.locator( '#perfexport-keep-data' ).getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.notice-success', { hasText: 'Saved.' } ) ).toBeVisible();
		await expect( page.getByLabel( 'Keep profiles and past exports when the plugin is deleted' ) ).toBeChecked();

		await setPluginStatus( requestUtils, 'inactive' );
		expect( uninstall() ).toContain( 'Success' );

		const left = leftovers();
		expect( left ).toContain( 'option:perfexport_keep_data' );
		// The export files go even then: they may hold personal data (SPEC §10, #162).
		expect( left ).not.toContain( 'uploads:performant-order-export' );

		// Untick it for the next run.
		await setPluginStatus( requestUtils, 'active' );
		await page.goto( OUR_SCREEN as string );
		await page.getByLabel( 'Keep profiles and past exports when the plugin is deleted' ).uncheck();
		await page.locator( '#perfexport-keep-data' ).getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.notice-success', { hasText: 'Saved.' } ) ).toBeVisible();
	} );

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );
		makeExportsFolder();

		await setPluginStatus( requestUtils, 'inactive' );
		expect( uninstall() ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );
} );

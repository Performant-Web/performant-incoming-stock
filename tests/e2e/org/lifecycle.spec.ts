import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §14): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. When the plugin can keep its
// data on uninstall, a second run ticks "Keep data" on our screen and expects only the tables and the log to stay.
function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-incoming-stock/tests/e2e/fixtures/leftovers.php' ) );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-incoming-stock --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );

	test( 'with "Keep data" ticked, uninstall keeps the tables and the event log only', async ( { page, admin, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
		await page.getByRole( 'checkbox', { name: 'Keep shipments, reorder settings and the event log when the plugin is deleted' } ).check();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.notice-success', { hasText: 'Saved.' } ) ).toBeVisible();
		await expect( page.getByRole( 'checkbox', { name: 'Keep shipments, reorder settings and the event log when the plugin is deleted' } ) ).toBeChecked();

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-incoming-stock --skip-delete' ) ).toContain( 'Success' );

		const left = leftovers();
		expect( left.filter( ( name ) => name.startsWith( 'table:' ) ).map( ( name ) => name.replace( /^table:.*?perfinc_/, '' ) ).sort() ).toEqual( [ 'lines', 'shipments' ] );
		expect( left.filter( ( name ) => ! name.startsWith( 'table:' ) && name !== 'option:perfinc_log' ), 'only the tables and the log stay' ).toEqual( [] );
		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );

		// "Keep data" went with the other options, so a second uninstall removes the rest.
		expect( wpCli( 'plugin uninstall performant-incoming-stock --skip-delete' ) ).toContain( 'Success' );
		expect( leftovers() ).toEqual( [] );
	} );
} );

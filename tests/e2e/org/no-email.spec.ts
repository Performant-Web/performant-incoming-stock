import { type Page } from '@playwright/test';
import { test, expect, type Admin } from '@wordpress/e2e-test-utils-playwright';
import { mailCalls, mailLogger, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, SPEC §6 Must never 4 "Send an email or any request off the site",
// SPEC §7 "Email to shoppers when a shipment lands" is not ours): activating the plugin, the main flow, a
// receive of a sold-out product, a cancel, a delete and the rollover make no wp_mail() call from our files.
// The test-only mu-plugin tests/e2e/fixtures/mail-logger.php short-circuits every wp_mail() on pre_wp_mail,
// so nothing is sent, and notes each call with its call stack. WooCommerce itself may mail about stock; only
// a call with one of our files on its stack fails this spec.
const OURS = 'plugins/performant-incoming-stock/';
const expected = '2099-06-15'; // A fixed future date: no real clock in the spec (QUALITY §8.1 item 4).

const productIds: number[] = [];

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		mailLogger( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		mailLogger( 'off' );
		await setPluginStatus( requestUtils, 'active' );
		for ( const id of productIds ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ id }?force=true` } );
		}
		await requestUtils.deleteAllPages();
	} );

	test( 'activation, the main flow, a receive, a cancel, a delete and the rollover send no email from our files', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		const tag = Date.now();
		const sku = `PERFINC-MAIL-${ tag }`;
		const product = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'No email spec product', sku, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 0 },
		} );
		productIds.push( product.id );

		// Receive a sold-out product in full: the stock rise is the flow that could mail a shopper or a manager.
		const received = `Receive ${ tag }`;
		await addShipment( page, admin, sku, received );
		await receive( page, admin, received );

		// Cancel one shipment and delete another (it has no receipts, so the Delete link is there).
		const cancelled = `Cancel ${ tag }`;
		await addShipment( page, admin, sku, cancelled );
		await cancel( page, admin, cancelled );

		const deleted = `Delete ${ tag }`;
		await addShipment( page, admin, sku, deleted );
		await remove( page, admin, deleted );

		wpCli( `eval 'do_action( "perfinc_rollover" );'` );

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, recipients: call.recipients } ) ) );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls made from our files (SPEC §6 Must never 4)' ).toEqual( [] );
	} );
} );

/** The list row this spec created, found by its own supplier, not by its position in the list. */
function rowFor( page: Page, supplier: string ) {
	return page.getByRole( 'row' ).filter( { has: page.getByRole( 'cell', { name: supplier, exact: true } ) } );
}

async function addShipment( page: Page, admin: Admin, sku: string, supplier: string ): Promise< void > {
	await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
	await page.getByLabel( 'Supplier' ).fill( supplier );
	await page.locator( '.select2-selection' ).first().click();
	await page.locator( '.select2-search__field' ).fill( sku );
	await page.locator( '.select2-results__option' ).first().click();
	await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );
	await page.locator( '#perfinc-expected' ).fill( expected );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();
}

async function receive( page: Page, admin: Admin, supplier: string ): Promise< void > {
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = rowFor( page, supplier );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	await row.getByRole( 'link', { name: 'Receive' } ).click();
	await page.getByRole( 'button', { name: 'Next' } ).click();
	await page.getByRole( 'button', { name: 'Confirm' } ).click();
	await expect( page.getByText( /Added 10 to stock for No email spec product/ ) ).toBeVisible();
}

async function cancel( page: Page, admin: Admin, supplier: string ): Promise< void > {
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = rowFor( page, supplier );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	await row.getByRole( 'link', { name: 'Cancel', exact: true } ).click();
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	await expect( rowFor( page, supplier ) ).toContainText( 'Cancelled' );
}

async function remove( page: Page, admin: Admin, supplier: string ): Promise< void > {
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = rowFor( page, supplier );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	await row.getByRole( 'link', { name: 'Delete', exact: true } ).click();
	await page.getByRole( 'button', { name: 'Delete', exact: true } ).click();
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	await expect( rowFor( page, supplier ) ).toHaveCount( 0 );
}

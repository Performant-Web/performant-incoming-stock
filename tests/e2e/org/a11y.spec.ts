import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from '../utils/debug-log';

// Org pain suite, accessibility (QUALITY §3, SPEC §9, design-guidance 12): axe-core on each of our
// Incoming Stock screens, failing on any violation of impact serious or critical. Moderate and minor
// ones are attached to the test's report, not failed on.
//
// axe-core is injected from node_modules (the dev image's copy, which CI's dev-check uses too),
// not through @axe-core/playwright: the image doesn't have that wrapper, and calling axe.run()
// ourselves is all the wrapper would do here.
//
// Only our part of the page is checked: #wpbody-content, without WordPress core's chrome around it
// (admin bar, admin menu, footer), which isn't ours to fix. Select2's rendered product search
// (.select2-container) is WooCommerce's own markup, drawn over our labelled select; it is left out.
const PLUGIN = 'performant-incoming-stock/performant-incoming-stock';
// A fixed SKU, not a timestamp: no real clock in a test or its fixture (QUALITY §8.1 item 4).
const SKU = 'PERFINC-A11Y';
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];
const WRAPPER = [ '#wpbody-content' ];
const SELECT2 = [ '.select2-container' ];
// Shipments are made with wp eval through the plugin's own API, with a fixed future date (QUALITY §8.1 item 4).
const FUTURE = '2099-06-01';
const SHIPMENTS = 'Performant\\IncomingStock\\Lifecycle::shipments_table()';
const LINES = 'Performant\\IncomingStock\\Lifecycle::lines_table()';

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

async function axeViolations( page: Page, include: string[], exclude: string[] ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( { tags, selectors, skipped } ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: selectors.map( ( s: string ) => [ s ] ), exclude: skipped.map( ( s: string ) => [ s ] ) }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, { tags: TAGS, selectors: include, skipped: exclude } );
}

async function expectAccessible( page: Page, name: string, exclude: string[] = [] ): Promise< void > {
	const violations = await axeViolations( page, WRAPPER, exclude );
	await test.info().attach( `axe-${ name }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

/** Run PHP through wp eval; the snippet uses double quotes only (it sits inside single quotes for the shell). */
function php( code: string ): string {
	return wpCli( `eval '${ code }'` );
}

/** Empty both tables, so each test starts from the state it names. */
function reset(): void {
	php( `global $wpdb; $wpdb->query( "TRUNCATE TABLE " . ${ LINES } ); $wpdb->query( "TRUNCATE TABLE " . ${ SHIPMENTS } );` );
}

/** An open shipment of three of one product; returns its ID. */
function seedOpen( productId: number ): number {
	return Number( php( `echo Performant\\IncomingStock\\Shipments::create( "A11y supplier", "${ FUTURE }", array( array( ${ productId }, 3 ) ) );` ).trim() );
}

test.describe( 'Org pain suite: accessibility', () => {
	let productId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		// A product left by an earlier run would hold the SKU; clear it before making ours.
		const stale = await requestUtils.rest< { id: number }[] >( { method: 'GET', path: `/wc/v3/products?sku=${ SKU }` } );
		for ( const old of stale ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ old.id }?force=true` } );
		}
		const product = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'A11y product', sku: SKU, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 0 },
		} );
		productId = product.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ productId }?force=true` } );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		reset();
	} );

	test.afterEach( () => {
		php( `Performant\\IncomingStock\\Lifecycle::ensure();` );
		reset();
	} );

	test( 'the list, empty', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
		await expect( page.getByRole( 'heading', { name: 'Incoming Stock' } ) ).toBeVisible();

		await expectAccessible( page, 'list-empty' );
	} );

	test( 'the list, with open, cancelled and received shipments', async ( { admin, page } ) => {
		seedOpen( productId );
		const cancelled = seedOpen( productId );
		php( `Performant\\IncomingStock\\Shipments::cancel( ${ cancelled } );` );
		const received = seedOpen( productId );
		php( `$shipment = Performant\\IncomingStock\\Shipments::get( ${ received } ); Performant\\IncomingStock\\Receiver::receive_line( (int) $shipment["lines"][0]["id"], 0, 3 );` );

		await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
		await expect( page.locator( '#the-list tr' ) ).toHaveCount( 3 );

		await expectAccessible( page, 'list-with-rows' );
	} );

	test( 'the add form', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
		await expect( page.getByLabel( 'Supplier' ) ).toBeVisible();

		await expectAccessible( page, 'add-form', SELECT2 );
	} );

	test( 'the add form, after a refused save with its field messages', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
		// The browser's own required check would stop the submit before the server answers; leave it to the server.
		await page.locator( '#perfinc-expected' ).evaluate( ( el ) => el.removeAttribute( 'required' ) );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.perfinc-error, .form-invalid, .error' ).first() ).toBeVisible();

		await expectAccessible( page, 'add-form-refused', SELECT2 );
	} );

	test( 'the edit form, on an open shipment', async ( { admin, page } ) => {
		const id = seedOpen( productId );
		await admin.visitAdminPage( 'admin.php', `page=perfinc&action=edit&id=${ id }` );
		await expect( page.getByLabel( 'Supplier' ) ).toHaveValue( 'A11y supplier' );

		await expectAccessible( page, 'edit-form', SELECT2 );
	} );

	test( 'the read-only view, on a received shipment', async ( { admin, page } ) => {
		const id = seedOpen( productId );
		php( `$shipment = Performant\\IncomingStock\\Shipments::get( ${ id } ); Performant\\IncomingStock\\Receiver::receive_line( (int) $shipment["lines"][0]["id"], 0, 3 );` );
		await admin.visitAdminPage( 'admin.php', `page=perfinc&action=view&id=${ id }` );
		await expect( page.getByRole( 'heading', { name: `Shipment #${ id }` } ) ).toBeVisible();

		await expectAccessible( page, 'view-received' );
	} );

	test( 'the receive page, step one and its confirm step', async ( { admin, page } ) => {
		const id = seedOpen( productId );
		await admin.visitAdminPage( 'admin.php', `page=perfinc&action=receive&id=${ id }` );
		await expect( page.getByRole( 'button', { name: 'Next' } ) ).toBeVisible();

		await expectAccessible( page, 'receive-step-one' );

		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page.getByRole( 'button', { name: 'Confirm' } ) ).toBeVisible();

		await expectAccessible( page, 'receive-confirm' );
	} );

	test( 'the delete confirm page', async ( { admin, page } ) => {
		const id = seedOpen( productId );
		await admin.visitAdminPage( 'admin.php', `page=perfinc&action=delete&id=${ id }` );
		await expect( page.getByRole( 'button', { name: 'Delete' } ) ).toBeVisible();

		await expectAccessible( page, 'delete-confirm' );
	} );

	test( 'the list, with the tables dropped', async ( { admin, page } ) => {
		php( `global $wpdb; $wpdb->query( "DROP TABLE IF EXISTS " . ${ SHIPMENTS } );` );
		await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
		await expect( page.locator( '.perfinc-status-red' ) ).toBeVisible();

		await expectAccessible( page, 'list-tables-missing' );
	} );
} );

import { request as playwrightRequest } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';

// SPEC §8 F4, T-C1: with a full-page cache in front of the product page (tests/e2e/fixtures/page-cache.php),
// the first anonymous request after every change shows the new state, and the next one is served from the cache.
// Dates are fixed literals (no real clock, QUALITY §8.1 item 4). Names are unique per worker and repeat.
const FIXTURE = 'wp-content/plugins/performant-incoming-stock/tests/e2e/fixtures/page-cache.php';
const MU = 'wp-content/mu-plugins/perfinc-test-page-cache.php';
const CACHE = 'wp-content/cache/perfinc-test-page-cache';
const SHIPMENTS = '\\Performant\\IncomingStock\\Shipments';

type Made = { id: number; permalink: string };
let simple: Made;
let variable: Made;
let variation: Made;
let tag = '';
let savedState = '';
let comingSoon = '';

/** Remove every shipment this spec made, received ones too (they are its own data), and the leftovers of a failed run. */
function sweep(): void {
	const php = 'global $wpdb; $t = \\Performant\\IncomingStock\\Lifecycle::shipments_table(); foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE supplier LIKE %s", $t, "Cache spec %" ) ) as $id ) { \\Performant\\IncomingStock\\Lines::delete_for_shipment( (int) $id ); $wpdb->delete( $t, array( "id" => (int) $id ) ); }';
	wpCli( `eval '${ php }'` );
}

function clearCache(): void {
	testsCli( `rm -rf ${ CACHE }` );
}

function makeShipment( expected: string, supplier: string ): number {
	const id = Number( wpCli( `eval 'echo ${ SHIPMENTS }::create( "${ supplier }", "${ expected }", array( array( ${ simple.id }, 10 ), array( ${ variation.id }, 10 ) ) );'` ).trim() );
	return id;
}

/** The first anonymous request after a change is a miss with the new state, the one after it a hit with the same. */
async function expectFresh( expectedText: string | null ): Promise< void > {
	const anonymous = await playwrightRequest.newContext( { baseURL: test.info().project.use.baseURL, storageState: { cookies: [], origins: [] } } );
	for ( const [ product, label ] of [ [ simple, 'simple' ], [ variable, 'variable' ] ] as const ) {
		for ( const served of [ 'miss', 'hit' ] ) {
			const response = await anonymous.get( product.permalink );
			expect( response.status(), `${ label } page loads` ).toBe( 200 );
			expect( response.headers()[ 'x-perfinc-test-cache' ], `${ label } page is a ${ served }` ).toBe( served );
			// Compare the line, not the whole page, so a failure prints something readable.
			const html = ( await response.text() ).match( /Expected on[^<]*/ )?.[ 0 ] ?? 'no line';
			if ( expectedText ) {
				expect( html, `${ label } page shows ${ expectedText }` ).toContain( expectedText );
			} else {
				expect( html, `${ label } page has no expected line` ).toBe( 'no line' );
			}
		}
	}
	await anonymous.dispose();
}

async function listRow( page: import( '@playwright/test' ).Page, admin: any, supplier: string ) {
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = page.getByRole( 'row' ).filter( { has: page.getByRole( 'cell', { name: supplier, exact: true } ) } );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	return row;
}

async function pick( page: import( '@playwright/test' ).Page, index: number, sku: string ): Promise< void > {
	await page.locator( '.select2-selection' ).nth( index ).click();
	await page.locator( '.select2-search__field' ).fill( sku );
	// A variation's search also lists its parent (not addable), so pick the option that carries the SKU.
	await page.locator( '.select2-results__option', { hasText: sku } ).filter( { hasNotText: 'Searching' } ).first().click();
}

test.describe( 'page cache', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		tag = `w${ test.info().workerIndex }r${ test.info().repeatEachIndex }`;
		simple = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Cache simple ${ tag }`, sku: `PERFINC-CS-${ tag }`, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 0 },
		} );
		variable = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Cache variable ${ tag }`, type: 'variable', attributes: [ { name: 'Size', visible: true, variation: true, options: [ 'S' ] } ] },
		} );
		variation = await requestUtils.rest( {
			method: 'POST',
			path: `/wc/v3/products/${ variable.id }/variations`,
			data: { sku: `PERFINC-CV-${ tag }`, regular_price: '5', manage_stock: true, stock_quantity: 0, attributes: [ { name: 'Size', option: 'S' } ] },
		} );
		savedState = wpCli( 'option get perfinc_state --format=json' ).trim();
		// A store that is "coming soon" shows anonymous visitors that page, not the product.
		comingSoon = wpCli( 'option get woocommerce_coming_soon' ).trim();
		wpCli( 'option update woocommerce_coming_soon no' );
		sweep();
		testsCli( `rm -rf ${ CACHE } && mkdir -p wp-content/mu-plugins && cp ${ FIXTURE } ${ MU }` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -rf ${ CACHE } ${ MU }` );
		sweep();
		for ( const product of [ simple, variable ] ) {
			if ( product ) {
				await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ product.id }?force=true` } );
			}
		}
		if ( comingSoon ) {
			wpCli( `option update woocommerce_coming_soon ${ comingSoon }` );
		}
		if ( savedState ) {
			wpCli( `option update perfinc_state '${ savedState }' --format=json` );
		}
	} );

	test( 'every change shows on the next request, and the rollover too', async ( { admin, page } ) => {
		const supplier = `Cache spec ${ tag }`;
		await expectFresh( null );

		// Save.
		await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
		await page.getByLabel( 'Supplier' ).fill( supplier );
		await pick( page, 0, `PERFINC-CS-${ tag }` );
		await page.locator( 'input[name="qty[]"]' ).nth( 0 ).fill( '10' );
		await pick( page, 1, `PERFINC-CV-${ tag }` );
		await page.locator( 'input[name="qty[]"]' ).nth( 1 ).fill( '10' );
		await page.locator( '#perfinc-expected' ).fill( '2099-06-01' );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();
		await expectFresh( 'June 1, 2099' );

		// Change the date.
		let row = await listRow( page, admin, supplier );
		await row.getByRole( 'link', { name: 'Edit' } ).first().click();
		await page.locator( '#perfinc-expected' ).fill( '2099-05-01' );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();
		await expectFresh( 'May 1, 2099' );

		// Cancel.
		row = await listRow( page, admin, supplier );
		await row.getByRole( 'link', { name: 'Cancel' } ).click();
		await expect( page.getByText( 'Shipment cancelled.' ) ).toBeVisible();
		await expectFresh( null );

		// Receive in full.
		const received = `${ supplier } receive`;
		makeShipment( '2099-06-01', received );
		clearCache();
		await expectFresh( 'June 1, 2099' );
		row = await listRow( page, admin, received );
		await row.getByRole( 'link', { name: 'Receive' } ).click();
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await page.getByRole( 'button', { name: 'Confirm' } ).click();
		await expect( page.getByText( /Added 10 to stock/ ).first() ).toBeVisible();
		await expectFresh( null );
		wpCli( `eval 'wc_update_product_stock( ${ simple.id }, 0 ); wc_update_product_stock( ${ variation.id }, 0 );'` ); // Sold out again for the next step.

		// Delete.
		const doomed = `${ supplier } delete`;
		makeShipment( '2099-06-01', doomed );
		clearCache();
		await expectFresh( 'June 1, 2099' );
		row = await listRow( page, admin, doomed );
		await row.getByRole( 'link', { name: 'Delete' } ).click();
		await page.getByRole( 'button', { name: 'Delete' } ).click();
		await expect( page.getByText( 'Shipment deleted.' ) ).toBeVisible();
		await expectFresh( null );

		// Rollover: midnight passes with no purge, so the cached page is stale until the job runs.
		const rolling = makeShipment( '2099-06-01', `${ supplier } rollover` );
		clearCache();
		await expectFresh( 'June 1, 2099' );
		const table = wpCli( 'eval \'global $wpdb; echo $wpdb->prefix . "perfinc_shipments";\'' ).trim();
		wpCli( `db query "UPDATE ${ table } SET expected = '2020-01-02' WHERE id = ${ rolling }"` );
		const lastRollover = Date.UTC( 2020, 0, 1, 12 ) / 1000;
		wpCli( `option update perfinc_state '{"last_rollover":${ lastRollover },"last_error":""}' --format=json` );
		const anonymous = await playwrightRequest.newContext( { baseURL: test.info().project.use.baseURL, storageState: { cookies: [], origins: [] } } );
		const stale = await anonymous.get( simple.permalink );
		expect( stale.headers()[ 'x-perfinc-test-cache' ] ).toBe( 'hit' );
		expect( await stale.text() ).toContain( 'Expected on' );
		await anonymous.dispose();
		wpCli( 'eval \'\\Performant\\IncomingStock\\Jobs\\RolloverJob::run();\'' );
		await expectFresh( null );
	} );
} );

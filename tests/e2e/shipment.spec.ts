import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// Adding a shipment from the form (SPEC §8 F1). The expected date is a fixed future literal and the names are
// unique per worker and repeat, so the run reads no real clock (QUALITY §8.1 item 4) and finds only its own row.
function tagFor(): string {
	return `w${ test.info().workerIndex }r${ test.info().repeatEachIndex }`;
}
const EXPECTED = '2099-06-30';
let productId = 0;
let supplier = '';

test.describe( 'adding a shipment', () => {
	test.beforeAll( () => {
		supplier = `E2E shipment ${ tagFor() }`;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		// Leave nothing behind: delete the shipment this run saved by its unique supplier name, then the product.
		const id = wpCli( `eval 'global $wpdb; echo $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE supplier = %s", \\Performant\\IncomingStock\\Lifecycle::shipments_table(), "${ supplier }" ) );'` ).trim();
		if ( Number( id ) > 0 ) {
			wpCli( `eval '\\Performant\\IncomingStock\\Shipments::delete( ${ Number( id ) } );'` );
		}
		if ( productId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ productId }?force=true` } );
		}
	} );

	test( 'adds a shipment from the form and the list shows it as Open with 0 of 10', async ( { admin, page, requestUtils } ) => {
		const sku = `PERFINC-SHIPMENT-ADD-${ tagFor() }`;
		const product = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Shipment spec product ${ tagFor() }`, sku, type: 'simple', regular_price: '5' },
		} );
		productId = product.id;
		await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );

		await page.locator( '#perfinc-supplier' ).fill( supplier );
		await page.locator( '.select2-selection' ).first().click();
		await page.locator( '.select2-search__field' ).fill( sku );
		await page.locator( '.select2-results__option' ).first().click();
		await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );
		await page.locator( '#perfinc-expected' ).fill( EXPECTED );
		await page.getByRole( 'button', { name: 'Save' } ).click();

		await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();
		const row = page.getByRole( 'row' ).filter( { has: page.getByRole( 'cell', { name: supplier, exact: true } ) } );
		await expect( row ).toContainText( 'Open' );
		await expect( row ).toContainText( '0 of 10' );
	} );
} );

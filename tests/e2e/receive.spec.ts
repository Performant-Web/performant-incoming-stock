import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Names are unique per worker and repeat, so --repeat-each and parallel workers don't collide.
function namesFor(): { sku: string; supplier: string } {
	const tag = `w${ test.info().workerIndex }r${ test.info().repeatEachIndex }`;
	return { sku: `PERFINC-RCV-${ tag }`, supplier: `Receive spec ${ tag }` };
}
const expected = '2099-06-15'; // A fixed future date: no real clock in the spec (QUALITY §8.1 item 4).

let productId = 0;

test.afterAll( async ( { requestUtils } ) => {
	// A received shipment keeps its receipts (SPEC §8 F4), so only the product it created is deleted here.
	if ( productId ) {
		await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ productId }?force=true` } );
	}
} );

test( 'receives a shipment in full and the product stock rises by 10', async ( { admin, page, requestUtils } ) => {
	const { sku, supplier } = namesFor();
	const product = await requestUtils.rest< { id: number } >( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name: 'Receive spec product', sku, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 5 },
	} );
	productId = product.id;

	await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
	await page.getByLabel( 'Supplier' ).fill( supplier );
	await page.locator( '.select2-selection' ).first().click();
	await page.locator( '.select2-search__field' ).fill( sku );
	await page.locator( '.select2-results__option' ).first().click();
	await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );
	await page.locator( '#perfinc-expected' ).fill( expected );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();

	// Find the open row this spec created. Earlier runs leave received shipments behind (SPEC §8 F4),
	// so the status cell narrows the match to the one open row for this supplier.
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = page
		.getByRole( 'row' )
		.filter( { has: page.getByRole( 'cell', { name: supplier, exact: true } ) } )
		.filter( { has: page.getByRole( 'cell', { name: 'Open', exact: true } ) } );
	await expect( row ).toHaveCount( 1 );
	// The row's shipment number (its `#<id>` link) identifies it after Confirm, when the page has moved on.
	const shipmentNo = ( await row.getByRole( 'link', { name: /^#\d+$/ } ).textContent() ) ?? '';
	await row.hover();
	await row.getByRole( 'link', { name: 'Receive' } ).click();
	await page.getByRole( 'button', { name: 'Next' } ).click();
	await page.getByRole( 'button', { name: 'Confirm' } ).click();

	await expect( page.getByText( /Added 10 to stock for Receive spec product/ ) ).toBeVisible();
	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const received = page.getByRole( 'row' ).filter( { has: page.getByRole( 'link', { name: shipmentNo, exact: true } ) } );
	await expect( received ).toContainText( 'Received' );

	await admin.visitAdminPage( 'post.php', `post=${ product.id }&action=edit` );
	await expect( page.locator( '#_stock' ) ).toHaveValue( '15' );
} );

import { test, expect } from '@wordpress/e2e-test-utils-playwright';

let productId = 0;

test.afterAll( async ( { requestUtils } ) => {
	if ( productId ) {
		await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ productId }?force=true` } );
	}
} );

test( 'a product with a reorder point and target shows in the reorder report with its suggested quantity', async ( { admin, page, requestUtils } ) => {
	const tag = `w${ test.info().workerIndex }r${ test.info().repeatEachIndex }`;
	const name = `Reorder spec ${ tag }`;
	const product = await requestUtils.rest< { id: number } >( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 2 },
	} );
	productId = product.id;

	await admin.visitAdminPage( 'post.php', `post=${ productId }&action=edit` );
	await page.locator( '.inventory_options > a' ).click();
	await page.locator( '#_perfinc_reorder_point' ).fill( '5' );
	await page.locator( '#_perfinc_target' ).fill( '40' );
	await page.getByRole( 'button', { name: 'Update' } ).click();
	await expect( page.getByText( 'Product updated.' ) ).toBeVisible();

	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	await page.getByRole( 'link', { name: 'Reorder report' } ).click();
	const row = page.getByRole( 'row' ).filter( { hasText: name } );
	await expect( row ).toHaveCount( 1 );
	await expect( row.getByRole( 'cell', { name: '38', exact: true } ) ).toBeVisible();
} );

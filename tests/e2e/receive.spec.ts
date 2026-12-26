import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test( 'receives a shipment in full and the product stock rises by 10', async ( { admin, page, requestUtils } ) => {
	const sku = `PERFINC-RCV-${ Date.now() }`;
	const product = await requestUtils.rest< { id: number } >( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name: 'Receive spec product', sku, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 5 },
	} );
	const next = new Date();
	next.setFullYear( next.getFullYear() + 5 ); // Last by date, so the newest row when sorted descending.
	await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
	await page.locator( '.select2-selection' ).first().click();
	await page.locator( '.select2-search__field' ).fill( sku );
	await page.locator( '.select2-results__option' ).first().click();
	await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );
	await page.locator( '#perfinc-expected' ).fill( next.toISOString().slice( 0, 10 ) );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();

	await admin.visitAdminPage( 'admin.php', 'page=perfinc&orderby=expected&order=desc' );
	// The newest shipment is the one with the highest number.
	await expect( page.locator( 'table.wp-list-table tbody tr th strong a' ).first() ).toBeVisible();
	const numbers = await page.locator( 'table.wp-list-table tbody tr th strong a' ).allTextContents();
	const newest = Math.max( ...numbers.map( ( text ) => Number( text.replace( '#', '' ) ) ) );
	const row = page.locator( 'table.wp-list-table tbody tr' ).filter( { has: page.getByRole( 'link', { name: `#${ newest }`, exact: true } ) } );
	await row.hover();
	await row.getByRole( 'link', { name: 'Receive' } ).click();
	await page.getByRole( 'button', { name: 'Next' } ).click();
	await page.getByRole( 'button', { name: 'Confirm' } ).click();

	await expect( page.getByText( /Added 10 to stock for Receive spec product/ ) ).toBeVisible();
	await expect( page.locator( 'table.wp-list-table tbody tr' ).filter( { has: page.getByRole( 'link', { name: `#${ newest }`, exact: true } ) } ) ).toContainText( 'Received' );

	await admin.visitAdminPage( 'post.php', `post=${ product.id }&action=edit` );
	await expect( page.locator( '#_stock' ) ).toHaveValue( '15' );
} );

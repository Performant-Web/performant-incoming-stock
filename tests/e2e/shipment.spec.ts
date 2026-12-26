import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test( 'adds a shipment from the form and the list shows it as Open with 0 of 10', async ( { admin, page, requestUtils } ) => {
	const sku = `PERFINC-E2E-${ Date.now() }`;
	await requestUtils.rest( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name: 'Shipment spec product', sku, type: 'simple', regular_price: '5' },
	} );
	await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );

	await page.locator( '.select2-selection' ).first().click();
	await page.locator( '.select2-search__field' ).fill( sku );
	await page.locator( '.select2-results__option' ).first().click();
	await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );

	const next = new Date();
	next.setMonth( next.getMonth() + 1 );
	await page.locator( '#perfinc-expected' ).fill( next.toISOString().slice( 0, 10 ) );
	await page.getByRole( 'button', { name: 'Save' } ).click();

	await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();
	const row = page.locator( 'table.wp-list-table tbody tr' ).first();
	await expect( row ).toContainText( 'Open' );
	await expect( row ).toContainText( '0 of 10' );
} );

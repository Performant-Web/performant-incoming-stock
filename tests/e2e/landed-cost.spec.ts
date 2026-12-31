import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

const expected = '2099-06-15'; // A fixed future date: no real clock in the spec (QUALITY §8.1 item 4).

let productId = 0;
let featureWasOn: boolean | null = null;

const featuresPage = 'page=wc-settings&tab=advanced&section=features';

test.afterAll( async ( { requestUtils } ) => {
	if ( productId ) {
		await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ productId }?force=true` } );
	}
	// A received shipment can't be deleted in the UI (SPEC §8 F4), so the spec removes its own rows, and any left by a failed run.
	const php = 'global $wpdb; $t = \\Performant\\IncomingStock\\Lifecycle::shipments_table(); foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE supplier LIKE %s", $t, "Cost spec %" ) ) as $id ) { \\Performant\\IncomingStock\\Lines::delete_for_shipment( (int) $id ); $wpdb->delete( $t, array( "id" => (int) $id ) ); }';
	wpCli( `eval '${ php }'` );
	expect( wpCli( 'eval \'global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE supplier LIKE %s", \\Performant\\IncomingStock\\Lifecycle::shipments_table(), "Cost spec %" ) );\'' ).trim() ).toBe( '0' );
	if ( featureWasOn === false ) {
		wpCli( 'option update woocommerce_feature_cost_of_goods_sold_enabled no' );
	}
} );

test( 'applies the landed cost: sees old and new cost, confirms, and the product shows it', async ( { admin, page, requestUtils } ) => {
	const tag = `w${ test.info().workerIndex }r${ test.info().repeatEachIndex }`;
	const sku = `PERFINC-COST-${ tag }`;
	const supplier = `Cost spec ${ tag }`;
	const product = await requestUtils.rest< { id: number } >( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name: 'Cost spec product', sku, type: 'simple', regular_price: '30', manage_stock: true, stock_quantity: 0 },
	} );
	productId = product.id;

	// Turn on Cost of Goods Sold in WooCommerce → Settings → Advanced → Features.
	await admin.visitAdminPage( 'admin.php', featuresPage );
	const feature = page.locator( '#woocommerce_feature_cost_of_goods_sold_enabled' );
	featureWasOn = featureWasOn ?? ( await feature.isChecked() );
	if ( ! ( await feature.isChecked() ) ) {
		await feature.check();
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( feature ).toBeChecked();
	}

	await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
	await page.getByLabel( 'Supplier' ).fill( supplier );
	await page.locator( '.select2-selection' ).first().click();
	await page.locator( '.select2-search__field' ).fill( sku );
	await page.locator( '.select2-results__option' ).first().click();
	await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );
	await page.locator( 'input[name="unit_cost[]"]' ).first().fill( '2.00' );
	await page.locator( '#perfinc-freight' ).fill( '30.00' );
	await page.locator( '#perfinc-expected' ).fill( expected );
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();

	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = page
		.getByRole( 'row' )
		.filter( { has: page.getByRole( 'cell', { name: supplier, exact: true } ) } )
		.filter( { has: page.getByRole( 'cell', { name: 'Open', exact: true } ) } );
	await expect( row ).toHaveCount( 1 );
	const shipmentNo = ( ( await row.getByRole( 'link', { name: /^#\d+$/ } ).textContent() ) ?? '' ).replace( '#', '' );
	await row.hover();
	await row.getByRole( 'link', { name: 'Receive' } ).click();
	await page.getByRole( 'button', { name: 'Next' } ).click();
	await page.getByRole( 'button', { name: 'Confirm' } ).click();
	await expect( page.getByText( /Added 10 to stock/ ) ).toBeVisible();

	await admin.visitAdminPage( 'admin.php', `page=perfinc&action=view&id=${ shipmentNo }` );
	await page.getByRole( 'link', { name: 'Apply landed cost' } ).click();
	await expect( page.getByText( 'Use this cost' ) ).toBeVisible();
	await expect( page.getByRole( 'row' ).filter( { hasText: 'Cost spec product' } ).getByRole( 'cell', { name: 'None', exact: true } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Confirm' } ).click();
	await expect( page.getByText( 'Cost applied to 1 product.' ) ).toBeVisible();

	await admin.visitAdminPage( 'post.php', `post=${ product.id }&action=edit` );
	await expect( page.locator( '#_cogs_value' ) ).toHaveValue( /^5(\.0+)?$/ );
} );

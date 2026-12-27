import { expect, test, type Browser, type Page } from '@playwright/test';
import type { Admin, Editor, RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './login';
import { wpCli } from './debug-log';

// The org pain suite's main flow (QUALITY §3): log in and edit a page in the block editor, then do the plugin's job:
// record a shipment, see its line on the product page, receive it, run the rollover. OUR_SCREEN is our screen's path.
export const PLUGIN = 'performant-incoming-stock/performant-incoming-stock';
export const OUR_SCREEN: string | null = '/wp-admin/admin.php?page=perfinc';

type Fixtures = { browser: Browser; page: Page; admin: Admin; editor: Editor; requestUtils: RequestUtils };

export async function setPluginStatus( requestUtils: RequestUtils, status: 'active' | 'inactive' ): Promise< void > {
	await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status } } );
}

/** Log in through wp-login.php in a fresh browser context, as the tests' administrator. */
async function logIn( browser: Browser ): Promise< void > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	await submitLoginForm( page, process.env.WP_USERNAME ?? 'admin', process.env.WP_PASSWORD ?? 'password' );
	await expect( page.locator( '#wpadminbar' ) ).toBeAttached();
	await context.close();
}

async function editPage( { page, admin, editor, requestUtils }: Fixtures, title: string ): Promise< void > {
	const created = await requestUtils.createPage( { title: 'Main flow page', content: 'Main flow.', status: 'publish' } );
	await admin.editPost( created.id );
	await editor.canvas.getByRole( 'textbox', { name: 'Add title' } ).click();
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type( title );
	await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
	await expect( page.locator( '.components-snackbar', { hasText: 'Page updated.' } ) ).toBeVisible();
}

let flowCount = 0;

/** The shop side of the flow, on a classic theme: the dev site's block themes don't print the expected line. */
async function shipmentFlow( { page, admin, browser, requestUtils }: Fixtures ): Promise< void > {
	const sku = `PERFINC-FLOW-w${ test.info().workerIndex }-${ ++flowCount }`;
	const supplier = 'Main flow supplier';
	const product = await requestUtils.rest< { id: number; name: string; permalink: string } >( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name: 'Main flow product', sku, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 0 },
	} );

	await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
	await page.getByLabel( 'Supplier' ).fill( supplier );
	await page.locator( '.select2-selection' ).first().click();
	await page.locator( '.select2-search__field' ).fill( sku );
	await page.locator( '.select2-results__option' ).first().click();
	await page.locator( 'input[name="qty[]"]' ).first().fill( '3' );
	await page.locator( '#perfinc-expected' ).fill( '2099-06-01' ); // A fixed future date: no clock (QUALITY §8.1 item 4).
	await page.getByRole( 'button', { name: 'Save' } ).click();
	await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();

	const theme = wpCli( 'theme list --status=active --field=name' ).trim();
	// Block themes don't print the expected line, so only a classic theme counts. Use an installed one, else install storefront.
	const installed = wpCli( `eval 'foreach ( wp_get_themes() as $slug => $t ) { if ( ! $t->is_block_theme() ) { echo $slug . "\\n"; } }'` )
		.split( '\n' ).map( ( name ) => name.trim() ).filter( Boolean );
	const classic = installed[ 0 ] ?? 'storefront';
	const installedHere = installed.length === 0;
	// A store that is "coming soon" shows a logged-out visitor that page, not the product (as in cache.spec.ts).
	const comingSoon = wpCli( 'option get woocommerce_coming_soon' ).trim();
	try {
		if ( installedHere ) {
			wpCli( 'theme install storefront' );
		}
		wpCli( 'option update woocommerce_coming_soon no' );
		wpCli( `theme activate ${ classic }` );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shop = await visitor.newPage();
		await shop.goto( product.permalink );
		await expect( shop.locator( '.perfinc-expected' ), `expected line on theme ${ classic }` ).toContainText( 'Expected on' );
		await visitor.close();
	} finally {
		wpCli( `theme activate ${ theme }` );
		wpCli( `option update woocommerce_coming_soon ${ comingSoon }` );
		if ( installedHere ) {
			wpCli( 'theme delete storefront' );
		}
	}

	await admin.visitAdminPage( 'admin.php', 'page=perfinc' );
	const row = page
		.getByRole( 'row' )
		.filter( { has: page.getByRole( 'cell', { name: supplier, exact: true } ) } )
		.filter( { has: page.getByRole( 'cell', { name: 'Open', exact: true } ) } );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	await row.getByRole( 'link', { name: 'Receive' } ).click();
	await page.getByRole( 'button', { name: 'Next' } ).click();
	await page.getByRole( 'button', { name: 'Confirm' } ).click();
	await expect( page.getByText( /Added 3 to stock for Main flow product/ ) ).toBeVisible();

	wpCli( `eval 'do_action( "perfinc_rollover" );'` );
	// The product stays (the store keeps it); the received shipment is the plugin's data for uninstall to remove.
}

/** The main flow. With the plugin inactive, or before it has a screen, there is none of ours to open. */
export async function mainFlow( fixtures: Fixtures, ourScreen = true ): Promise< void > {
	await logIn( fixtures.browser );
	await editPage( fixtures, `Main flow page ${ Date.now() }` );
	if ( ourScreen && OUR_SCREEN ) {
		const response = await fixtures.page.goto( OUR_SCREEN );
		expect( response?.status(), 'our screen loads' ).toBe( 200 );
		await shipmentFlow( fixtures );
	}
}

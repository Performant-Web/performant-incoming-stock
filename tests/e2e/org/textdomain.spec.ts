import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, earlyTextdomainLines, readDebugLog, siteLanguage } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, textdomain (QUALITY §3, #49): in German, our screens and the product page log no
// "translation loading … triggered too early" notice for our domain: we translate nothing before
// `init`. WordPress loads a domain just in time only when a translation file exists, so the spec
// brings a test-only one (tests/e2e/fixtures/performant-incoming-stock-de_DE.l10n.php); our screen's
// heading in German shows it was used. Untranslatable strings are PHPCS's i18n sniffs' job.
const DOMAIN = 'performant-incoming-stock';
const SCREEN = '/wp-admin/admin.php?page=perfinc';
const ADD_FORM = '/wp-admin/admin.php?page=perfinc&action=add';
const PLUGINS = '/wp-admin/plugins.php';
const SHIPMENT_DATE = '2099-06-01';

test.describe( 'Org pain suite: text domain', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		siteLanguage( 'de_DE' );
	} );

	test.afterAll( () => siteLanguage( 'en_US' ) );

	test( 'no early text-domain loading of ours in a non-English locale', async ( { admin, browser, page, requestUtils } ) => {
		// An out-of-stock product with an open shipment: the one product page of ours that loads anything.
		const sku = `PERFINC-TEXTDOMAIN-${ Date.now() }`;
		const product = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'Textdomain spec product', sku, type: 'simple', regular_price: '5', manage_stock: true, stock_quantity: 0, stock_status: 'outofstock' },
		} ) ) as { permalink: string };

		await admin.visitAdminPage( 'admin.php', 'page=perfinc&action=add' );
		await page.locator( '.select2-selection' ).first().click();
		await page.locator( '.select2-search__field' ).fill( sku );
		await page.locator( '.select2-results__option' ).first().click();
		await page.locator( 'input[name="qty[]"]' ).first().fill( '10' );
		await page.locator( '#perfinc-expected' ).fill( SHIPMENT_DATE );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.getByText( 'Shipment saved.' ) ).toBeVisible();

		clearDebugLog();

		await page.goto( SCREEN );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Eingehender Bestand' } ), 'our strings are translated' ).toBeVisible();
		for ( const path of [ ADD_FORM, PLUGINS ] ) {
			await page.goto( path );
		}

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		await ( await visitor.newPage() ).goto( new URL( product.permalink ).pathname );
		await visitor.close();

		const early = earlyTextdomainLines( readDebugLog(), DOMAIN );
		expect( early, 'translations of ours loaded before init' ).toEqual( [] );
	} );
} );

// The filter above must match what core prints, or the spec above passes without protecting anything.
// This needs no browser: it feeds the filter fixed lines, the core notice for our domain included.
test.describe( 'Org pain suite: text domain filter', () => {
	const CORE_NOTICE = `PHP Notice:  Function _load_textdomain_just_in_time was called <strong>incorrectly</strong>. Translation loading for the <code>${ DOMAIN }</code> domain was triggered too early. This is usually an indicator for some code in the plugin or theme running too early. Translations should be loaded at the <code>init</code> action or later.`;

	test( 'matches the core notice for our domain', () => {
		expect( earlyTextdomainLines( CORE_NOTICE, DOMAIN ) ).toEqual( [ CORE_NOTICE ] );
	} );

	test( 'ignores the same notice for another domain', () => {
		const other = CORE_NOTICE.split( DOMAIN ).join( 'some-other-plugin' );
		expect( earlyTextdomainLines( other, DOMAIN ) ).toEqual( [] );
	} );

	test( 'ignores an unrelated notice', () => {
		expect( earlyTextdomainLines( 'PHP Notice:  Undefined variable $x in /var/www/html/wp-content/plugins/other/x.php', DOMAIN ) ).toEqual( [] );
	} );
} );

import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// The shopper's main flow (SPEC §8 F2): a sold-out product with an open shipment says when it is expected.
// Names are unique per worker and repeat; dates are fixed future literals (no real clock, QUALITY §8.1 item 4).
function tagFor(): string {
	return `w${ test.info().workerIndex }r${ test.info().repeatEachIndex }`;
}
let simple: { id: number; permalink: string };
let variable: { id: number; permalink: string };
let theme = '';

const shipmentIds: string[] = [];

function shipment( productId: number, expected: string ): void {
	const id = wpCli( `eval 'echo \\Performant\\IncomingStock\\Shipments::create( "E2E", "${ expected }", array( array( ${ productId }, 5 ) ) );'` );
	shipmentIds.push( id.trim() );
}

test.describe( 'Expected on <date>', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		simple = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Expected simple ${ tagFor() }`, type: 'simple', regular_price: '5', manage_stock: false, stock_status: 'outofstock' },
		} );
		shipment( simple.id, '2099-01-12' );

		variable = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: {
				name: `Expected variable ${ tagFor() }`,
				type: 'variable',
				attributes: [ { name: 'Size', visible: true, variation: true, options: [ 'S', 'M' ] } ],
			},
		} );
		const made = await requestUtils.rest( {
			method: 'POST',
			path: `/wc/v3/products/${ variable.id }/variations`,
			data: { regular_price: '5', stock_status: 'outofstock', attributes: [ { name: 'Size', option: 'S' } ] },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wc/v3/products/${ variable.id }/variations`,
			data: { regular_price: '5', stock_status: 'instock', attributes: [ { name: 'Size', option: 'M' } ] },
		} );
		shipment( made.id, '2099-01-15' );
		theme = wpCli( 'theme list --status=active --field=name' ).trim();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		// Leave nothing behind: the shipments list spec expects its own to come first.
		for ( const id of shipmentIds ) {
			wpCli( `eval '\\Performant\\IncomingStock\\Shipments::delete( ${ Number( id ) } );'` );
		}
		for ( const product of [ simple, variable ] ) {
			if ( product ) {
				await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ product.id }?force=true` } );
			}
		}
		if ( theme ) {
			wpCli( `theme activate ${ theme }` );
		}
	} );

	test( 'a sold-out product page says when it is expected', async ( { page } ) => {
		await page.goto( simple.permalink );
		await expect( page.locator( '.perfinc-expected' ) ).toContainText( 'Expected on' );
	} );

	test( 'a sold-out variation shows the date once chosen', async ( { page } ) => {
		await page.goto( variable.permalink );
		await expect( page.locator( '.perfinc-expected' ) ).toHaveCount( 0 );
		await page.locator( 'select[name="attribute_size"]' ).selectOption( 'S' );
		await expect( page.locator( '.perfinc-expected' ) ).toContainText( 'Expected on' );
	} );

	test( 'the same on a classic theme', async ( { page } ) => {
		const classic = wpCli( 'theme list --field=name' ).split( '\n' ).map( ( s ) => s.trim() ).find( ( name ) => name === 'storefront' )
			?? wpCli( 'theme list --field=name' ).split( '\n' ).map( ( s ) => s.trim() ).find( ( name ) => name && name !== theme );
		test.skip( ! classic, 'the stack has only one theme' );
		wpCli( `theme activate ${ classic }` );
		await page.goto( simple.permalink );
		await expect( page.locator( '.perfinc-expected' ) ).toContainText( 'Expected on' );
	} );
} );

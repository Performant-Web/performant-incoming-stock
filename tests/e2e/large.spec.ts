import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// SPEC §12 (P1, P2 at real sizes), edge case "2,000 shipments": the list loads, pages, sorts and filters.
// Time is judged nightly, not asserted (SPEC §10). The data is deterministic, written in bulk (the form is too slow).
const COUNT = 2000;
const STATUSES = [ 'open', 'open', 'received', 'cancelled' ]; // by n mod 4
const LABELS: Record< string, string > = { open: 'Open', received: 'Received', cancelled: 'Cancelled' };
const ORDER = [ 'cancelled', 'open', 'received' ]; // alphabetical, as Shipments::page() orders status

type Seed = { id: number; expected: string; status: string };
const seeds: Seed[] = [];
for ( let n = 1; n <= COUNT; n++ ) {
	const date = new Date( Date.UTC( 2099, 0, 1 + ( n % 365 ) ) );
	seeds.push( { id: n, expected: date.toISOString().slice( 0, 10 ), status: STATUSES[ n % 4 ] } );
}

function sorted( by: 'expected' | 'status', dir: 1 | -1, list: Seed[] = seeds ): Seed[] {
	return [ ...list ].sort( ( a, b ) => {
		if ( by === 'status' ) {
			const s = ( ORDER.indexOf( a.status ) - ORDER.indexOf( b.status ) ) * dir;
			return s || a.expected.localeCompare( b.expected ) || a.id - b.id;
		}
		return a.expected.localeCompare( b.expected ) * dir || a.id - b.id;
	} );
}

function seedSql(): string {
	// One product id is enough: lines only need a product to point at.
	return 'global $wpdb; $s = \\Performant\\IncomingStock\\Lifecycle::shipments_table(); $l = \\Performant\\IncomingStock\\Lifecycle::lines_table();'
		+ ' $wpdb->query( $wpdb->prepare( "TRUNCATE TABLE %i", $l ) ); $wpdb->query( $wpdb->prepare( "TRUNCATE TABLE %i", $s ) );'
		+ ' $st = array( "open", "open", "received", "cancelled" ); $now = gmdate( "Y-m-d H:i:s" );'
		+ ` foreach ( array_chunk( range( 1, ${ COUNT } ), 500 ) as $chunk ) { $sv = array(); $lv = array(); foreach ( $chunk as $n ) {`
		+ ' $sv[] = $wpdb->prepare( "(%d,%s,%s,%s,%s)", $n, "Supplier " . $n, gmdate( "Y-m-d", strtotime( "2099-01-01 +" . ( $n % 365 ) . " days" ) ), $st[ $n % 4 ], $now );'
		+ ' $lv[] = $wpdb->prepare( "(%d,%d,%d,%d)", $n, 1, 5, 0 ); }'
		+ ' $wpdb->query( $wpdb->prepare( "INSERT INTO %i (id,supplier,expected,status,created) VALUES ", $s ) . implode( ",", $sv ) );'
		+ ' $wpdb->query( $wpdb->prepare( "INSERT INTO %i (shipment_id,product_id,qty,received) VALUES ", $l ) . implode( ",", $lv ) ); }'
		+ ' echo $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $s ) );';
}

function dateText( iso: string ): string {
	return new Date( iso + 'T00:00:00Z' ).toLocaleDateString( 'en-US', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' } );
}

test.describe( '2,000 shipments', () => {
	test.beforeAll( () => {
		expect( wpCli( `eval '${ seedSql() }'` ).trim() ).toBe( String( COUNT ) );
	} );

	test.afterAll( () => {
		wpCli( 'eval \'global $wpdb; $wpdb->query( $wpdb->prepare( "TRUNCATE TABLE %i", \\Performant\\IncomingStock\\Lifecycle::lines_table() ) ); $wpdb->query( $wpdb->prepare( "TRUNCATE TABLE %i", \\Performant\\IncomingStock\\Lifecycle::shipments_table() ) );\'' );
	} );

	const rows = ( page: import( '@playwright/test' ).Page ) => page.locator( 'table.wp-list-table tbody tr' );
	const ids = async ( page: import( '@playwright/test' ).Page ) =>
		( await page.locator( 'table.wp-list-table tbody tr strong a' ).allTextContents() ).map( ( t ) => Number( t.replace( '#', '' ) ) );

	async function visit( admin: any, page: import( '@playwright/test' ).Page, query = '' ) {
		await admin.visitAdminPage( 'admin.php', `page=perfinc${ query }` );
		await expect( rows( page ) ).toHaveCount( 20 );
	}

	test( 'loads 20 rows, counts 2,000 items and reaches the last page', async ( { admin, page } ) => {
		await visit( admin, page );
		await expect( page.locator( '.tablenav.top .displaying-num' ) ).toHaveText( '2,000 items' );
		await visit( admin, page, '&paged=100' );
		await expect( page.locator( '.tablenav.top .current-page' ) ).toHaveValue( '100' );
		await expect( page.locator( '.tablenav.top .total-pages' ) ).toHaveText( '100' );
	} );

	for ( const [ dir, mult ] of [ [ 'asc', 1 ], [ 'desc', -1 ] ] as const ) {
		test( `sorts by Expected ${ dir }, ties by id`, async ( { admin, page } ) => {
			await visit( admin, page, `&orderby=expected&order=${ dir }` );
			const want = sorted( 'expected', mult ).slice( 0, 20 );
			expect( await ids( page ) ).toEqual( want.map( ( s ) => s.id ) );
			await expect( rows( page ).first().locator( 'td.column-expected' ) ).toContainText( dateText( want[ 0 ].expected ) );
		} );

		test( `sorts by Status ${ dir }, grouped in the order Shipments::page() defines`, async ( { admin, page } ) => {
			await visit( admin, page, `&orderby=status&order=${ dir }` );
			const want = sorted( 'status', mult ).slice( 0, 20 );
			expect( await ids( page ) ).toEqual( want.map( ( s ) => s.id ) );
			await expect( rows( page ).first().locator( 'td.column-status' ) ).toHaveText( LABELS[ want[ 0 ].status ] );
		} );
	}

	for ( const [ status, count ] of [ [ 'open', 1000 ], [ 'received', 500 ], [ 'cancelled', 500 ] ] as const ) {
		test( `the ${ status } filter shows ${ count }`, async ( { admin, page } ) => {
			await visit( admin, page, `&status=${ status }` );
			await expect( page.locator( '.tablenav.top .displaying-num' ) ).toHaveText( `${ count.toLocaleString( 'en-US' ) } items` );
			await expect( page.locator( 'table.wp-list-table tbody td.column-status' ).first() ).toHaveText( LABELS[ status ] );
		} );
	}
} );

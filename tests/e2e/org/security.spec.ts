import { request as playwrightRequest, type APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, testsCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [
	'admin_post_perfinc_apply_cost',
	'admin_post_perfinc_cancel',
	'admin_post_perfinc_delete',
	'admin_post_perfinc_keep_data',
	'admin_post_perfinc_receive',
	'admin_post_perfinc_reorder_csv',
	'admin_post_perfinc_save',
];
const FIXTURE = 'wp eval-file wp-content/plugins/performant-incoming-stock/tests/e2e/fixtures/security-state.php';
const SUBSCRIBER = { log: 'perfinc_subscriber', pwd: 'perfinc-subscriber-pass' };

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };
type State = { shipments: number; status: string; lines: number; received: number; costed: number; stock: number; keep: string };
type Ids = { shipment: number; line: number };

function fixture( mode: 'setup' | 'state' | 'cleanup' ): string {
	return testsCli( `${ FIXTURE } ${ mode }` );
}

/** What the actions could change: the shipments, the fixture shipment, its line, the product's stock and the Keep data tick. */
function state(): State {
	return JSON.parse( fixture( 'state' ) ) as State;
}

/** The nonce the user behind `client` gets for `action`, from the probe. */
async function nonceFor( client: APIRequestContext, action: string ): Promise< string > {
	const response = await client.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
	return ( ( await response.json() ) as Probe ).nonce;
}

/** The seven admin-post actions, with the nonce action each one checks and the fields it reads. */
function requests( ids: Ids ): { action: string; nonceAction: string; fields: Record< string, string > }[] {
	const id = String( ids.shipment );
	return [
		{ action: 'perfinc_save', nonceAction: 'perfinc_save', fields: { supplier: 'Intruder', expected: '2099-01-01' } },
		{ action: 'perfinc_apply_cost', nonceAction: `perfinc_apply_cost_${ id }`, fields: { id } },
		{ action: 'perfinc_cancel', nonceAction: `perfinc_cancel_${ id }`, fields: { id } },
		{ action: 'perfinc_delete', nonceAction: `perfinc_delete_${ id }`, fields: { id } },
		{ action: 'perfinc_reorder_csv', nonceAction: 'perfinc_reorder_csv', fields: {} },
		{ action: 'perfinc_keep_data', nonceAction: 'perfinc_keep_data', fields: { perfinc_keep_data: '1' } },
		{
			action: 'perfinc_receive',
			nonceAction: `perfinc_receive_${ id }`,
			fields: { id, [ `n[${ ids.line }]` ]: '10', [ `seen[${ ids.line }]` ]: '0' },
		},
	];
}

test.describe( 'Org pain suite: our entry points', () => {
	let ids: Ids;
	let before: State;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		ids = JSON.parse( fixture( 'setup' ) ) as Ids;
		before = state();
	} );

	test.afterAll( () => {
		fixture( 'cleanup' );
		securityProbe( 'off' );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'refuse an anonymous visitor, a subscriber with their own valid nonce, and the administrator without a valid nonce', async ( { baseURL } ) => {
		const anonymous = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const subscriber = await playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		await subscriber.post( '/wp-login.php', {
			form: SUBSCRIBER,
			headers: { Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
			maxRedirects: 0,
		} );
		const admin = await playwrightRequest.newContext( { baseURL, storageState: process.env.STORAGE_STATE_PATH } );
		expect( await nonceFor( subscriber, 'perfinc_save' ), 'the subscriber is logged in' ).not.toBe( '' );

		for ( const { action, nonceAction, fields } of requests( ids ) ) {
			const post = ( client: APIRequestContext, extra: Record< string, string > ) =>
				client.post( '/wp-admin/admin-post.php', { form: { action, ...fields, ...extra }, maxRedirects: 0 } );

			const refusals = {
				anonymous: await post( anonymous, { _wpnonce: 'a1b2c3d4e5' } ),
				'subscriber with a valid nonce': await post( subscriber, { _wpnonce: await nonceFor( subscriber, nonceAction ) } ),
				'administrator without a nonce': await post( admin, {} ),
				'administrator with a wrong nonce': await post( admin, { _wpnonce: '0000000000' } ),
			};
			for ( const [ who, response ] of Object.entries( refusals ) ) {
				expect( [ 302, 303 ], `${ action }, ${ who }` ).not.toContain( response.status() );
				expect( state(), `${ action }, ${ who }: nothing changed` ).toEqual( before );
			}
			// The same refusals with the capability alone: the user in the middle, who has a valid nonce, is refused by role.
			expect( refusals[ 'subscriber with a valid nonce' ].status(), `${ action }: a subscriber is refused by role` ).toBe( 403 );
			expect( refusals[ 'administrator without a nonce' ].status(), `${ action }: no nonce` ).toBe( 403 );
			expect( refusals[ 'administrator with a wrong nonce' ].status(), `${ action }: wrong nonce` ).toBe( 403 );
		}
		await Promise.all( [ anonymous.dispose(), subscriber.dispose(), admin.dispose() ] );
	} );
} );

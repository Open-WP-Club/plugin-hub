// The REST API (/wp-json/plugin-hub/v1) and the abilities registered with the
// WordPress Abilities API, used by remote dashboards, scripts and AI agents.

const { test, expect, DEMO, control, wp, json, pluginVersion, pluginStatus } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

/**
 * A REST client for the logged-in admin (cookie + nonce).
 *
 * @param {import('@playwright/test').APIRequestContext} request
 */
async function restClient( request ) {
	const nonce = ( await ( await request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text() ).trim();
	expect( nonce ).toMatch( /^[a-f0-9]{10}$/ );
	const headers = { 'X-WP-Nonce': nonce };

	return {
		get: ( route ) => request.get( '/wp-json' + route, { headers } ),
		post: ( route, data = {} ) => request.post( '/wp-json' + route, { headers, data } ),
		del: ( route ) => request.delete( '/wp-json' + route, { headers } ),
	};
}

test.describe( 'REST API', () => {
	test.setTimeout( 120_000 );

	test( 'needs authentication', async ( { playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL } );
		const response = await anonymous.get( '/wp-json/plugin-hub/v1/plugins' );
		expect( response.status() ).toBe( 401 );
		await anonymous.dispose();
	} );

	test( 'lists, installs, activates, updates, pins and rolls back', async ( { request } ) => {
		await control( request, 'reset' );
		const rest = await restClient( request );

		let response = await rest.get( '/plugin-hub/v1/plugins' );
		expect( response.status() ).toBe( 200 );
		const list = await response.json();
		expect( list.map( ( plugin ) => plugin.repo ) ).toContain( DEMO );
		expect( list.find( ( plugin ) => plugin.repo === DEMO ) ).toMatchObject( { installed: false, version: null, latest: '1.0.0', withdrawn: false, abandoned: false } );

		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/install` );
		expect( response.status() ).toBe( 200 );
		expect( await response.json() ).toMatchObject( { installed: true, version: '1.0.0', active: false } );

		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/activate` );
		expect( await response.json() ).toMatchObject( { active: true } );

		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/update` );
		expect( response.status(), 'nothing to update yet' ).toBe( 409 );
		expect( ( await response.json() ).code ).toBe( 'plugin_hub_current' );

		await control( request, 'state', { demo_version: '1.1.0' } );
		response = await rest.get( `/plugin-hub/v1/plugins/${ DEMO }` );
		expect( await response.json() ).toMatchObject( { version: '1.0.0', latest: '1.1.0', update_available: true, update_allowed: true } );

		response = await rest.get( `/plugin-hub/v1/plugins/${ DEMO }/diff` );
		expect( await response.json() ).toMatchObject( { from: '1.0.0', to: '1.1.0', added: [ 'includes/feature.php' ], verified: true } );

		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/pin`, { pin: '1.0.0' } );
		expect( await response.json() ).toMatchObject( { pin: '1.0.0', update_allowed: false, update_blocked_reason: 'Update to 1.1.0 is blocked by the pin 1.0.0.' } );
		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/update` );
		expect( response.status() ).toBe( 409 );
		expect( ( await response.json() ).message ).toBe( 'Update to 1.1.0 is blocked by the pin 1.0.0.' );

		await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/pin`, { pin: '' } );
		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/update` );
		expect( response.status() ).toBe( 200 );
		expect( await response.json() ).toMatchObject( { version: '1.1.0', active: true, update_available: false } );
		expect( pluginStatus() ).toBe( 'active' );

		response = await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/rollback`, { version: '1.0.0' } );
		expect( await response.json() ).toMatchObject( { version: '1.0.0' } );
		expect( pluginVersion() ).toBe( '1.0.0' );

		const log = json( wp( 'option', 'get', 'plugin_hub_activity_log', '--format=json' ) ).map( ( entry ) => entry.action );
		expect( log.slice( -3 ), 'the activity log is kept in order' ).toEqual( [ 'pin', 'update', 'rollback' ] );
	} );

	test( 'reports unknown plugins and invalid input', async ( { request } ) => {
		const rest = await restClient( request );

		expect( ( await rest.get( '/plugin-hub/v1/plugins/no-such-plugin' ) ).status() ).toBe( 404 );
		expect( ( await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/rollback` ) ).status(), 'version is required' ).toBe( 400 );
		expect( ( await rest.post( `/plugin-hub/v1/plugins/${ DEMO }/pin`, { pin: 'not a pin' } ) ).status() ).toBe( 400 );
	} );
} );

test.describe( 'Abilities API', () => {
	test.setTimeout( 120_000 );

	test( 'the abilities are listed and run with the same checks', async ( { request } ) => {
		await control( request, 'reset' );
		const rest = await restClient( request );

		const response = await rest.get( '/wp-abilities/v1/abilities?category=plugin-hub&per_page=50' );
		expect( response.status() ).toBe( 200 );
		const abilities = await response.json();
		expect( abilities.map( ( ability ) => ability.name ).sort() ).toEqual( [
			'plugin-hub/compare-release',
			'plugin-hub/get-plugin',
			'plugin-hub/install-plugin',
			'plugin-hub/list-plugins',
			'plugin-hub/rollback-plugin',
			'plugin-hub/update-plugin',
		] );
		expect( abilities.find( ( ability ) => ability.name === 'plugin-hub/list-plugins' ).meta.annotations ).toMatchObject( { readonly: true } );

		// Read-only abilities run with GET, others with POST.
		const listed = await rest.get( '/wp-abilities/v1/abilities/plugin-hub/list-plugins/run' );
		expect( listed.status() ).toBe( 200 );
		expect( ( await listed.json() ).map( ( plugin ) => plugin.repo ) ).toContain( DEMO );

		const installed = await rest.post( '/wp-abilities/v1/abilities/plugin-hub/install-plugin/run', { input: { repo: DEMO } } );
		expect( installed.status() ).toBe( 200 );
		expect( await installed.json() ).toMatchObject( { repo: DEMO, installed: true, version: '1.0.0' } );
		expect( pluginVersion() ).toBe( '1.0.0' );

		// Destructive, idempotent abilities (rollback) run with DELETE.
		const query = ( input ) => '?' + new URLSearchParams( Object.fromEntries( Object.entries( input ).map( ( [ key, value ] ) => [ `input[${ key }]`, value ] ) ) );
		expect( ( await rest.post( '/wp-abilities/v1/abilities/plugin-hub/rollback-plugin/run', { input: { repo: DEMO, version: '1.0.0' } } ) ).status() ).toBe( 405 );
		const invalid = await rest.del( '/wp-abilities/v1/abilities/plugin-hub/rollback-plugin/run' + query( { repo: DEMO } ) );
		expect( invalid.status(), 'the input schema requires a version' ).toBe( 400 );
		const current = await rest.del( '/wp-abilities/v1/abilities/plugin-hub/rollback-plugin/run' + query( { repo: DEMO, version: '1.0.0' } ) );
		expect( current.status() ).toBe( 409 );
		expect( ( await current.json() ).message ).toBe( 'The selected version is already installed.' );

		const missing = await rest.get( '/wp-abilities/v1/abilities/plugin-hub/get-plugin/run' + query( { repo: 'no-such-plugin' } ) );
		expect( missing.status() ).toBe( 404 );
	} );
} );

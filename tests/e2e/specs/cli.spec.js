// The `wp plugin-hub` WP-CLI commands, run inside the wp-env CLI container.

const { test, expect, DEMO, control, wp, json } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

test.describe( 'WP-CLI', () => {
	test.setTimeout( 180_000 );

	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test( 'list shows the catalog', () => {
		const rows = json( wp( 'plugin-hub', 'list', '--format=json' ) );
		const demo = rows.find( ( row ) => row.name === DEMO );
		expect( demo ).toBeTruthy();
		expect( demo.status ).toBe( 'not installed' );
		expect( demo.latest ).toBe( '1.0.0' );
	} );

	test( 'install and update a plugin from the command line', async ( { request } ) => {
		wp( 'plugin-hub', 'install', DEMO );
		expect( wp( 'plugin', 'get', DEMO, '--field=version' ) ).toContain( '1.0.0' );
		wp( 'plugin-hub', 'activate', DEMO );

		await control( request, 'state', { demo_version: '1.1.0' } );
		wp( 'plugin-hub', 'update', DEMO );
		expect( wp( 'plugin', 'get', DEMO, '--field=version' ) ).toContain( '1.1.0' );
		expect( wp( 'plugin', 'get', DEMO, '--field=status' ), 'still active after the update' ).toContain( 'active' );
		expect( wp( 'plugin', 'get', DEMO, '--field=status' ) ).not.toContain( 'inactive' );
	} );

	test( 'settings can be changed and read back', () => {
		wp( 'plugin-hub', 'settings', 'set', 'backup_keep', '7' );
		expect( wp( 'plugin-hub', 'settings', 'get', 'backup_keep' ) ).toContain( '7' );
	} );

	test( 'list reports the installed version and update state', () => {
		const demo = json( wp( 'plugin-hub', 'list', '--format=json' ) ).find( ( row ) => row.name === DEMO );
		expect( demo.version ).toBe( '1.1.0' );
		expect( demo.update ).toBe( 'none' );
	} );
} );

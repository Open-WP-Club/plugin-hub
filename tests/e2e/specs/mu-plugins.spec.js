// MU plugins: install from the catalog, update when the file changes on
// GitHub, and roll back to the replaced file.

const { test, expect, MU_FILE, control, openHub, clickAndWaitForReload } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

const muRow = ( page ) => page.locator( '.plugin-hub-table tbody tr', { has: page.locator( `input[value="${ MU_FILE }"], [data-file="${ MU_FILE }"]` ) } ).or( page.locator( '.plugin-hub-table tbody tr', { hasText: MU_FILE } ) ).first();

test.describe( 'MU plugins', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test( 'the catalog file is offered under Available', async ( { page } ) => {
		await openHub( page, { filter: 'mu', mu_view: 'available' } );
		await expect( muRow( page ) ).toBeVisible();
		await expect( muRow( page ).locator( `.mu-install-now[data-file="${ MU_FILE }"]` ) ).toBeVisible();
		// Name, version and description come from the repository README table.
		await expect( muRow( page ) ).toContainText( 'Hub E2E MU' );
		await expect( muRow( page ).locator( 'td.column-version' ) ).toContainText( '1.0.0' );
		await expect( muRow( page ).locator( 'td.column-version' ) ).toContainText( 'WP 6.5+ · PHP 8.2+' );
		await expect( muRow( page ) ).toContainText( 'Fixture MU plugin for the end-to-end tests.' );
	} );

	test( 'installing writes the file and lists it as installed', async ( { page } ) => {
		await openHub( page, { filter: 'mu', mu_view: 'available' } );
		await clickAndWaitForReload( page, muRow( page ).locator( '.mu-install-now' ) );

		await openHub( page, { filter: 'mu' } );
		await expect( muRow( page ) ).toContainText( '1.0.0' );
		await expect( muRow( page ) ).toContainText( 'Up to date' );

		// WordPress itself loads it as a must-use plugin.
		await page.goto( '/wp-admin/plugins.php?plugin_status=mustuse' );
		await expect( page.locator( 'body' ) ).toContainText( 'Hub E2E MU' );
	} );

	test( 'a changed file on GitHub is offered and installed as an update', async ( { page, request } ) => {
		await control( request, 'state', { mu_version: '1.1.0' } );
		await openHub( page, { filter: 'mu' } );

		await expect( page.locator( '#mu-update-all' ) ).toBeVisible();
		await clickAndWaitForReload( page, muRow( page ).locator( '.mu-update-now' ) );
		await expect( muRow( page ) ).toContainText( '1.1.0' );
	} );

	test( 'rolling back restores the replaced file', async ( { page } ) => {
		await openHub( page, { filter: 'mu' } );
		await clickAndWaitForReload( page, muRow( page ).locator( '.mu-rollback-now' ) );
		await expect( muRow( page ) ).toContainText( '1.0.0' );
		await expect( muRow( page ).locator( '.mu-rollback-now' ) ).toHaveCount( 0 );
	} );

	test( 'MU actions are in the activity log', async ( { page } ) => {
		await openHub( page, { filter: 'activity' } );
		const log = page.locator( '.plugin-hub-table' );
		await expect( log ).toContainText( MU_FILE );
	} );
} );

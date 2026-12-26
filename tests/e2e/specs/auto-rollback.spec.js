// A release that breaks the site is rolled back automatically, remembered as
// failed, and can be restored from a backup by hand.

const { test, expect, DEMO, control, openHub, pluginRow, clickAndWaitForReload } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

test.describe( 'automatic rollback after a failed health check', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test.afterAll( async ( { request } ) => {
		await control( request, 'state', { health: 'ok' } );
	} );

	test( 'install and activate 1.0.0', async ( { page } ) => {
		await openHub( page );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.install-now' ) );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.activate-now' ) );
		await expect( pluginRow( page ) ).toContainText( 'Active' );
	} );

	test( 'an update that fails the health check is reverted', async ( { page, request } ) => {
		await control( request, 'state', { demo_version: '1.1.0', health: 'fail' } );
		await openHub( page );

		await pluginRow( page ).locator( '.update-now' ).click();
		const reply = page.waitForResponse( ( r ) => r.url().includes( 'admin-ajax.php' ) && r.request().postData()?.includes( 'update_github_plugin' ) );
		await page.locator( '#plugin-hub-modal' ).getByRole( 'button', { name: 'Update to 1.1.0' } ).click();

		const json = await ( await reply ).json();
		expect( json.success ).toBe( false );
		expect( json.data ).toContain( 'version 1.0.0 was restored automatically' );
		await expect( page.locator( '#plugin-hub-messages' ) ).toContainText( 'restored automatically' );

		await openHub( page );
		await expect( pluginRow( page ) ).toContainText( 'Version 1.0.0' );
		// The failed release is not offered again.
		await expect( pluginRow( page ).locator( '.update-now' ) ).toHaveCount( 0 );
		await expect( pluginRow( page ) ).toContainText( 'failed its health check earlier' );
	} );

	test( 'the rollback is logged', async ( { page } ) => {
		await openHub( page, { filter: 'activity' } );
		await expect( page.locator( '.plugin-hub-table' ) ).toContainText( /rollback/i );
	} );

	test( 'a backup can be restored from the Backups tab', async ( { page } ) => {
		await openHub( page, { filter: 'backups' } );
		const backup = page.locator( '.plugin-hub-table tbody tr', { hasText: DEMO } ).first();
		await expect( backup ).toBeVisible();
		await clickAndWaitForReload( page, backup.locator( '.restore-backup-now' ) );

		await openHub( page );
		await expect( pluginRow( page ) ).toContainText( 'Version 1.0.0' );
	} );
} );

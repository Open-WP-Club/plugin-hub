// Install → activate → update (with changelog) → roll back → pin →
// deactivate → delete, through the real admin screen and WordPress upgrader.

const { test, expect, DEMO, control, openHub, pluginRow, clickAndWaitForReload } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

test.describe( 'catalog plugin lifecycle', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test( 'the catalog lists plugins and hides non-plugin products', async ( { page } ) => {
		await openHub( page );

		const row = pluginRow( page );
		await expect( row ).toContainText( 'Hub E2E Demo' );
		await expect( row ).toContainText( 'Not installed' );
		await expect( row ).toContainText( 'Latest version is 1.0.0' );
		await expect( page.locator( 'tr[data-repo="not-a-plugin"]' ) ).toHaveCount( 0 );
	} );

	test( 'installs a plugin from its GitHub release', async ( { page } ) => {
		await openHub( page );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.install-now' ) );

		const row = pluginRow( page );
		await expect( row ).toContainText( 'Inactive' );
		await expect( row ).toContainText( 'Version 1.0.0' );
		await expect( row.locator( '.activate-now' ) ).toBeVisible();
	} );

	test( 'activates the plugin and WordPress sees it as active', async ( { page } ) => {
		await openHub( page );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.activate-now' ) );
		await expect( pluginRow( page ) ).toContainText( 'Active' );

		await page.goto( '/wp-admin/plugins.php' );
		await expect( page.locator( `tr[data-slug="${ DEMO }"]` ) ).toHaveClass( /\bactive\b/ );
	} );

	test( 'a new catalog version shows up as an update with a menu badge', async ( { page, request } ) => {
		await control( request, 'state', { demo_version: '1.1.0' } );
		await openHub( page );

		const row = pluginRow( page );
		await expect( row ).toHaveClass( /\bupdate\b/ );
		await expect( row ).toContainText( 'Update available (1.1.0)' );

		// The menu badge is computed from the update_plugins transient, which
		// WordPress fills on the core Updates screen.
		await page.goto( '/wp-admin/update-core.php?force-check=1' );
		await openHub( page );
		await expect( page.locator( '#adminmenu .update-plugins .plugin-count' ).first() ).toBeVisible();
	} );

	test( 'the update modal shows the changelog and installs the new version', async ( { page } ) => {
		await openHub( page, { filter: 'update' } );

		await pluginRow( page ).locator( '.update-now' ).click();
		const modal = page.locator( '#plugin-hub-modal' );
		await expect( modal ).toBeVisible();
		await expect( modal.locator( '#plugin-hub-modal-content' ) ).toContainText( 'Version 1.1.0' );
		await expect( modal.locator( '#plugin-hub-modal-content h5' ).first() ).toHaveText( "What's new in 1.1.0" );
		await expect( modal.locator( '#plugin-hub-modal-content li strong' ).first() ).toHaveText( 'Faster' );

		await clickAndWaitForReload( page, modal.getByRole( 'button', { name: 'Update to 1.1.0' } ) );
		// Up to date now, so it left the "update" view.
		await expect( pluginRow( page ) ).toHaveCount( 0 );

		await openHub( page );
		await expect( pluginRow( page ) ).toContainText( 'Version 1.1.0' );
		await expect( pluginRow( page ) ).not.toHaveClass( /\bupdate\b/ );
		// WordPress' upgrader deactivates the plugin; Plugin Hub must turn it back on.
		await expect( pluginRow( page ) ).toHaveClass( /\bactive\b/ );
	} );

	test( 'the update left a backup of the previous version', async ( { page } ) => {
		await openHub( page, { filter: 'backups' } );
		await expect( page.locator( '.plugin-hub-table' ) ).toContainText( DEMO );
		await expect( page.locator( '.plugin-hub-table' ) ).toContainText( '1.0.0' );
	} );

	test( 'rolls back to an older release from the Versions list', async ( { page } ) => {
		await openHub( page );
		const row = pluginRow( page );

		await row.locator( '.rollback-toggle' ).click();
		const older = row.locator( '.rollback-version-item[data-version="1.0.0"]' );
		await expect( older ).toBeVisible();
		await expect( row.locator( '.rollback-current' ) ).toContainText( '1.1.0' );

		await clickAndWaitForReload( page, older );
		await expect( pluginRow( page ) ).toContainText( 'Version 1.0.0' );
		await expect( pluginRow( page ) ).toHaveClass( /\bactive\b/ );
	} );

	test( 'a pin holds the plugin at its version', async ( { page } ) => {
		await openHub( page );
		const row = pluginRow( page );

		await row.locator( '.pin-toggle' ).click();
		const panel = row.locator( '.plugin-hub-pin-panel' );
		await panel.locator( 'select' ).selectOption( '1.0.0' );
		await clickAndWaitForReload( page, panel.getByRole( 'button', { name: 'Save' } ) );

		await expect( pluginRow( page ) ).toContainText( 'Pinned: 1.0.0' );
		await expect( pluginRow( page ) ).toContainText( 'blocked by the pin' );
		await expect( pluginRow( page ).locator( '.update-now' ) ).toHaveCount( 0 );

		await openHub( page, { filter: 'pinned' } );
		await expect( pluginRow( page ) ).toBeVisible();
	} );

	test( 'the auto-update toggle is saved', async ( { page } ) => {
		await openHub( page );
		const toggle = pluginRow( page ).locator( '.autoupdate-toggle' );
		const saved = page.waitForResponse( ( r ) => r.url().includes( 'admin-ajax.php' ) && r.request().postData()?.includes( 'save_autoupdate_setting' ) );
		await toggle.check();
		expect( ( await ( await saved ).json() ).success ).toBe( true );

		await openHub( page );
		await expect( pluginRow( page ).locator( '.autoupdate-toggle' ) ).toBeChecked();
	} );

	test( 'deactivates and deletes the plugin', async ( { page } ) => {
		await openHub( page );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.deactivate-now' ) );
		await expect( pluginRow( page ) ).toContainText( 'Inactive' );

		await clickAndWaitForReload( page, pluginRow( page ).locator( '.delete-now' ) );
		await expect( pluginRow( page ) ).toContainText( 'Not installed' );
	} );

	test( 'every action was written to the activity log', async ( { page } ) => {
		await openHub( page, { filter: 'activity' } );
		const log = page.locator( '.plugin-hub-table' );
		for ( const label of [ 'Install', 'Activate', 'Update', 'Rollback', 'Pin', 'Deactivate', 'Delete' ] ) {
			await expect( log, `activity log entry "${ label }"` ).toContainText( new RegExp( label, 'i' ) );
		}
	} );
} );

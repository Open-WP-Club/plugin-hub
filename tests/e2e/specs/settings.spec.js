// Settings form, GitHub token, configuration export/import and the activity
// log CSV export.

const fs = require( 'node:fs' );
const { test, expect, DEMO, control, openHub, pluginRow, clickAndWaitForReload } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

test.describe( 'settings and configuration', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test( 'settings are saved and shown again after a reload', async ( { page } ) => {
		await openHub( page, { filter: 'settings' } );

		await page.locator( '#ph-notify-emails' ).fill( 'ops@example.test' );
		await page.locator( '#ph-delay' ).fill( '3' );
		await page.locator( '#ph-backup-keep' ).fill( '5' );
		await page.locator( '#plugin-hub-save-settings' ).click();
		await expect( page.locator( '#plugin-hub-settings-status, #plugin-hub-messages' ).first() ).toContainText( 'Settings saved.' );

		await openHub( page, { filter: 'settings' } );
		await expect( page.locator( '#ph-notify-emails' ) ).toHaveValue( 'ops@example.test' );
		await expect( page.locator( '#ph-delay' ) ).toHaveValue( '3' );
		await expect( page.locator( '#ph-backup-keep' ) ).toHaveValue( '5' );
	} );

	test( 'out-of-range numbers are clamped', async ( { page } ) => {
		await openHub( page, { filter: 'settings' } );
		await page.locator( '#ph-backup-keep' ).evaluate( ( input ) => {
			input.removeAttribute( 'max' );
			input.value = '999';
		} );
		await page.locator( '#plugin-hub-save-settings' ).click();
		await expect( page.locator( '#plugin-hub-settings-status, #plugin-hub-messages' ).first() ).toContainText( 'Settings saved.' );

		await openHub( page, { filter: 'settings' } );
		await expect( page.locator( '#ph-backup-keep' ) ).toHaveValue( '20' );
	} );

	test( 'a GitHub token can be saved and removed', async ( { page } ) => {
		await openHub( page );

		await page.locator( '#github-token' ).fill( 'ghp_e2eFixtureToken' );
		await page.locator( '#save-github-token' ).click();
		await expect( page.locator( '#token-status' ) ).toContainText( 'Token saved successfully.' );
		await expect( page.locator( '#github-token' ) ).toHaveValue( '' );
		// The saved state shows without a reload.
		await expect( page.locator( '#remove-github-token' ) ).toBeVisible();
		await expect( page.locator( '.plugin-hub-connection' ) ).toHaveText( 'Connected' );

		await openHub( page );
		await expect( page.locator( '#remove-github-token' ) ).toBeVisible();
		// The stored token is never printed back into the page.
		await expect( page.locator( 'body' ) ).not.toContainText( 'ghp_e2eFixtureToken' );

		const removed = page.waitForEvent( 'load' );
		await page.locator( '#remove-github-token' ).click();
		await removed;
		await expect( page.locator( '#remove-github-token' ) ).toBeHidden();
		await expect( page.locator( '.plugin-hub-connection' ) ).toHaveText( 'Public API' );
	} );

	test( 'the configuration export contains the installed plugins, pins and settings', async ( { page } ) => {
		await openHub( page );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.install-now' ) );

		await openHub( page, { filter: 'settings' } );
		const download = page.waitForEvent( 'download' );
		await page.locator( 'a[href*="plugin_hub_export_config"]' ).click();
		const file = await ( await download ).path();
		const config = JSON.parse( fs.readFileSync( file, 'utf8' ) );

		expect( JSON.stringify( config ) ).toContain( DEMO );
		expect( JSON.stringify( config ) ).toContain( 'ops@example.test' );
	} );

	test( 'importing a configuration applies it and reports missing plugins', async ( { page, request } ) => {
		// Export the current configuration, then reset the site and import it back.
		await openHub( page, { filter: 'settings' } );
		const download = page.waitForEvent( 'download' );
		await page.locator( 'a[href*="plugin_hub_export_config"]' ).click();
		const file = await ( await download ).path();

		await control( request, 'reset' );
		await openHub( page, { filter: 'settings' } );
		await expect( page.locator( '#ph-notify-emails' ) ).toHaveValue( '' );

		await page.locator( '#plugin-hub-import-file' ).setInputFiles( file );
		await page.locator( '#plugin-hub-import' ).click();
		const result = page.locator( '#plugin-hub-import-result' );
		await expect( result ).toContainText( 'Some plugins from this file are not installed yet.' );
		await expect( result.getByRole( 'button', { name: 'Install missing' } ) ).toBeVisible();

		await openHub( page, { filter: 'settings' } );
		await expect( page.locator( '#ph-notify-emails' ) ).toHaveValue( 'ops@example.test' );
	} );

	test( 'an invalid configuration file is rejected', async ( { page } ) => {
		await openHub( page, { filter: 'settings' } );
		await page.locator( '#plugin-hub-import-file' ).setInputFiles( {
			name: 'broken.json',
			mimeType: 'application/json',
			buffer: Buffer.from( '{"not":"a plugin hub file"}' ),
		} );
		await page.locator( '#plugin-hub-import' ).click();
		await expect( page.locator( '#plugin-hub-import-result, #plugin-hub-messages' ).first() ).toBeVisible();
		await expect( page.locator( '#plugin-hub-import-result, #plugin-hub-messages' ).first() ).not.toContainText( 'Configuration imported.' );
	} );

	test( 'the activity log can be exported as CSV', async ( { page } ) => {
		await openHub( page, { filter: 'activity' } );
		const download = page.waitForEvent( 'download' );
		await page.getByRole( 'link', { name: 'Export as CSV' } ).click();
		const csv = fs.readFileSync( await ( await download ).path(), 'utf8' );
		expect( csv.split( '\n' )[ 0 ] ).toBe( 'time,action,plugin,version,user' );
		expect( csv ).toContain( 'import' );
	} );

	test( 'the activity log can be cleared', async ( { page } ) => {
		await openHub( page, { filter: 'activity' } );
		const cleared = page.waitForEvent( 'load' );
		await page.locator( '#clear-activity-log' ).click();
		await cleared;
		await expect( page.locator( '.plugin-hub-table tbody tr.no-items' ) ).toBeVisible();
	} );
} );

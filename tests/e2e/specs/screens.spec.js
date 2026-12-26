// Every Plugin Hub screen renders without PHP errors, and the menu, plugin
// details modal and dashboard widget are wired up.

const { test, expect, DEMO, BETA, control, openHub, expectNoPhpErrors, pluginRow } = require( '../utils' );

test.describe( 'admin screens', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test( 'the Plugin Hub entry is in the Plugins menu', async ( { page } ) => {
		await page.goto( '/wp-admin/plugins.php' );
		await page.locator( '#menu-plugins a[href$="page=plugin-hub"]' ).click();
		await expect( page ).toHaveURL( /page=plugin-hub/ );
		await expectNoPhpErrors( page );
	} );

	for ( const filter of [ 'all', 'active', 'inactive', 'installed', 'available', 'update', 'beta', 'pinned', 'mu', 'backups', 'activity', 'settings' ] ) {
		test( `the "${ filter }" view renders`, async ( { page } ) => {
			await openHub( page, { filter } );
			await expect( page.locator( '.nav-tab-active' ) ).toBeVisible();
		} );
	}

	test( 'an unknown view falls back to all plugins', async ( { page } ) => {
		await openHub( page, { filter: '<script>' } );
		await expect( pluginRow( page ) ).toBeVisible();
	} );

	test( 'the list search finds a plugin', async ( { page } ) => {
		await openHub( page, { s: 'Demo' } );
		await expect( pluginRow( page ) ).toBeVisible();
	} );

	test( 'beta plugins are hidden until the beta option is enabled', async ( { page } ) => {
		await openHub( page );
		await expect( pluginRow( page, BETA ) ).toHaveCount( 0 );

		const reloaded = page.waitForEvent( 'load' );
		await page.locator( '#show-beta-plugins' ).check();
		await reloaded;

		await expect( pluginRow( page, BETA ) ).toBeVisible();
		await expect( pluginRow( page, BETA ) ).toContainText( 'Beta' );
		await expect( pluginRow( page, BETA ) ).toContainText( 'Latest version is 0.3.0' );

		await page.locator( '#show-beta-plugins' ).uncheck();
	} );

	test( 'refreshing the plugin list shows a notice', async ( { page } ) => {
		await openHub( page );
		await page.locator( 'a[href*="action=refresh_cache"]' ).first().click();
		await expect( page ).toHaveURL( /cache_refreshed=1/ );
		await expect( page.locator( '.notice, .updated' ).filter( { hasText: 'Plugin list refreshed successfully.' } ) ).toBeVisible();
		await expectNoPhpErrors( page );
	} );

	test( 'the plugin details modal is served from the catalog', async ( { page } ) => {
		await page.goto( `/wp-admin/plugin-install.php?tab=plugin-information&plugin=${ DEMO }&section=changelog` );
		await expectNoPhpErrors( page );
		await expect( page.locator( 'body' ) ).toContainText( 'Hub E2E Demo' );
		// Release notes are Markdown on GitHub and are rendered, not shown raw.
		const notes = page.locator( '#section-changelog' );
		await expect( notes.locator( 'h5' ).first() ).toHaveText( "What's new in 1.0.0" );
		await expect( notes.locator( 'li strong' ).first() ).toHaveText( 'Faster' );
		await expect( notes.locator( 'code' ).first() ).toHaveText( 'wp_cache' );
		await expect( notes.locator( 'a[href="https://example.org/docs"]' ).first() ).toHaveText( 'the docs' );
		await expect( notes ).not.toContainText( '**' );
	} );

	test( 'the dashboard widget renders', async ( { page } ) => {
		await page.goto( '/wp-admin/index.php' );
		await expectNoPhpErrors( page );
		const widget = page.locator( '#plugin_hub_dashboard' );
		await expect( widget ).toContainText( 'Open WP Club plugin' );
		// The widget is a summary only; Plugin Hub is one click away in the menu.
		await expect( widget.getByRole( 'link', { name: 'Open Plugin Hub' } ) ).toHaveCount( 0 );
	} );
} );

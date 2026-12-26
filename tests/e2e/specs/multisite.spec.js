// Plugin Hub on a WordPress network: the network admin screen, network
// activation that survives updates and rollbacks, shared MU plugins, the
// guard against core background updates, and a sub-site's admin.
//
// Runs with playwright.multisite.config.js (npm run test:e2e:multisite).

const { test, expect, DEMO, MU_FILE, control, pluginRow, clickAndWaitForReload, expectNoPhpErrors, wp, json, pluginVersion, pluginStatus } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

/**
 * Open a Plugin Hub screen in the network admin.
 *
 * @param {import('@playwright/test').Page} page
 * @param {Object} [query] Query arguments.
 */
async function openNetworkHub( page, query = {} ) {
	const params = new URLSearchParams( { page: 'plugin-hub', ...query } );
	await page.goto( '/wp-admin/network/plugins.php?' + params.toString() );
	await expect( page.locator( '.plugin-hub-wrap' ) ).toBeVisible();
	await expectNoPhpErrors( page );
}

test.describe( 'multisite network', () => {
	test.setTimeout( 120_000 );

	test.beforeAll( async ( { request } ) => {
		// A network runs Plugin Hub network-wide (wp-env activates on the main site only).
		wp( 'plugin', 'activate', 'plugin-hub', 'plugin-hub-e2e-mocks', '--network' );
		await control( request, 'reset' );
		const sites = json( wp( 'site', 'list', '--fields=url', '--format=json' ) );
		if ( ! sites.some( ( site ) => site.url.includes( '/sub/' ) ) ) {
			wp( 'site', 'create', '--slug=sub', '--title=Sub site' );
		}
		const users = json( wp( 'user', 'list', '--network', '--fields=user_login', '--format=json' ) );
		if ( ! users.some( ( user ) => user.user_login === 'subadmin' ) ) {
			const subUrl = json( wp( 'site', 'list', '--fields=url', '--format=json' ) ).find( ( site ) => site.url.includes( '/sub/' ) ).url;
			wp( 'user', 'create', 'subadmin', 'subadmin@example.test', '--role=administrator', '--user_pass=password', `--url=${ subUrl }` );
		}
	} );

	test( 'Plugin Hub is in the network Plugins menu and every view renders', async ( { page } ) => {
		await page.goto( '/wp-admin/network/plugins.php' );
		await page.locator( '#menu-plugins a[href$="page=plugin-hub"]' ).click();
		await expect( page ).toHaveURL( /network\/plugins\.php\?page=plugin-hub/ );

		for ( const filter of [ 'all', 'update', 'mu', 'backups', 'activity', 'settings' ] ) {
			await openNetworkHub( page, { filter } );
		}
	} );

	test( 'a plugin installed and network-activated stays network-active through update and rollback', async ( { page, request } ) => {
		await openNetworkHub( page );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.install-now' ) );
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.network-activate-now' ) );
		expect( pluginStatus() ).toBe( 'active-network' );

		await control( request, 'state', { demo_version: '1.1.0' } );
		await openNetworkHub( page, { filter: 'update' } );
		await pluginRow( page ).locator( '.update-now' ).click();
		await clickAndWaitForReload( page, page.locator( '#plugin-hub-modal' ).getByRole( 'button', { name: 'Update to 1.1.0' } ) );
		expect( pluginVersion() ).toBe( '1.1.0' );
		expect( pluginStatus(), 'still network-active after the update' ).toBe( 'active-network' );

		await openNetworkHub( page );
		await pluginRow( page ).locator( '.rollback-toggle' ).click();
		await clickAndWaitForReload( page, pluginRow( page ).locator( '.rollback-version-item[data-version="1.0.0"]' ) );
		expect( pluginVersion() ).toBe( '1.0.0' );
		expect( pluginStatus(), 'still network-active after the rollback' ).toBe( 'active-network' );
	} );

	test( "WordPress' background updater leaves the network's catalog plugins alone", async ( { request } ) => {
		await control( request, 'state', { demo_version: '1.1.0' } );
		wp( 'eval', `update_site_option( "auto_update_plugins", array( "${ DEMO }/${ DEMO }.php" ) );` );
		wp( 'eval', [
			'require_once ABSPATH . "wp-admin/includes/admin.php";',
			'require_once ABSPATH . "wp-admin/includes/class-wp-upgrader.php";',
			'delete_option( "auto_updater.lock" );',
			'delete_site_transient( "update_plugins" );',
			'wp_update_plugins();',
			'( new WP_Automatic_Updater() )->run();',
		].join( ' ' ) );

		expect( pluginVersion() ).toBe( '1.0.0' );
		expect( pluginStatus() ).toBe( 'active-network' );
	} );

	test( 'MU plugins are installed from the network admin for every site', async ( { page } ) => {
		await openNetworkHub( page, { filter: 'mu', mu_view: 'available' } );
		await expect( page.locator( '.plugin-hub-wrap' ) ).toContainText( 'This is a multisite network' );
		await clickAndWaitForReload( page, page.locator( `.mu-install-now[data-file="${ MU_FILE }"]` ) );

		const mu = json( wp( 'plugin', 'list', '--status=must-use', '--fields=name', '--format=json' ) );
		expect( mu.some( ( row ) => row.name === MU_FILE.replace( /\.php$/, '' ) ) ).toBe( true );
	} );

	test( "a sub-site's admin shows Plugin Hub without errors", async ( { page } ) => {
		await page.goto( '/sub/wp-admin/plugins.php?page=plugin-hub' );
		await expectNoPhpErrors( page );
		await expect( page.locator( '.plugin-hub-wrap' ) ).toBeVisible();
		await expect( pluginRow( page ) ).toContainText( 'Hub E2E Demo' );
	} );

	test( "a sub-site's own administrator cannot change network plugins", async ( { browser, baseURL } ) => {
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await page.goto( '/sub/wp-login.php' );
		await page.locator( '#user_login' ).fill( 'subadmin' );
		await page.locator( '#user_pass' ).fill( 'password' );
		await page.locator( '#wp-submit' ).click();
		await page.waitForURL( /wp-admin/ );

		await page.goto( '/sub/wp-admin/plugins.php?page=plugin-hub' );
		await expectNoPhpErrors( page );
		for ( const action of [ '.install-now', '.update-now', '.delete-now', '.rollback-toggle', '.mu-install-now' ] ) {
			await expect( page.locator( action ), action ).toHaveCount( 0 );
		}

		// And the AJAX endpoints refuse even a hand-made request.
		const nonce = await page.evaluate( () => window.pluginHubAjax && window.pluginHubAjax.nonce );
		const response = await page.request.post( '/sub/wp-admin/admin-ajax.php', {
			form: { action: 'install_github_plugin', repo: DEMO, nonce: nonce || '' },
		} );
		expect( await response.json() ).toEqual( { success: false, data: 'You do not have permission to install plugins.' } );
		await context.close();
	} );

	test( 'the network dashboard widget renders', async ( { page } ) => {
		await page.goto( '/wp-admin/network/index.php' );
		await expectNoPhpErrors( page );
		await expect( page.locator( '#plugin_hub_dashboard' ) ).toContainText( 'Open WP Club plugin' );
	} );
} );

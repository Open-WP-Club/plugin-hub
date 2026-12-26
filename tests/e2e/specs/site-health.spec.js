// Plugin Hub's checks in Tools > Site Health.

const { test, expect, control, expectNoPhpErrors } = require( '../utils' );

test.describe( 'Site Health', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
	} );

	test( 'Plugin Hub adds its checks and they pass on a healthy site', async ( { page } ) => {
		await page.goto( '/wp-admin/site-health.php' );
		await expectNoPhpErrors( page );

		// The asynchronous checks finish when the progress ring is done.
		await expect( page.locator( '.site-health-progress' ) ).not.toHaveClass( /loading/, { timeout: 60_000 } );

		const passed = page.locator( '#health-check-issues-good' );
		for ( const label of [
			'The Plugin Hub update check is scheduled',
			'Plugin Hub can store backups',
			'Plugin Hub can check the site after updates',
			'Plugin Hub reaches GitHub without a token',
		] ) {
			await expect( passed, label ).toContainText( label );
		}
		await expect( page.locator( '#health-check-site-status-critical' ) ).not.toContainText( 'Plugin Hub' );
	} );

	test( 'the REST checks report the rate limit and loopback state', async ( { page } ) => {
		await page.goto( '/wp-admin/site-health.php' );
		const results = await page.evaluate( async () => {
			const get = async ( name ) => {
				const response = await fetch( `/wp-json/plugin-hub/v1/site-health/${ name }`, {
					headers: { 'X-WP-Nonce': window.wpApiSettings ? window.wpApiSettings.nonce : window.SiteHealth.nonce.site_status },
				} );
				return response.json();
			};
			return { github: await get( 'github' ), loopback: await get( 'loopback' ) };
		} );

		expect( results.github.status ).toBe( 'good' );
		expect( results.github.description ).toContain( '57 of 60' );
		expect( results.loopback.status ).toBe( 'good' );
	} );

	test( 'a site that answers with a fatal error is reported as critical', async ( { page, request } ) => {
		await control( request, 'state', { health: 'fail' } );
		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.locator( '.site-health-progress' ) ).not.toHaveClass( /loading/, { timeout: 60_000 } );
		await expect( page.locator( '#health-check-site-status-critical' ) ).toContainText( 'The site answers with an error' );
		await control( request, 'state', { health: 'ok' } );
	} );

	test( 'anonymous REST requests are refused', async ( { playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await anonymous.get( '/wp-json/plugin-hub/v1/site-health/github' );
		expect( response.status() ).toBe( 401 );
		await anonymous.dispose();
	} );
} );

// Automated accessibility checks (axe-core, WCAG 2.2 A/AA) of Plugin Hub's own
// markup. The WordPress admin around it is not ours to fix, so the scan is
// limited to Plugin Hub's container, the update modal and the dashboard widget.

const AxeBuilder = require( '@axe-core/playwright' ).default;
const { test, expect, DEMO, control, openHub, pluginRow, wp } = require( '../utils' );

const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

/**
 * Scan part of the page and fail on any violation, with a readable report.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} selector Region to scan.
 */
async function expectAccessible( page, selector ) {
	const { violations } = await new AxeBuilder( { page } ).include( selector ).withTags( TAGS ).analyze();
	const report = violations.map( ( v ) => `${ v.impact } ${ v.id }: ${ v.help }\n  ${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( '\n  ' ) }` ).join( '\n' );
	expect( violations, report ).toEqual( [] );
}

test.describe( 'accessibility', () => {
	test.beforeAll( async ( { request } ) => {
		await control( request, 'reset' );
		wp( 'plugin-hub', 'install', DEMO );
		await control( request, 'state', { demo_version: '1.1.0' } );
	} );

	for ( const filter of [ 'all', 'update', 'mu', 'backups', 'activity', 'settings' ] ) {
		test( `the "${ filter }" view`, async ( { page } ) => {
			await openHub( page, { filter } );
			await expectAccessible( page, '.plugin-hub-wrap' );
		} );
	}

	test( 'the MU "Available" view', async ( { page } ) => {
		await openHub( page, { filter: 'mu', mu_view: 'available' } );
		await expectAccessible( page, '.plugin-hub-wrap' );
	} );

	test( 'the update modal', async ( { page } ) => {
		await openHub( page, { filter: 'update' } );
		await pluginRow( page ).locator( '.update-now' ).click();
		await expect( page.locator( '#plugin-hub-modal' ) ).toBeVisible();
		await expect( page.locator( '#plugin-hub-modal-content' ) ).toContainText( 'Version 1.1.0' );
		// Colour contrast is only meaningful once jQuery's fade-in is over.
		await expect( page.locator( '#plugin-hub-modal' ) ).toHaveCSS( 'opacity', '1' );
		await expect( page.locator( '#plugin-hub-modal-overlay' ) ).toHaveCSS( 'opacity', '1' );
		await expectAccessible( page, '#plugin-hub-modal' );
	} );

	test( 'the dashboard widget', async ( { page } ) => {
		await page.goto( '/wp-admin/index.php' );
		await expectAccessible( page, '#plugin_hub_dashboard' );
	} );
} );

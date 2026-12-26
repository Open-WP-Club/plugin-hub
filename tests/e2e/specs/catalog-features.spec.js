// What the catalog can say about a plugin beyond its version: requirements
// the site must meet, releases the developers withdrew, plugins that are no
// longer maintained. Also the file comparison before an update, the optional
// build-attestation requirement and bulk jobs that finish in the background.

const { test, expect, DEMO, BETA, control, openHub, pluginRow, clickAndWaitForReload, wp, wpOutput, wpFails, json, pluginVersion } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

function queueEvents() {
	return json( wp( 'cron', 'event', 'list', '--format=json', '--fields=hook' ) ).filter( ( event ) => 'plugin_hub_process_queue' === event.hook ).length;
}

async function installOldVersion( request, state = {} ) {
	await control( request, 'reset' );
	wp( 'plugin-hub', 'install', DEMO );
	await control( request, 'state', { demo_version: '1.1.0', ...state } );
	expect( pluginVersion() ).toBe( '1.0.0' );
}

test.describe( 'Catalog requirements and warnings', () => {
	test.setTimeout( 120_000 );

	test( 'a release that needs a newer PHP is not offered and cannot be installed', async ( { page, request } ) => {
		await control( request, 'reset' );
		await control( request, 'state', { requires_php: '99.0' } );

		await openHub( page );
		const row = pluginRow( page );
		await expect( row.locator( '.install-now' ) ).toHaveCount( 0 );
		await expect( row ).toContainText( 'Not compatible with this site' );
		await expect( row.locator( '.column-version' ) ).toContainText( 'It requires PHP 99.0; this site runs' );

		expect( wpFails( 'plugin-hub', 'install', DEMO ) ).toContain( 'This version is not compatible with this site. It requires PHP 99.0' );
		expect( pluginVersion() ).toBe( '' );
	} );

	test( 'an update that needs a newer PHP is held back with the reason', async ( { page, request } ) => {
		await installOldVersion( request, { requires_php: '99.0' } );

		await openHub( page );
		const row = pluginRow( page );
		await expect( row.locator( '.update-now' ) ).toHaveCount( 0 );
		await expect( row.locator( '.column-version' ) ).toContainText( 'Update to 1.1.0 is not compatible with this site: It requires PHP 99.0' );

		expect( wpOutput( 'plugin-hub', 'update', DEMO ) ).toContain( `${ DEMO }: Update to 1.1.0 is not compatible with this site: It requires PHP 99.0` );
		expect( pluginVersion() ).toBe( '1.0.0' );
	} );

	test( 'a withdrawn installed release is flagged everywhere', async ( { page, request } ) => {
		await installOldVersion( request, { yanked: '1.0.0', yank_reason: 'It can lose settings.' } );

		await openHub( page );
		const notice = pluginRow( page ).locator( '.plugin-hub-withdrawn' );
		await expect( notice ).toHaveText( 'Version 1.0.0 was withdrawn by its developers. It can lose settings. Update now.' );
		await expect( pluginRow( page ).locator( '.update-now' ) ).toHaveCount( 1 );

		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByRole( 'button', { name: /A withdrawn plugin release is installed/ } ) ).toBeVisible( { timeout: 30_000 } );

		// The scheduled report puts it first.
		wp( 'plugin-hub', 'settings', 'set', 'notify_mode', 'failures' );
		wp( 'eval', 'add_filter( "pre_wp_mail", function ( $r, $a ) { update_option( "plugin_hub_e2e_mail", $a["message"] ); return true; }, 10, 2 ); ( new PluginHub\\API() )->do_auto_updates_and_notify( true );' );
		const mail = wp( 'option', 'get', 'plugin_hub_e2e_mail' );
		expect( mail ).toContain( 'Needs your attention:' );
		expect( mail ).toContain( 'Hub E2E Demo 1.0.0 was withdrawn by its developers. It can lose settings. Update to 1.1.0.' );
		wp( 'option', 'delete', 'plugin_hub_e2e_mail' );
	} );

	test( 'withdrawn releases cannot be rolled back to', async ( { page, request } ) => {
		await control( request, 'reset' );
		await control( request, 'state', { demo_version: '1.1.0' } );
		wp( 'plugin-hub', 'install', DEMO );
		await control( request, 'state', { yanked: '1.0.0' } );

		await openHub( page );
		await pluginRow( page ).locator( '.rollback-toggle' ).click();
		const withdrawn = pluginRow( page ).locator( '.rollback-withdrawn' );
		await expect( withdrawn ).toContainText( '1.0.0' );
		await expect( withdrawn ).toContainText( 'withdrawn' );
		await expect( pluginRow( page ).locator( 'a.rollback-version-item' ) ).toHaveCount( 0 );

		expect( wpFails( 'plugin-hub', 'rollback', DEMO, '1.0.0' ) ).toContain( 'Version 1.0.0 was withdrawn from the catalog and cannot be installed.' );
		expect( pluginVersion() ).toBe( '1.1.0' );
	} );

	test( 'an abandoned plugin shows its replacement', async ( { page, request } ) => {
		await installOldVersion( request, { abandoned: 'Merged into the beta plugin.' } );

		await openHub( page );
		const status = pluginRow( page ).locator( '.column-status' );
		await expect( status.locator( '.plugin-hub-badge.is-abandoned' ) ).toHaveText( 'No longer maintained' );
		await expect( status ).toContainText( `Merged into the beta plugin. Its replacement is ${ BETA }.` );

		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByRole( 'button', { name: /An installed plugin is no longer maintained/ } ) ).toBeVisible( { timeout: 30_000 } );
	} );
} );

test.describe( 'Comparing files before an update', () => {
	test.setTimeout( 120_000 );

	test( 'the modal lists what the update adds and changes', async ( { page, request } ) => {
		await installOldVersion( request );

		await openHub( page );
		await pluginRow( page ).locator( '.compare-files' ).click();

		const modal = page.locator( '#plugin-hub-modal' );
		await expect( modal.locator( '#plugin-hub-modal-title' ) ).toHaveText( `${ DEMO } — Files: 1.0.0 → 1.1.0`, { timeout: 30_000 } );
		await expect( modal ).toContainText( '1 added, 1 changed, 0 removed, 1 unchanged.' );
		await expect( modal ).toContainText( 'The package matched its published SHA-256 checksum.' );
		await expect( modal.locator( 'li.is-added' ) ).toHaveText( 'includes/feature.php' );
		await expect( modal.locator( 'li.is-changed code' ) ).toHaveText( `${ DEMO }.php` );

		expect( pluginVersion(), 'comparing installs nothing' ).toBe( '1.0.0' );
	} );
} );

test.describe( 'Build attestations', () => {
	test.setTimeout( 120_000 );

	test( 'are not required by default, and refuse packages without one when required', async ( { page, request } ) => {
		await control( request, 'reset' );

		await openHub( page, { filter: 'settings' } );
		await expect( page.locator( 'input[name="settings[require_attestation]"][type="checkbox"]' ) ).not.toBeChecked();

		wp( 'plugin-hub', 'settings', 'set', 'require_attestation', 'true' );
		expect( wpFails( 'plugin-hub', 'install', DEMO ) ).toContain( 'The package has no valid build attestation, which the Plugin Hub settings require. No build attestation was published for this package.' );
		expect( pluginVersion() ).toBe( '' );

		wp( 'plugin-hub', 'settings', 'set', 'require_attestation', 'false' );
		wp( 'plugin-hub', 'install', DEMO );
		expect( pluginVersion() ).toBe( '1.0.0' );
	} );
} );

test.describe( 'Bulk jobs', () => {
	test.setTimeout( 120_000 );

	test( 'a bulk install from the table stores its jobs and clears them when done', async ( { page, request } ) => {
		await control( request, 'reset' );
		await openHub( page );

		const queued = page.waitForRequest( ( req ) => req.method() === 'POST' && ( req.postData() || '' ).includes( 'action=plugin_hub_queue_jobs' ) );
		await pluginRow( page ).locator( 'input[name="checked[]"]' ).check();
		await page.locator( 'select[name="action"]' ).selectOption( 'install' );
		const reloaded = page.waitForEvent( 'load', { timeout: 60_000 } );
		await page.locator( '#doaction' ).click();
		await queued;
		await reloaded;

		expect( pluginVersion() ).toBe( '1.0.0' );
		expect( wpOutput( 'option', 'get', 'plugin_hub_job_queue' ), 'the finished job left the queue' ).toContain( 'Could not get' );
	} );

	test( 'jobs the browser did not run finish in the background', async ( { page, request } ) => {
		await control( request, 'reset' );
		await openHub( page );

		// The tab queues the job and is closed before it runs it.
		const nonce = await page.evaluate( () => window.pluginHubAjax.nonce );
		const response = await request.post( '/wp-admin/admin-ajax.php', {
			form: { action: 'plugin_hub_queue_jobs', nonce, 'jobs[0][op]': 'install', 'jobs[0][repo]': DEMO, 'jobs[0][version]': '1.0.0' },
		} );
		const ids = ( await response.json() ).data;
		expect( ids ).toHaveLength( 1 );
		await page.close();

		expect( queueEvents() ).toBe( 1 );
		wp( 'cron', 'event', 'run', 'plugin_hub_process_queue' );

		expect( pluginVersion() ).toBe( '1.0.0' );
		const log = json( wp( 'option', 'get', 'plugin_hub_activity_log', '--format=json' ) );
		expect( log[ 0 ] ).toMatchObject( { action: 'install', plugin: DEMO, version: '1.0.0', user: 'admin' } );
		expect( queueEvents() ).toBe( 0 );
	} );
} );

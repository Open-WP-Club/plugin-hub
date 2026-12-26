// Updates of catalog plugins that do not start in Plugin Hub: WordPress'
// background updater, "Update now" on the Plugins screen and Dashboard >
// Updates. Plugin Hub must keep its guarantees on all of them (no unplanned
// background updates, checksum, backup, activity log), and its own scheduled
// run must respect pins, the release delay and keep the plugin active.

const { test, expect, DEMO, control, wp, wpFails, wpOutput, json, pluginVersion, pluginStatus, expectNoPhpErrors } = require( '../utils' );

test.describe.configure( { mode: 'serial' } );

const FILE = `${ DEMO }/${ DEMO }.php`;

// Run WordPress' own background updater now, as WP-Cron would.
const RUN_CORE_AUTO_UPDATER = [
	'require_once ABSPATH . "wp-admin/includes/admin.php";',
	'require_once ABSPATH . "wp-admin/includes/class-wp-upgrader.php";',
	'delete_option( "auto_updater.lock" );',
	'delete_site_transient( "update_plugins" );',
	'wp_update_plugins();',
	'( new WP_Automatic_Updater() )->run();',
	'echo "done";',
].join( ' ' );

/**
 * Install 1.0.0 of the demo plugin, activate it and publish 1.1.0.
 *
 * @param {import('@playwright/test').APIRequestContext} request
 * @param {Object} [state] Extra fixture state.
 */
async function installOldVersion( request, state = {} ) {
	await control( request, 'reset' );
	wp( 'plugin-hub', 'install', DEMO );
	wp( 'plugin-hub', 'activate', DEMO );
	await control( request, 'state', { demo_version: '1.1.0', ...state } );
	expect( pluginVersion() ).toBe( '1.0.0' );
}

async function counts( request ) {
	return control( request, 'counts' );
}

function activity() {
	return json( wp( 'option', 'get', 'plugin_hub_activity_log', '--format=json' ) );
}

function backups() {
	return json( wp( 'plugin-hub', 'backups', '--format=json' ) );
}

test.describe( 'Updates started outside Plugin Hub', () => {
	test.setTimeout( 180_000 );

	test( "WordPress' background updater leaves catalog plugins alone", async ( { request } ) => {
		await installOldVersion( request );
		// Someone switched core auto-updates on for the plugin on the Plugins screen.
		wp( 'eval', `update_site_option( "auto_update_plugins", array( "${ FILE }" ) );` );

		expect( wp( 'eval', RUN_CORE_AUTO_UPDATER ) ).toContain( 'done' );

		expect( pluginVersion(), 'core did not update the plugin' ).toBe( '1.0.0' );
		expect( pluginStatus() ).toBe( 'active' );
		expect( ( await counts( request ) )[ 'zip_1.1.0' ], 'the release was not even downloaded' ).toBeUndefined();
	} );

	test( "Plugin Hub's scheduled run respects the release delay and pins, and keeps the plugin active", async ( { request } ) => {
		await installOldVersion( request );
		wp( 'option', 'update', 'plugin_hub_autoupdate_plugins', JSON.stringify( [ DEMO ] ), '--format=json' );

		// The fixture releases are 30 days old.
		wp( 'plugin-hub', 'settings', 'set', 'update_delay_days', '45' );
		expect( wp( 'plugin-hub', 'run-schedule' ) ).toContain( 'Scheduled check finished.' );
		expect( wpOutput( 'plugin-hub', 'run-schedule' ) ).toContain( 'already ran in the last 20 hours' );
		expect( pluginVersion(), 'too new for the delay' ).toBe( '1.0.0' );

		wp( 'plugin-hub', 'settings', 'set', 'update_delay_days', '0' );
		wp( 'plugin-hub', 'pin', DEMO, '1.0.0' );
		wp( 'plugin-hub', 'run-schedule', '--force' );
		expect( pluginVersion(), 'pinned' ).toBe( '1.0.0' );

		wp( 'plugin-hub', 'pin', DEMO, '--clear' );
		wp( 'plugin-hub', 'run-schedule', '--force' );
		expect( pluginVersion() ).toBe( '1.1.0' );
		expect( pluginStatus(), 'still active after the scheduled update' ).toBe( 'active' );
		expect( backups().some( ( b ) => b.repo === DEMO && b.version === '1.0.0' ) ).toBe( true );
	} );

	test( 'the Plugins screen shows that Plugin Hub manages auto-updates', async ( { page, request } ) => {
		await control( request, 'reset' );
		wp( 'plugin-hub', 'install', DEMO );

		await page.goto( '/wp-admin/plugins.php' );
		const cell = page.locator( `tr[data-plugin="${ FILE }"]:not(.plugin-update-tr) td.column-auto-updates` );
		await expect( cell ).toContainText( 'Auto-updates off in Plugin Hub' );
		await expect( cell.locator( 'a' ) ).toHaveAttribute( 'href', /page=plugin-hub/ );

		wp( 'option', 'update', 'plugin_hub_autoupdate_plugins', JSON.stringify( [ DEMO ] ), '--format=json' );
		await page.reload();
		await expect( cell ).toContainText( 'Auto-updates on in Plugin Hub' );
		await expectNoPhpErrors( page );
	} );

	test( '"Update now" on the Plugins screen is verified, backed up and logged', async ( { page, request } ) => {
		await installOldVersion( request );

		await page.goto( '/wp-admin/plugins.php' );
		const notice = page.locator( `tr.plugin-update-tr[data-plugin="${ FILE }"] .update-message` );
		await notice.locator( 'a.update-link' ).click();
		await expect( notice ).toContainText( 'Updated!', { timeout: 60_000 } );

		expect( pluginVersion() ).toBe( '1.1.0' );
		expect( pluginStatus() ).toBe( 'active' );
		expect( backups().some( ( b ) => b.repo === DEMO && b.version === '1.0.0' ), 'a backup of 1.0.0 was made first' ).toBe( true );
		expect( activity().some( ( e ) => e.action === 'update' && e.plugin === DEMO && e.version === '1.1.0' ) ).toBe( true );
	} );

	test( '"Update now" refuses a package that does not match its checksum', async ( { page, request } ) => {
		await installOldVersion( request, { tamper: 'yes' } );

		await page.goto( '/wp-admin/plugins.php' );
		const notice = page.locator( `tr.plugin-update-tr[data-plugin="${ FILE }"] .update-message` );
		await notice.locator( 'a.update-link' ).click();
		await expect( notice ).toContainText( 'does not match the SHA-256 checksum', { timeout: 60_000 } );

		expect( pluginVersion() ).toBe( '1.0.0' );
		expect( pluginStatus() ).toBe( 'active' );
	} );

	test( 'Dashboard > Updates is verified, backed up and logged', async ( { page, request } ) => {
		await installOldVersion( request );

		await page.goto( '/wp-admin/update-core.php?force-check=1' );
		await page.locator( `#update-plugins-table input[value="${ FILE }"]` ).check();
		await page.locator( '#upgrade-plugins' ).click();
		const frame = page.frameLocator( 'iframe[title="Update progress"]' );
		await expect( frame.locator( 'body' ) ).toContainText( 'All updates have been completed', { timeout: 60_000 } );

		expect( pluginVersion() ).toBe( '1.1.0' );
		expect( backups().some( ( b ) => b.repo === DEMO && b.version === '1.0.0' ) ).toBe( true );
		expect( activity().some( ( e ) => e.action === 'update' && e.plugin === DEMO && e.version === '1.1.0' ) ).toBe( true );
	} );
} );

test.describe( 'Checksums of every release', () => {
	test.setTimeout( 180_000 );

	test( 'a rollback is checked against the release checksum file', async ( { request } ) => {
		await installOldVersion( request );
		wp( 'plugin-hub', 'update', DEMO );
		expect( pluginVersion() ).toBe( '1.1.0' );

		await control( request, 'state', { tamper: 'yes' } );
		expect( wpFails( 'plugin-hub', 'rollback', DEMO, '1.0.0' ) ).toContain( 'does not match the SHA-256 checksum' );
		expect( pluginVersion() ).toBe( '1.1.0' );

		await control( request, 'state', { tamper: 'no' } );
		wp( 'plugin-hub', 'rollback', DEMO, '1.0.0' );
		expect( pluginVersion() ).toBe( '1.0.0' );
		expect( pluginStatus() ).toBe( 'active' );
	} );

	test( 'required checksums also apply to rollbacks without a checksum file', async ( { request } ) => {
		await installOldVersion( request );
		wp( 'plugin-hub', 'update', DEMO );
		wp( 'plugin-hub', 'settings', 'set', 'require_checksum', 'true' );
		await control( request, 'state', { sha_files: 'no' } );

		expect( wpFails( 'plugin-hub', 'rollback', DEMO, '1.0.0' ) ).toContain( 'no published SHA-256 checksum' );
		expect( pluginVersion() ).toBe( '1.1.0' );
	} );
} );

test.describe( 'GitHub API', () => {
	test( 'repeated requests are revalidated with their ETag', async ( { request } ) => {
		await control( request, 'reset' );
		const url = `https://api.github.com/repos/Open-WP-Club/${ DEMO }/releases?per_page=30`;
		const code = `$r = ( new PluginHub\\API() )->github_api_get( "${ url }" ); echo $r["code"] . ( $r["cached"] ? " cached" : " fresh" );`;

		expect( wp( 'eval', code ) ).toContain( '200 fresh' );
		expect( wp( 'eval', code ) ).toContain( '200 cached' );

		const seen = await counts( request );
		expect( seen.releases_200 ).toBe( 1 );
		expect( seen.releases_304 ).toBe( 1 );
	} );
} );

// Shared helpers for the Plugin Hub end-to-end tests.

const { execFileSync, spawnSync } = require( 'node:child_process' );
const path = require( 'node:path' );
const { test: base, expect } = require( '@playwright/test' );

const ROOT = path.resolve( __dirname, '../..' );

const DEMO = 'hub-e2e-demo';
const BETA = 'hub-e2e-beta';
const MU_FILE = 'hub-e2e-mu.php';

// PHP errors printed by WP_DEBUG_DISPLAY look like
// "Warning: Undefined variable $x in /var/www/html/... on line 12".
const PHP_ERROR = /\b(Fatal error|Parse error|Warning|Notice|Deprecated)\b:[^\n]* on line \d+/;

/**
 * Call the fixture plugin's control endpoint (reset the site or change the
 * fixture state). Uses the logged-in admin session of the test context.
 *
 * @param {import('@playwright/test').APIRequestContext} request
 * @param {string} op     "reset" or "state".
 * @param {Object} fields Extra POST fields.
 */
async function control( request, op, fields = {} ) {
	const response = await request.post( '/wp-admin/admin-ajax.php', {
		form: { action: 'plugin_hub_e2e', op, ...fields },
	} );
	expect( response.ok(), `fixture control "${ op }" failed with HTTP ${ response.status() }` ).toBeTruthy();
	const json = await response.json();
	expect( json.success, `fixture control "${ op }": ${ JSON.stringify( json ) }` ).toBe( true );
	return json.data;
}

/**
 * Fail when the page shows a PHP error, warning, notice or deprecation.
 *
 * @param {import('@playwright/test').Page} page
 */
async function expectNoPhpErrors( page ) {
	const text = await page.locator( 'body' ).innerText();
	expect( text, 'the page printed a PHP error' ).not.toMatch( PHP_ERROR );
}

/**
 * Open a Plugin Hub screen.
 *
 * @param {import('@playwright/test').Page} page
 * @param {Object} [query] Query arguments, e.g. { filter: 'settings' }.
 */
async function openHub( page, query = {} ) {
	const params = new URLSearchParams( { page: 'plugin-hub', ...query } );
	await page.goto( '/wp-admin/plugins.php?' + params.toString() );
	await expect( page.locator( '.plugin-hub-main, .wrap' ).first() ).toBeVisible();
	await expectNoPhpErrors( page );
}

/**
 * The list-table row of a catalog plugin.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} repo
 */
function pluginRow( page, repo = DEMO ) {
	return page.locator( `tr[data-repo="${ repo }"]` );
}

/**
 * Click a row action and wait for the page reload the script performs after
 * a successful AJAX call.
 *
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Locator} action
 */
async function clickAndWaitForReload( page, action ) {
	const reloaded = page.waitForEvent( 'load', { timeout: 45_000 } );
	await action.click();
	await reloaded;
	await expectNoPhpErrors( page );
}

/**
 * Run a WP-CLI command in the wp-env "cli" container.
 *
 * Set WP_ENV_CONFIG to run against another wp-env configuration (multisite).
 *
 * @param {...string} args Arguments after `wp`.
 * @return {string} Standard output.
 */
function wp( ...args ) {
	const config = process.env.WP_ENV_CONFIG ? [ '--config', process.env.WP_ENV_CONFIG ] : [];
	return execFileSync( 'npx', [ 'wp-env', 'run', ...config, 'cli', '--', 'wp', ...args ], {
		cwd: ROOT,
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
		timeout: 120_000,
	} );
}

/**
 * Run a WP-CLI command and return everything it printed, warnings included
 * (WP-CLI writes warnings and errors to standard error).
 *
 * @param {...string} args Arguments after `wp`.
 * @return {string} Standard output and standard error.
 */
function wpOutput( ...args ) {
	const config = process.env.WP_ENV_CONFIG ? [ '--config', process.env.WP_ENV_CONFIG ] : [];
	const result = spawnSync( 'npx', [ 'wp-env', 'run', ...config, 'cli', '--', 'wp', ...args ], {
		cwd: ROOT,
		encoding: 'utf8',
		timeout: 120_000,
	} );
	return String( result.stdout ) + String( result.stderr );
}

/**
 * Run a WP-CLI command that is expected to fail and return its error output.
 *
 * @param {...string} args Arguments after `wp`.
 * @return {string} Standard error and output.
 */
function wpFails( ...args ) {
	try {
		wp( ...args );
	} catch ( error ) {
		return String( error.stderr ) + String( error.stdout );
	}
	throw new Error( `wp ${ args.join( ' ' ) } succeeded but was expected to fail` );
}

/**
 * Parse the JSON line out of `wp-env run` output (which may add status lines).
 *
 * @param {string} output Command output.
 */
function json( output ) {
	const line = output.split( '\n' ).find( ( l ) => l.trim().startsWith( '[' ) || l.trim().startsWith( '{' ) );
	return JSON.parse( line );
}

/**
 * Installed version of a plugin, or '' when it is not installed.
 *
 * @param {string} slug Plugin directory.
 */
function pluginVersion( slug = DEMO ) {
	const row = json( wp( 'plugin', 'list', '--format=json', '--fields=name,version,status' ) ).find( ( r ) => r.name === slug );
	return row ? row.version : '';
}

/**
 * Status of a plugin: active, inactive, active-network or ''.
 *
 * @param {string} slug Plugin directory.
 */
function pluginStatus( slug = DEMO ) {
	const row = json( wp( 'plugin', 'list', '--format=json', '--fields=name,version,status' ) ).find( ( r ) => r.name === slug );
	return row ? row.status : '';
}

// Every test accepts confirm() dialogs (delete, rollback, ...) by default.
const test = base.extend( {
	page: async ( { page }, use ) => {
		page.on( 'dialog', ( dialog ) => dialog.accept() );
		await use( page );
	},
} );

module.exports = {
	test,
	expect,
	DEMO,
	BETA,
	MU_FILE,
	control,
	expectNoPhpErrors,
	openHub,
	pluginRow,
	clickAndWaitForReload,
	wp,
	wpFails,
	wpOutput,
	json,
	pluginVersion,
	pluginStatus,
};

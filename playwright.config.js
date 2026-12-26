// Playwright configuration for the Plugin Hub end-to-end tests.
//
// The tests run against a local WordPress started by wp-env (Docker). All
// GitHub traffic is answered by the plugin-hub-e2e-mocks fixture plugin, so
// the suite runs offline and always sees the same catalog.
//
//   npm run env:start   # once; starts WordPress on http://localhost:8890
//   npm run test:e2e    # runs the suite (starts wp-env itself if needed)

const { defineConfig, devices } = require( '@playwright/test' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8890';

module.exports = defineConfig( {
	testDir: './tests/e2e/specs',
	// Runs against its own network; see playwright.multisite.config.js.
	testIgnore: '**/multisite.spec.js',
	// The tests share one WordPress site, so they must not run in parallel.
	fullyParallel: false,
	workers: 1,
	forbidOnly: !! process.env.CI,
	retries: process.env.CI ? 1 : 0,
	timeout: 60_000,
	expect: { timeout: 15_000 },
	reporter: process.env.CI ? [ [ 'github' ], [ 'html', { open: 'never' } ] ] : [ [ 'list' ], [ 'html', { open: 'never' } ] ],
	globalSetup: require.resolve( './tests/e2e/global-setup.js' ),
	use: {
		baseURL,
		storageState: 'tests/e2e/.auth/admin.json',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		video: 'retain-on-failure',
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
		},
	],
	webServer: {
		command: 'npm run env:start',
		url: baseURL + '/wp-login.php',
		reuseExistingServer: true,
		timeout: 600_000,
		stdout: 'ignore',
		stderr: 'pipe',
	},
} );

// Playwright configuration for the multisite end-to-end tests.
//
// A second wp-env environment (.wp-env.multisite.json, http://localhost:8892)
// runs a WordPress network, so the single-site suite keeps its own site.
//
//   npm run env:start:multisite   # once
//   npm run test:e2e:multisite

const base = require( './playwright.config' );

// Read by tests/e2e/utils.js, so `wp-env run` talks to this environment.
process.env.WP_ENV_CONFIG = '.wp-env.multisite.json';

const baseURL = process.env.WP_MULTISITE_BASE_URL || 'http://localhost:8892';

module.exports = {
	...base,
	testDir: './tests/e2e/specs',
	testIgnore: [],
	testMatch: 'multisite.spec.js',
	outputDir: 'test-results/multisite',
	use: {
		...base.use,
		baseURL,
		storageState: 'tests/e2e/.auth/admin-multisite.json',
	},
	projects: [
		{
			name: 'multisite',
			use: { ...base.projects[ 0 ].use, baseURL, storageState: 'tests/e2e/.auth/admin-multisite.json' },
		},
	],
	webServer: {
		...base.webServer,
		command: 'npm run env:start:multisite',
		url: baseURL + '/wp-login.php',
	},
};

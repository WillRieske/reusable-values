/**
 * Playwright's settings for the browser tests. The tests drive the throwaway site at http://localhost:8095 (see docker/setup.sh).
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const { defineConfig, devices } = require( '@playwright/test' );

module.exports = defineConfig( {
	testDir: 'tests/browser',
	testMatch: '*.spec.js',
	// The tests share one site and one database, so they run one at a time.
	workers: 1,
	fullyParallel: false,
	retries: 0,
	forbidOnly: true,
	timeout: 60000,
	expect: { timeout: 10000 },
	reporter: [ [ 'list' ], [ 'html', { open: 'never' } ] ],
	use: {
		baseURL: 'http://localhost:8095',
		trace: 'retain-on-failure',
		permissions: [ 'clipboard-read', 'clipboard-write' ],
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
		},
	],
} );

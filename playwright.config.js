/**
 * Playwright's settings for the browser tests. The tests drive their own throwaway site (see docker/test.env).
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const { defineConfig, devices } = require( '@playwright/test' );
const { ORIGIN } = require( './tests/browser/site.js' );

module.exports = defineConfig( {
	testDir: 'tests/browser',
	testMatch: '*.spec.js',
	// The tests share one site and one database, so they run one at a time.
	workers: 1,
	fullyParallel: false,
	retries: 0,
	forbidOnly: true,
	// The limit is there to end a test that hangs, not to measure speed. It includes the reset of the site, and a test that
	// normally takes 25 seconds has taken over 60 while another program used every processor.
	timeout: 180000,
	expect: { timeout: 10000 },
	reporter: [ [ 'list' ], [ 'html', { open: 'never' } ] ],
	use: {
		baseURL: ORIGIN,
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

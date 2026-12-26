/**
 * Shared parts of the browser tests: running the site's scripts, signing in once, the watch on the browser's errors, and
 * the steps that several specs repeat.
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { execFileSync } = require( 'node:child_process' );
const { AxeBuilder } = require( '@axe-core/playwright' );
const { test: base, expect, request } = require( '@playwright/test' );
const { ORIGIN } = require( './site.js' );

const ROOT = path.resolve( __dirname, '..', '..' );
const STATE_FILE = path.join( ROOT, 'test-results', 'admin-state.json' );

/**
 * Runs one of the scripts in tests/browser/scripts on the test site and gives what it printed.
 *
 * It uses the same form as the integration suite: `wp eval-file` in the `cli` container of the tests' own site (docker/test.env).
 *
 * @param {string}   script The file name inside tests/browser/scripts.
 * @param {string[]} args   Arguments the script reads from `$args`.
 * @return {string} The script's standard output.
 */
function wp( script, args = [] ) {
	return execFileSync(
		'docker',
		[
			'compose', 'run', '--rm', '-T', 'cli',
			'php', '-d', 'memory_limit=512M', '/usr/local/bin/wp', '--allow-root',
			'eval-file', '/app/tests/browser/scripts/' + script,
			...args,
		],
		{
			cwd: ROOT,
			env: { ...process.env, COMPOSE_ENV_FILES: 'docker/test.env', MSYS_NO_PATHCONV: '1' },
			encoding: 'utf8',
			timeout: 120000,
			stdio: [ 'ignore', 'pipe', 'ignore' ],
		}
	);
}

/**
 * Puts the site back to a clean slate: no values, no history, no test posts.
 */
function resetSite() {
	const out = wp( 'reset.php' );
	if ( ! out.includes( 'RESET' ) ) {
		throw new Error( 'The site was not reset: ' + out );
	}
}

/**
 * Creates the test content and gives its IDs and addresses.
 *
 * @param {...string} kinds `page` and/or `store`. With none, both.
 * @return {Object} What was made, such as {page, page_url, product, coupon, prices_url}.
 */
function seedSite( ...kinds ) {
	const out = wp( 'seed.php', kinds );
	const line = out.split( '\n' ).find( ( text ) => text.startsWith( 'SEED ' ) );
	if ( ! line ) {
		throw new Error( 'The site was not seeded: ' + out );
	}
	return JSON.parse( line.slice( 5 ) );
}

/**
 * Signs in as the administrator once and keeps the cookies in test-results/, which Playwright empties at the start of each run.
 *
 * @return {Promise<string>} The path of the saved state.
 */
async function signedInState() {
	if ( fs.existsSync( STATE_FILE ) ) {
		return STATE_FILE;
	}
	fs.mkdirSync( path.dirname( STATE_FILE ), { recursive: true } );
	const context = await request.newContext( { baseURL: ORIGIN } );
	const response = await context.post( '/wp-login.php', {
		form: { log: 'admin', pwd: 'password', 'wp-submit': 'Log In', redirect_to: ORIGIN + '/wp-admin/', testcookie: '1' },
		headers: { Cookie: 'wordpress_test_cookie=WP Cookie check' },
		maxRedirects: 0,
	} );
	if ( 302 !== response.status() ) {
		throw new Error( 'Signing in failed with status ' + response.status() + '. Set the test site up with `docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/setup.sh`.' );
	}
	await context.storageState( { path: STATE_FILE } );
	await context.dispose();
	return STATE_FILE;
}

/**
 * The address of the plugin's page, with query arguments.
 *
 * @param {Object<string,string>} query Arguments such as {tab: 'history'}.
 * @return {string} The path and query.
 */
function adminUrl( query = {} ) {
	const params = new URLSearchParams( { page: 'reusable-values', ...query } );
	return '/wp-admin/admin.php?' + params.toString();
}

/**
 * Tells whether a request or page is the plugin's own admin page.
 *
 * @param {string} address An address.
 * @return {boolean} True for the plugin's page.
 */
function isPluginPage( address ) {
	return address.includes( 'page=reusable-values' );
}

/**
 * Watches the browser for problems, from before the first navigation.
 *
 * On the plugin's own page, any console error, page error, failed request or error response is a problem. Elsewhere, such as on
 * a WooCommerce edit screen or a public page, only a message, stack or address that names /plugins/reusable-values/ counts,
 * because other code makes its own noise there. A request counts only when it goes to the test site, and /favicon.ico never does.
 *
 * @param {import('@playwright/test').Page} page  The page to watch.
 * @param {RegExp[]}                        allowed Problems whose text matches one of these are expected, such as a failure a test causes on purpose.
 * @return {function(): string[]} A function that gives the problems found so far.
 */
function watchPage( page, allowed ) {
	const problems = [];
	const downloads = new Set();
	const note = ( text, request ) => {
		const address = request ? request.url() : '';
		const strict = isPluginPage( page.url() ) || isPluginPage( address );
		if ( strict || text.includes( '/plugins/reusable-values/' ) ) {
			if ( ! allowed.some( ( pattern ) => pattern.test( text ) ) ) {
				problems.push( { text, address, aborted: !! request && request.isNavigationRequest() && text.endsWith( 'net::ERR_ABORTED' ) } );
			}
		}
	};
	const ours = ( address ) => address.startsWith( ORIGIN + '/' ) && ! address.startsWith( ORIGIN + '/favicon.ico' );

	page.on( 'console', ( message ) => {
		if ( 'error' === message.type() ) {
			const where = message.location();
			note( 'console error: ' + message.text() + ' at ' + ( where ? where.url : '' ), null );
		}
	} );
	page.on( 'pageerror', ( error ) => {
		note( 'page error: ' + error.message + ' ' + ( error.stack || '' ), null );
	} );
	// A page that answers with a file is not shown: the browser ends the navigation and keeps the file. That is no failure.
	page.on( 'download', ( download ) => {
		downloads.add( download.url() );
	} );
	page.on( 'requestfailed', ( request ) => {
		if ( ours( request.url() ) ) {
			note( 'request failed: ' + request.url() + ' ' + ( request.failure() ? request.failure().errorText : '' ), request );
		}
	} );
	page.on( 'response', ( response ) => {
		if ( ours( response.url() ) && response.status() >= 400 ) {
			note( 'error response: ' + response.status() + ' ' + response.url(), response.request() );
		}
	} );
	return () => problems.filter( ( problem ) => ! ( problem.aborted && downloads.has( problem.address ) ) ).map( ( problem ) => problem.text );
}

const test = base.extend( {
	// Every test starts signed in as the administrator.
	storageState: async ( {}, use ) => {
		await use( await signedInState() );
	},

	// Problems a test expects add a pattern here before they happen.
	allowedProblems: async ( {}, use ) => {
		await use( [] );
	},

	// The watch is on before the test's first navigation, and the test fails afterwards if it found a problem.
	page: async ( { page, allowedProblems }, use ) => {
		const problems = watchPage( page, allowedProblems );
		await use( page );
		expect( problems(), 'The browser reported problems.' ).toEqual( [] );
	},
} );

/**
 * Waits until the page has stopped loading, so that its background search is done before the test leaves.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function settled( page ) {
	await page.waitForLoadState( 'networkidle' );
}

/**
 * Opens the plugin's page and waits for it to settle.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {Object<string,string>}           query Arguments of the address.
 */
async function openPlugin( page, query = {} ) {
	await page.goto( adminUrl( query ) );
	await settled( page );
}

/**
 * Fills the add form through the real page, from the first step to the saved notice.
 *
 * Only the fields given are filled. The first step (name and type, then Show fields) always runs.
 *
 * @param {import('@playwright/test').Page} page   The page.
 * @param {Object}                          fields name, type (the option's label), value, valueTo, label, description, reason, maxLength.
 */
async function addValue( page, fields ) {
	await openPlugin( page, { add: '1' } );
	await page.locator( '#rv-name' ).fill( fields.name );
	await page.locator( '#rv-type' ).selectOption( { label: fields.type } );
	await page.getByRole( 'button', { name: 'Show fields' } ).click();
	await expect( page.locator( '#rv-form' ) ).toBeVisible();
	await fillValue( page, fields );
	await page.locator( '#rv-label' ).fill( fields.label ?? 'A label' );
	await page.locator( '#rv-description' ).fill( fields.description ?? 'A description.' );
	if ( fields.maxLength ) {
		await page.locator( '#rv-max-length' ).fill( fields.maxLength );
	}
	if ( fields.reason ) {
		await page.locator( '#rv-reason' ).fill( fields.reason );
	}
	await expect( page.locator( '#rv-save' ) ).toBeEnabled();
	await page.locator( '#rv-save' ).click();
	await expect( page.locator( '.notice-success' ) ).toContainText( 'The value was added.' );
	await settled( page );
}

/**
 * Adds the office phone number, the value most tests start from.
 *
 * @param {import('@playwright/test').Page} page      The page.
 * @param {Object}                          overrides Fields that replace the defaults, such as {value: '...'}.
 */
async function addPhone( page, overrides = {} ) {
	await addValue( page, { name: 'phone', type: 'Short text', value: '555 0100', label: 'Phone', description: 'The office phone number.', ...overrides } );
}

/**
 * Fails when axe finds a serious or critical problem inside the page's content area.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectAccessible( page ) {
	const results = await new AxeBuilder( { page } ).include( '#wpbody-content .wrap' ).analyze();
	// A page that axe could not find its content in would pass with nothing checked.
	expect( results.passes.length ).toBeGreaterThan( 0 );
	const serious = results.violations.filter( ( violation ) => 'serious' === violation.impact || 'critical' === violation.impact );
	expect( serious.map( ( violation ) => violation.id + ': ' + violation.help + ' (' + violation.nodes.map( ( node ) => node.target.join( ' ' ) ).join( '; ' ) + ')' ) ).toEqual( [] );
}

/**
 * Types the value of the form, for the plain text inputs.
 *
 * @param {import('@playwright/test').Page} page   The page.
 * @param {Object}                          fields value and, for a range, valueTo.
 */
async function fillValue( page, fields ) {
	if ( undefined !== fields.value ) {
		await page.locator( '#rv-value' ).fill( fields.value );
	}
	if ( undefined !== fields.valueTo ) {
		await page.locator( '#rv-value-to' ).fill( fields.valueTo );
	}
}

/**
 * Changes a value through its edit screen.
 *
 * @param {import('@playwright/test').Page} page   The page.
 * @param {string}                          name   The value's name.
 * @param {Object}                          fields value and reason.
 */
async function editValue( page, name, fields ) {
	await openPlugin( page, { edit: name } );
	await fillValue( page, fields );
	if ( fields.reason ) {
		await page.locator( '#rv-reason' ).fill( fields.reason );
	}
	await expect( page.locator( '#rv-save' ) ).toBeEnabled();
	await page.locator( '#rv-save' ).click();
	await expect( page.locator( '.notice-success, .notice-info' ) ).toBeVisible();
	await settled( page );
}

/**
 * Presses Tab until the element with an id has the focus.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          id   The element's id.
 * @param {number}                          most How many presses to try.
 */
async function tabTo( page, id, most = 300 ) {
	for ( let press = 0; press < most; press++ ) {
		await page.keyboard.press( 'Tab' );
		if ( id === await page.evaluate( () => document.activeElement && document.activeElement.id ) ) {
			return;
		}
	}
	throw new Error( 'Tab never reached #' + id );
}

/**
 * Checks, at common window widths, that no button in a table reaches past the edge of its cell.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          table The table's CSS selector.
 */
async function expectButtonsInsideCells( page, table ) {
	for ( const width of [ 800, 961, 1024, 1280, 1366, 1440, 1920 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		const overhangs = await page.locator( table + ' td .button' ).evaluateAll( ( buttons ) => buttons.map(
			( button ) => button.getBoundingClientRect().right - button.closest( 'td' ).getBoundingClientRect().right
		) );
		// A table without buttons would pass with nothing checked.
		expect( overhangs.length ).toBeGreaterThan( 0 );
		expect( Math.max( ...overhangs ), table + ' at a width of ' + width ).toBeLessThanOrEqual( 0 );
	}
}

module.exports = { test, expect, wp, resetSite, seedSite, adminUrl, openPlugin, settled, addValue, addPhone, expectAccessible, expectButtonsInsideCells, editValue, fillValue, tabTo, ORIGIN };

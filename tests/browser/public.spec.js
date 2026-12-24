/**
 * Browser tests for what visitors see: a value on a public page, an unknown name, brackets in a value, and the price and
 * coupon shortcodes, which must never show a coupon's code.
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const { test, expect, resetSite, seedSite, addValue } = require( './helpers' );

test.beforeEach( () => {
	resetSite();
} );

test.describe( 'A value on a public page', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	/**
	 * When a visitor opens a page that uses a name that no value has, the page should show nothing in its place and no warning.
	 *
	 * Rule under test: "An unknown name shows nothing to visitors."
	 */
	test( 'When the name is unknown, a visitor should see nothing in its place', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'page' );

		// Act.
		await page.goto( made.page_url );

		// Assert.
		await expect( page.locator( '.rv-test-phone' ) ).toHaveText( '' );
		await expect( page.locator( '.reusable-values-warning' ) ).toHaveCount( 0 );
		await expect( page.locator( 'body' ) ).not.toContainText( 'reusable_value' );
	} );
} );

test.describe( 'A value on a public page, seen by a manager', () => {
	/**
	 * When a manager opens a page that uses an unknown name, the page should show a short warning in its place.
	 *
	 * Rule under test: "People who can manage values see a short warning in its place."
	 */
	test( 'When the name is unknown, a manager should see a warning', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'page' );

		// Act.
		await page.goto( made.page_url );

		// Assert.
		await expect( page.locator( '.rv-test-phone .reusable-values-warning' ) ).toBeVisible();
	} );

	/**
	 * When a value's text holds square brackets, the page should show them as text and not run any shortcode.
	 *
	 * Rule under test: "Square brackets in output are encoded, so a value can never cause another plugin's shortcode to run."
	 */
	test( 'When a value holds a shortcode, the page should show it as text', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'page' );
		await addValue( page, { name: 'phone', type: 'Short text', value: '[year] and [gallery ids="1"]', label: 'Phone', description: 'The office phone number.' } );

		// Act.
		await page.goto( made.page_url );

		// Assert.
		await expect( page.locator( '.rv-test-phone' ) ).toHaveText( '[year] and [gallery ids="1"]' );
		await expect( page.locator( '.rv-test-phone .gallery' ) ).toHaveCount( 0 );
	} );
} );

test.describe( 'The price and coupon shortcodes', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	/**
	 * When a visitor opens a page with a product's price and a coupon's discount, the page should show both and never the coupon's code.
	 *
	 * Rule under test: "A coupon's code is absent from the public pages."
	 */
	test( 'When a visitor opens the prices page, it should show the price and the discount and not the coupon code', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'store' );

		// Act.
		await page.goto( made.prices_url );

		// Assert.
		await expect( page.locator( '.rv-test-price' ) ).toContainText( '10' );
		await expect( page.locator( '.rv-test-discount' ) ).toContainText( '5' );
		const html = await page.content();
		expect( html ).not.toContain( 'spring-test' );
	} );
} );

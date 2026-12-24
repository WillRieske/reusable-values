/**
 * Browser tests for WooCommerce: products and coupons are saved through WooCommerce's own screens, and the history and
 * the Store tab must show what changed and who changed it.
 *
 * These tests need WooCommerce, and so they always run: a missing WooCommerce makes them fail, never skip.
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const { AxeBuilder } = require( '@axe-core/playwright' );
const { test, expect, resetSite, seedSite, openPlugin, settled } = require( './helpers' );

test.beforeEach( () => {
	resetSite();
} );

/**
 * Opens the history of one item and waits for the page to settle.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          item The item, such as "product:12".
 */
async function openHistoryOf( page, item ) {
	await openPlugin( page, { tab: 'history', item } );
}

/**
 * Gives the history rows that are about one field.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          field The field's label, such as "Regular price".
 * @return {import('@playwright/test').Locator} The rows.
 */
function rowsOfField( page, field ) {
	return page.locator( 'table.rv-history tbody tr' ).filter( { has: page.locator( 'td:nth-child(3)', { hasText: new RegExp( '^' + field + '$' ) } ) } );
}

test.describe( 'Products saved on the edit screen', () => {
	/**
	 * When a new product is published and then its price is changed, the page should show no blank first entry in the history, and then the old and new price and the person's name.
	 *
	 * Rule under test: "a new product has no blank first entry"; the history records the old and new values and who changed them.
	 */
	test( 'When a new product is published and then repriced, the history should record the old and new price and the person', async ( { page } ) => {
		// Arrange.
		await page.goto( '/wp-admin/post-new.php?post_type=product' );
		await page.locator( '#title' ).fill( 'Browser test widget' );
		await page.locator( '#_regular_price' ).fill( '10' );

		// Act. Publish the new product.
		await page.locator( '#publish' ).click();
		await expect( page.locator( '.notice-success', { hasText: 'Product published' } ) ).toBeVisible();
		const id = new URL( page.url() ).searchParams.get( 'post' );
		expect( id ).toMatch( /^\d+$/ );
		await settled( page );

		// Assert. WordPress publishes a placeholder before WooCommerce saves the price, and the history must not show that placeholder as a
		// price that changed from blank. It holds the one baseline entry, which has nothing before it.
		await openHistoryOf( page, 'product:' + id );
		const first = rowsOfField( page, 'Regular price' );
		await expect( first ).toHaveCount( 1 );
		await expect( first.locator( 'td:nth-child(4)' ) ).toHaveText( '(none)' );
		await expect( first.locator( 'td:nth-child(5)' ) ).toContainText( '10' );
		await expect( first.locator( 'td:nth-child(6)' ) ).toContainText( 'First values recorded' );

		// Act. Change the price on the edit screen.
		await page.goto( '/wp-admin/post.php?post=' + id + '&action=edit' );
		await page.locator( '#_regular_price' ).fill( '12' );
		await page.locator( '#publish' ).click();
		await expect( page.locator( '.notice-success', { hasText: 'Product updated' } ) ).toBeVisible();
		await settled( page );

		// Assert.
		await openHistoryOf( page, 'product:' + id );
		await expect( rowsOfField( page, 'Regular price' ) ).toHaveCount( 2 );
		const price = rowsOfField( page, 'Regular price' ).first();
		await expect( price.locator( 'td:nth-child(4)' ) ).toContainText( '10' );
		await expect( price.locator( 'td:nth-child(5)' ) ).toContainText( '12' );
		await expect( price.locator( 'td:nth-child(6)' ) ).toContainText( 'WooCommerce save' );
		await expect( price.locator( 'td:nth-child(7)' ) ).toContainText( 'admin' );
		await expect( page.locator( 'table.rv-history' ) ).toContainText( 'Browser test widget' );
	} );

	/**
	 * When a coupon's amount is changed on the coupon's edit screen, the page should show the old and new amount and the person's name in the history, and never the code.
	 *
	 * Rule under test: the history records the old and new values and who changed them; coupon codes stay out of it.
	 */
	test( 'When a coupon amount is changed, the history should record it without the code', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'store' );
		await openPlugin( page, { tab: 'history' } );
		await page.goto( '/wp-admin/post.php?post=' + made.coupon + '&action=edit' );
		await page.locator( '#coupon_amount' ).fill( '7' );

		// Act.
		await page.locator( '#publish' ).click();
		await expect( page.locator( '.notice-success', { hasText: 'Coupon updated' } ) ).toBeVisible();
		await settled( page );

		// Assert.
		await openHistoryOf( page, 'coupon:' + made.coupon );
		const amount = rowsOfField( page, 'Amount' ).first();
		await expect( amount ).toBeVisible();
		await expect( amount.locator( 'td:nth-child(4)' ) ).toContainText( '5' );
		await expect( amount.locator( 'td:nth-child(5)' ) ).toContainText( '7' );
		await expect( amount.locator( 'td:nth-child(7)' ) ).toContainText( 'admin' );
		await expect( page.locator( 'table.rv-history' ) ).not.toContainText( 'spring-test' );
	} );

	/**
	 * When a product's price is changed with Quick Edit, the page should show the old and new price and the person's name in the history.
	 *
	 * Rule under test: "the admin saves called WooCommerce's own save functions rather than clicking through a browser. The browser tests cover that."
	 */
	test( 'When a price is changed with Quick Edit, the history should record it', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'store' );
		await page.goto( '/wp-admin/edit.php?post_type=product' );
		const row = page.locator( '#post-' + made.product_quick );
		await row.hover();

		// Act.
		await row.locator( '.editinline' ).click();
		const editor = page.locator( '#edit-' + made.product_quick );
		await editor.locator( 'input[name="_regular_price"]' ).fill( '25' );
		await editor.getByRole( 'button', { name: 'Update' } ).click();
		await expect( editor ).toBeHidden();
		await settled( page );

		// Assert.
		await openHistoryOf( page, 'product:' + made.product_quick );
		const price = rowsOfField( page, 'Regular price' ).first();
		await expect( price ).toBeVisible();
		await expect( price.locator( 'td:nth-child(4)' ) ).toContainText( '20' );
		await expect( price.locator( 'td:nth-child(5)' ) ).toContainText( '25' );
		await expect( price.locator( 'td:nth-child(7)' ) ).toContainText( 'admin' );
	} );
} );

test.describe( 'The Store tab', () => {
	/**
	 * When the Store tab is opened, the page should list the products and the coupon with their values, and axe should find no serious or critical problem.
	 *
	 * Rule under test: "WooCommerce: the read-only rows"; "The form and tables work by keyboard and screen reader."
	 */
	test( 'When the Store tab is opened, it should list the items and have no serious accessibility problem', async ( { page } ) => {
		// Arrange.
		seedSite( 'store' );

		// Act.
		await openPlugin( page, { tab: 'woocommerce' } );

		// Assert.
		await expect( page.locator( 'table.rv-store' ) ).toContainText( 'Test widget' );
		await expect( page.locator( 'table.rv-store' ) ).toContainText( 'Test gadget' );
		const results = await new AxeBuilder( { page } ).include( '#wpbody-content .wrap' ).analyze();
		expect( results.passes.length ).toBeGreaterThan( 0 );
		const serious = results.violations.filter( ( violation ) => 'serious' === violation.impact || 'critical' === violation.impact );
		expect( serious.map( ( violation ) => violation.id + ': ' + violation.help ) ).toEqual( [] );
	} );
} );

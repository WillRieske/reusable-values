/**
 * Browser tests for the Values tab: adding and editing a value, the form's checks, the formatted editor, the delete
 * window, the help link, the copy button, use by keyboard, and accessibility.
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const { test, expect, resetSite, seedSite, openPlugin, settled, addPhone, editValue, tabTo, expectAccessible, expectButtonsInsideCells } = require( './helpers' );

test.beforeEach( () => {
	resetSite();
} );

test.describe( 'Choosing a type', () => {
	/**
	 * When the arrow keys move through the type list, the page should stay where it is, and only the Show fields button should load the fields.
	 *
	 * Rule under test: "Choose a type from the list with the arrow keys, then choose Show fields. Nothing is submitted until you do."
	 */
	test( 'When ArrowDown moves through the type list, the page should not leave until Show fields is used', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );
		let navigations = 0;
		page.on( 'framenavigated', () => {
			navigations++;
		} );

		// Act.
		await page.locator( '#rv-type' ).focus();
		await page.keyboard.press( 'ArrowDown' );
		await page.keyboard.press( 'ArrowDown' );
		await page.waitForTimeout( 500 );

		// Assert.
		expect( navigations ).toBe( 0 );
		await expect( page.locator( '#rv-form' ) ).toHaveCount( 0 );
		expect( page.url() ).not.toContain( 'type=' );
		const chosen = await page.locator( '#rv-type' ).inputValue();

		// Act.
		await page.getByRole( 'button', { name: 'Show fields' } ).click();

		// Assert.
		await expect( page.locator( '#rv-form' ) ).toHaveAttribute( 'data-type', chosen );
		expect( page.url() ).toContain( 'type=' + chosen );
	} );
} );

test.describe( 'Checking input in the form', () => {
	/**
	 * When a value is invalid, the page should show the message beside the field, mark the field, and disable Save; when it is corrected, Save should work again.
	 *
	 * Rule under test: "The message sits beside the field... Save stays disabled until every field is valid."
	 */
	test( 'When a whole number is invalid, the page should show the message beside it and disable Save until it is corrected', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-name' ).fill( 'processing-days' );
		await page.locator( '#rv-type' ).selectOption( { label: 'Whole number' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();
		await page.locator( '#rv-label' ).fill( 'Processing days' );
		await page.locator( '#rv-description' ).fill( 'Days to process an order.' );

		// Act.
		await page.locator( '#rv-value' ).fill( 'twelve' );
		await page.locator( '#rv-label' ).focus();

		// Assert.
		await expect( page.locator( '#rv-value-error' ) ).not.toBeEmpty();
		await expect( page.locator( '#rv-value' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		const describedBy = ( await page.locator( '#rv-value' ).getAttribute( 'aria-describedby' ) ) || '';
		expect( describedBy.split( ' ' ) ).toContain( 'rv-value-error' );
		await expect( page.locator( '#rv-save' ) ).toBeDisabled();

		// Act.
		await page.locator( '#rv-value' ).fill( '12' );

		// Assert.
		await expect( page.locator( '#rv-value-error' ) ).toBeEmpty();
		await expect( page.locator( '#rv-value' ) ).not.toHaveAttribute( 'aria-invalid', 'true' );
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();
	} );

	/**
	 * When required fields are empty, the page should say beside the Save button which ones, and stop saying it as they are filled in.
	 *
	 * Rule under test: "Beside Save, the page names the fields that are still empty and the ones to correct."
	 */
	test( 'When required fields are empty or wrong, the page should name them beside Save until Save works', async ( { page } ) => {
		// Arrange.
		const status = page.locator( '#rv-save-status' );
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-type' ).selectOption( { label: 'Whole number' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();

		// Assert.
		await expect( page.locator( '#rv-save' ) ).toBeDisabled();
		await expect( status ).toHaveText( 'Still needed: Name, Value, Label, Description.' );

		// Act.
		await page.locator( '#rv-name' ).fill( 'Processing Days' );
		await page.locator( '#rv-value' ).fill( '10' );
		await page.locator( '#rv-label' ).fill( 'Processing days' );

		// Assert.
		await expect( status ).toHaveText( 'Still needed: Description. To correct: Name.' );

		// Act.
		await page.locator( '#rv-name' ).fill( 'processing-days' );
		await page.locator( '#rv-description' ).fill( 'Days to process an order.' );

		// Assert.
		await expect( status ).toBeEmpty();
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();
	} );

	/**
	 * When the label or the description is too long, the page should show the message beside it and disable Save, without a trip to the server.
	 *
	 * Rule under test: "Save stays disabled until every field is valid."
	 */
	test( 'When the label or the description is too long, the page should show the message and disable Save until it is shortened', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-name' ).fill( 'phone' );
		await page.locator( '#rv-type' ).selectOption( { label: 'Short text' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();
		await page.locator( '#rv-value' ).fill( '555 0100' );
		await page.locator( '#rv-label' ).fill( 'Phone' );
		await page.locator( '#rv-description' ).fill( 'The phone number.' );
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();

		// Act.
		await page.locator( '#rv-description' ).fill( 'a'.repeat( 1001 ) );
		await page.locator( '#rv-label' ).fill( 'b'.repeat( 201 ) );

		// Assert.
		await expect( page.locator( '#rv-description-error' ) ).toContainText( '1,000 characters' );
		await expect( page.locator( '#rv-label-error' ) ).toContainText( '200 characters' );
		await expect( page.locator( '#rv-save' ) ).toBeDisabled();

		// Act. Two hundred emoji are two hundred characters, though each takes two UTF-16 units.
		await page.locator( '#rv-description' ).fill( 'a'.repeat( 1000 ) );
		await page.locator( '#rv-label' ).fill( String.fromCodePoint( 0x1F600 ).repeat( 200 ) );

		// Assert.
		await expect( page.locator( '#rv-description-error' ) ).toBeEmpty();
		await expect( page.locator( '#rv-label-error' ) ).toBeEmpty();
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();

		// Act. A line break is one character here, and the server counts it as one when the browser posts it as two: exactly 1,000 saves.
		await page.locator( '#rv-description' ).fill( 'a\n'.repeat( 499 ) + 'ab' );

		// Assert.
		await expect( page.locator( '#rv-description-error' ) ).toBeEmpty();
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();

		// Act.
		await page.locator( '#rv-save' ).click();

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		await expect( page.locator( '.notice-error, .rv-error:not(:empty)' ) ).toHaveCount( 0 );
	} );

	/**
	 * When someone types in a field with an error, the screen reader should hear the message once, not on every key press.
	 *
	 * Rule under test: "Errors are announced and tied to their fields."
	 */
	test( 'When a wrong value is typed, the page should announce its message once', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-name' ).fill( 'processing-days' );
		await page.locator( '#rv-type' ).selectOption( { label: 'Whole number' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();
		await expect( page.locator( '#rv-value' ) ).toBeVisible();
		await expect( page.locator( '#a11y-speak-polite' ) ).toBeAttached();
		// WordPress's announcer writes each message into its live region, so the test records what is written there.
		await page.evaluate( () => {
			window.rvSpoken = [];
			const region = document.getElementById( 'a11y-speak-polite' );
			new MutationObserver( () => {
				const text = region.textContent.trim();
				if ( text ) {
					window.rvSpoken.push( text );
				}
			} ).observe( region, { childList: true, characterData: true, subtree: true } );
		} );

		// Act.
		await page.locator( '#rv-value' ).pressSequentially( 'twelve' );

		// Assert.
		await expect( page.locator( '#rv-value-error' ) ).not.toBeEmpty();
		const message = await page.locator( '#rv-value-error' ).innerText();
		await page.waitForTimeout( 500 );
		expect( await page.evaluate( () => window.rvSpoken ) ).toEqual( [ message ] );

		// Act.
		await page.locator( '#rv-value' ).fill( '12' );
		await page.locator( '#rv-value' ).fill( 'x' );

		// Assert. A message that went away and came back is announced again.
		await page.waitForTimeout( 500 );
		expect( await page.evaluate( () => window.rvSpoken ) ).toEqual( [ message, message ] );
	} );

	/**
	 * When a name is not a valid name, the page should show the message beside the name and disable Save.
	 *
	 * Rule under test: "Names use lowercase letters, digits and hyphens, starting with a letter."
	 */
	test( 'When the name is invalid, the page should tie the message to the name field and disable Save', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-name' ).fill( 'phone' );
		await page.locator( '#rv-type' ).selectOption( { label: 'Short text' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();
		await page.locator( '#rv-value' ).fill( '555 0100' );
		await page.locator( '#rv-label' ).fill( 'Phone' );
		await page.locator( '#rv-description' ).fill( 'The phone number.' );
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();

		// Act.
		await page.locator( '#rv-name' ).fill( 'Bad Name!' );
		await page.locator( '#rv-value' ).focus();

		// Assert.
		await expect( page.locator( '#rv-name-error' ) ).not.toBeEmpty();
		await expect( page.locator( '#rv-name' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		const describedBy = ( await page.locator( '#rv-name' ).getAttribute( 'aria-describedby' ) ) || '';
		expect( describedBy.split( ' ' ) ).toContain( 'rv-name-error' );
		await expect( page.locator( '#rv-save' ) ).toBeDisabled();

		// Act.
		await page.locator( '#rv-name' ).fill( 'phone' );

		// Assert.
		await expect( page.locator( '#rv-name-error' ) ).toBeEmpty();
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();
	} );

	/**
	 * When a form is sent with invalid data although Save was never enabled, the page should come back with the server's refusal, and nothing should be stored.
	 *
	 * Rule under test: "On the server, on every write... the browser's can be bypassed."
	 */
	test( 'When invalid data is sent by script, the server should still refuse it', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-name' ).fill( 'processing-days' );
		await page.locator( '#rv-type' ).selectOption( { label: 'Whole number' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();
		await page.locator( '#rv-value' ).fill( 'twelve' );
		await page.locator( '#rv-label' ).fill( 'Processing days' );
		await page.locator( '#rv-description' ).fill( 'Days to process an order.' );
		await expect( page.locator( '#rv-save' ) ).toBeDisabled();

		// Act. Calling the form's own submit skips the page's checks, as a script that posts the form would.
		await Promise.all( [
			page.waitForNavigation(),
			page.evaluate( () => {
				const save = document.getElementById( 'rv-save' );
				save.disabled = false;
				HTMLFormElement.prototype.submit.call( document.getElementById( 'rv-form' ) );
			} ),
		] );
		await settled( page );

		// Assert.
		await expect( page.locator( '#rv-error-summary' ) ).toContainText( 'The value was not saved.' );
		await expect( page.locator( '#rv-value-error' ) ).not.toBeEmpty();
		await openPlugin( page );
		await expect( page.locator( '.rv-empty' ) ).toContainText( 'There are no values yet.' );
	} );
} );

test.describe( 'Adding and editing a value', () => {
	/**
	 * When a value is added and then edited, the page should list it, and a public page that uses it should show each version.
	 *
	 * Rule under test: "You change a value here once, and every page that shows it changes too."
	 */
	test( 'When a value is added and edited, a public page should show the change', async ( { page } ) => {
		// Arrange.
		const made = seedSite( 'page' );

		// Act.
		await addPhone( page );

		// Assert.
		await openPlugin( page );
		await expect( page.locator( 'tr[data-name="phone"]' ) ).toContainText( '555 0100' );
		await page.goto( made.page_url );
		await expect( page.locator( '.rv-test-phone' ) ).toHaveText( '555 0100' );

		// Act.
		await editValue( page, 'phone', { value: '555 0199', reason: 'New number' } );

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The value was saved.' );
		await page.goto( made.page_url );
		await expect( page.locator( '.rv-test-phone' ) ).toHaveText( '555 0199' );
	} );

	/**
	 * When a formatted text is typed in the editor and made bold, the page should save it and a public page should show the bold text.
	 *
	 * Rule under test: "The formatted-text editor offers only bold, italic, link, bullet list and numbered list."
	 */
	test( 'When text is typed and made bold in the editor, a public page should show it in bold', async ( { page, allowedProblems } ) => {
		// Arrange. WordPress's own TinyMCE script asks for an unload handler, which Chrome's default policy refuses and logs. The plugin has no part in it.
		allowedProblems.push( /Permissions policy violation: unload is not allowed in this document\. at .*tinymce\.min\.js/ );
		const made = seedSite( 'page' );
		await openPlugin( page, { add: '1' } );
		await page.locator( '#rv-name' ).fill( 'phone' );
		await page.locator( '#rv-type' ).selectOption( { label: 'Formatted text' } );
		await page.getByRole( 'button', { name: 'Show fields' } ).click();
		await page.locator( '#rv-label' ).fill( 'Phone' );
		await page.locator( '#rv-description' ).fill( 'The office phone number.' );

		// Act.
		const editor = page.frameLocator( '#rv-value_ifr' ).locator( 'body' );
		await editor.click();
		await page.getByRole( 'button', { name: 'Bold' } ).click();
		await page.keyboard.type( 'Call 555 0100' );
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();
		await page.locator( '#rv-save' ).click();

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The value was added.' );
		await settled( page );
		await page.goto( made.page_url );
		await expect( page.locator( '.rv-test-phone strong' ) ).toHaveText( 'Call 555 0100' );
	} );
} );

test.describe( 'The delete window', () => {
	/**
	 * Adds a value and opens its edit screen once the search for where it is used has finished.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 */
	async function openEdit( page ) {
		await addPhone( page );
		await openPlugin( page, { edit: 'phone' } );
		await expect( page.locator( '#rv-delete' ) ).toBeEnabled();
	}

	/**
	 * When Delete is chosen, the page should open the window with the focus on Cancel; Cancel should close it, delete nothing and return the focus.
	 *
	 * Rule under test: "Cancel has the focus"; the window cancels without deleting.
	 */
	test( 'When Cancel is chosen, the window should close, the value should stay and the focus should return', async ( { page } ) => {
		// Arrange.
		await openEdit( page );

		// Act.
		await page.locator( '#rv-delete' ).click();

		// Assert.
		await expect( page.locator( '#rv-delete-dialog' ) ).toBeVisible();
		await expect( page.locator( '#rv-delete-cancel' ) ).toBeFocused();
		await expect( page.locator( '#rv-delete-dialog' ) ).toContainText( 'Phone' );
		await expect( page.locator( '#rv-delete-dialog' ) ).toContainText( '555 0100' );

		// Act.
		await page.locator( '#rv-delete-cancel' ).click();

		// Assert.
		await expect( page.locator( '#rv-delete-dialog' ) ).toBeHidden();
		await expect( page.locator( '#rv-delete' ) ).toBeFocused();
		await openPlugin( page );
		await expect( page.locator( 'tr[data-name="phone"]' ) ).toBeVisible();
	} );

	/**
	 * When Escape is pressed in the window, the page should close it, delete nothing and return the focus.
	 *
	 * Rule under test: "Escape cancels."
	 */
	test( 'When Escape is pressed, the window should close, the value should stay and the focus should return', async ( { page } ) => {
		// Arrange.
		await openEdit( page );
		await page.locator( '#rv-delete' ).click();
		await expect( page.locator( '#rv-delete-dialog' ) ).toBeVisible();

		// Act.
		await page.keyboard.press( 'Escape' );

		// Assert.
		await expect( page.locator( '#rv-delete-dialog' ) ).toBeHidden();
		await expect( page.locator( '#rv-delete' ) ).toBeFocused();
		await openPlugin( page );
		await expect( page.locator( 'tr[data-name="phone"]' ) ).toBeVisible();
	} );

	/**
	 * When Delete value is chosen in the window, the value should be deleted and the page should say its history is kept.
	 *
	 * Rule under test: "Delete always opens a confirmation popup... The buttons are Delete value and Cancel."
	 */
	test( 'When Delete value is chosen, the value should be deleted', async ( { page } ) => {
		// Arrange.
		await openEdit( page );
		await page.locator( '#rv-delete' ).click();
		await page.locator( '#rv-delete-reason-text' ).fill( 'Not needed' );

		// Act.
		await page.getByRole( 'button', { name: 'Delete value' } ).click();

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The value was deleted.' );
		await settled( page );
		await expect( page.locator( 'tr[data-name="phone"]' ) ).toHaveCount( 0 );
		await openPlugin( page, { tab: 'history' } );
		await expect( page.locator( 'table.rv-history' ) ).toContainText( 'Not needed' );
	} );

	/**
	 * When a page uses the value, the page should keep Delete disabled with the reason, and list the page that uses it.
	 *
	 * Rule under test: "A value found in use can't be deleted."
	 */
	test( 'When a page uses the value, Delete should be disabled and the page should be listed', async ( { page } ) => {
		// Arrange.
		seedSite( 'page' );
		await addPhone( page );

		// Act.
		await openPlugin( page, { edit: 'phone' } );

		// Assert.
		await expect( page.locator( '#rv-usage-list' ) ).toContainText( 'Contact us' );
		await expect( page.locator( '#rv-usage-status' ) ).toContainText( 'This value is used in:' );
		await expect( page.locator( '#rv-delete' ) ).toBeDisabled();
		await expect( page.locator( '#rv-delete-reason' ) ).toHaveText( 'Delete is disabled while the list above is not empty.' );
		await expect( page.locator( '#rv-usage-list a' ) ).toHaveAttribute( 'href', /post=\d+/ );
	} );

	/**
	 * When the search for where a value is used succeeds, the page should not show Try again.
	 *
	 * Rule under test: Try again is offered only after a failed search.
	 */
	test( 'When the search succeeds, Try again should stay hidden', async ( { page } ) => {
		// Arrange.
		await addPhone( page );

		// Act.
		await openPlugin( page, { edit: 'phone' } );

		// Assert.
		await expect( page.locator( '#rv-usage-status' ) ).toHaveText( 'Nothing uses this value.' );
		await expect( page.getByRole( 'button', { name: 'Try again' } ) ).toBeHidden();
	} );

	/**
	 * When the search for where a value is used fails, the page should say so, keep Delete disabled, and Try again should search again.
	 *
	 * Rule under test: "Delete stays disabled until then"; a failed search never allows a delete.
	 */
	test( 'When the search fails, Try again should search again and then enable Delete', async ( { page, allowedProblems } ) => {
		// Arrange. The first search is answered with a server error. The page's other requests go through.
		allowedProblems.push( /^console error: Failed to load resource: the server responded with a status of 500 .* at .*admin-ajax\.php$/, /^error response: 500 .*admin-ajax\.php$/ );
		await addPhone( page );
		let failures = 0;
		await page.route( '**/admin-ajax.php', async ( route ) => {
			const body = route.request().postData() || '';
			if ( body.includes( 'reusable_values_usage' ) && 0 === failures ) {
				failures++;
				await route.fulfill( { status: 500, contentType: 'application/json', body: JSON.stringify( { message: 'The search for where this value is used failed.' } ) } );
				return;
			}
			await route.continue();
		} );

		// Act.
		await page.goto( '/wp-admin/admin.php?page=reusable-values&edit=phone' );

		// Assert.
		await expect( page.locator( '#rv-usage-status' ) ).toContainText( 'The search for where this value is used failed.' );
		await expect( page.locator( '#rv-usage-retry' ) ).toBeVisible();
		await expect( page.locator( '#rv-delete' ) ).toBeDisabled();
		await expect( page.locator( '#rv-delete-reason' ) ).toHaveText( 'Delete is disabled because the search failed.' );

		// Act.
		await page.locator( '#rv-usage-retry' ).click();

		// Assert.
		await expect( page.locator( '#rv-usage-status' ) ).toHaveText( 'Nothing uses this value.' );
		await expect( page.locator( '#rv-usage-retry' ) ).toBeHidden();
		await expect( page.locator( '#rv-delete' ) ).toBeEnabled();
		expect( failures ).toBe( 1 );
		await settled( page );
	} );
} );

test.describe( 'The help link and the copy button', () => {
	/**
	 * When the How reusable values work link is chosen, the page should open WordPress's Help tab at the first section.
	 *
	 * Rule under test: "A How reusable values work link beside the heading opens that tab."
	 */
	test( 'When the help link is chosen, the Help tab should open', async ( { page } ) => {
		// Arrange.
		await openPlugin( page );

		// Act.
		await page.getByRole( 'link', { name: 'How reusable values work' } ).click();

		// Assert.
		await expect( page.locator( '#contextual-help-link' ) ).toHaveAttribute( 'aria-expanded', 'true' );
		await expect( page.locator( '#tab-panel-reusable-values-what-this-page-does' ) ).toBeVisible();
		await expect( page.locator( '#tab-panel-reusable-values-what-this-page-does' ) ).toContainText( 'Reusable Values keeps text and numbers' );
		// WordPress moves the focus to the panel when it has finished opening. The plugin then moves it on to the first section link.
		await expect( page.locator( '#tab-link-reusable-values-what-this-page-does a' ) ).toBeFocused();
	} );

	/**
	 * When Copy shortcode is chosen, the page should put the value's shortcode on the clipboard and announce "Copied".
	 *
	 * Rule under test: "A button that copies the shortcode"; changes are announced.
	 */
	test( 'When Copy shortcode is chosen, the clipboard should hold the shortcode and Copied should be announced', async ( { page } ) => {
		// Arrange.
		await addPhone( page );
		await openPlugin( page );

		// Act.
		await page.getByRole( 'button', { name: 'Copy shortcode phone' } ).click();

		// Assert.
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText( 'Copied' );
		const copied = await page.evaluate( () => navigator.clipboard.readText() );
		expect( copied ).toBe( '[reusable_value name="phone"]' );
	} );
} );

test.describe( 'Use by keyboard', () => {
	/**
	 * When the add form is used with the keyboard alone, the page should let a person choose the type, fill every field and save.
	 *
	 * Rule under test: "The form and tables work by keyboard and screen reader."
	 */
	test( 'When only the keyboard is used, a value should be added', async ( { page } ) => {
		// Arrange.
		await openPlugin( page, { add: '1' } );

		// Act. Name and type.
		await tabTo( page, 'rv-name' );
		await page.keyboard.type( 'shop-note' );
		await tabTo( page, 'rv-type' );
		await page.keyboard.press( 'ArrowDown' );
		await page.keyboard.press( 'ArrowDown' );
		const chosen = await page.locator( '#rv-type' ).inputValue();
		expect( chosen ).toBe( 'short-text' );
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'button', { name: 'Show fields' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '#rv-form' ) ).toHaveAttribute( 'data-type', chosen );

		// Act. The fields of the type.
		await tabTo( page, 'rv-value' );
		await page.keyboard.type( 'Open every day' );
		await tabTo( page, 'rv-label' );
		await page.keyboard.type( 'Shop note' );
		await tabTo( page, 'rv-description' );
		await page.keyboard.type( 'When the shop is open.' );
		await tabTo( page, 'rv-reason' );
		await page.keyboard.type( 'First version' );
		await tabTo( page, 'rv-save' );
		await expect( page.locator( '#rv-save' ) ).toBeEnabled();
		await page.keyboard.press( 'Enter' );

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The value was added.' );
		await settled( page );
		await expect( page.locator( 'tr[data-name="shop-note"]' ) ).toContainText( 'Open every day' );
	} );
} );

test.describe( 'Layout of the Values tab', () => {
	/**
	 * When the Values tab is opened, Add value should sit level with Search values, and the copy buttons should stay inside the table.
	 */
	test( 'When the Values tab is opened, its buttons should line up and stay inside the table', async ( { page } ) => {
		// Arrange.
		await addPhone( page );

		// Act.
		await openPlugin( page );

		// Assert.
		const search = await page.getByRole( 'button', { name: 'Search values' } ).boundingBox();
		const add = await page.getByRole( 'link', { name: 'Add value' } ).boundingBox();
		expect( add.y ).toBeCloseTo( search.y, 0 );
		expect( add.height ).toBeCloseTo( search.height, 0 );
		await expectButtonsInsideCells( page, 'table.rv-values' );
	} );
} );

test.describe( 'Accessibility of the Values tab', () => {
	/**
	 * When the list, the add form and the edit screen are opened, the page should hold no serious or critical accessibility problem that axe finds in its content.
	 *
	 * Rule under test: "The form and tables work by keyboard and screen reader. Errors are announced and tied to their fields."
	 */
	test( 'When the list, the add form and the edit screen are opened, they should have no serious accessibility problem', async ( { page } ) => {
		// Arrange.
		seedSite( 'page' );
		await addPhone( page );

		// Act and assert, screen by screen.
		await openPlugin( page );
		await expectAccessible( page );

		await openPlugin( page, { add: '1' } );
		await expectAccessible( page );

		await openPlugin( page, { add: '1', name: 'processing-days', type: 'whole-number' } );
		await page.locator( '#rv-value' ).fill( 'twelve' );
		await page.locator( '#rv-label' ).focus();
		await expectAccessible( page );

		await openPlugin( page, { edit: 'phone' } );
		await expectAccessible( page );
	} );
} );

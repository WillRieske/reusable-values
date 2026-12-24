/**
 * Browser tests for the History tab and the Backup tab: filtering, restoring an earlier value, the CSV file, and the
 * backup file's download, upload, preview and restore.
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { AxeBuilder } = require( '@axe-core/playwright' );
const { test, expect, resetSite, openPlugin, settled, addValue, editValue } = require( './helpers' );

const DOWNLOADS = path.join( __dirname, '..', '..', 'test-results', 'downloads' );

test.beforeEach( () => {
	resetSite();
	fs.mkdirSync( DOWNLOADS, { recursive: true } );
} );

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
 * Makes the two values the history tests use, and changes the phone number twice.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function makeHistory( page ) {
	await addValue( page, { name: 'phone', type: 'Short text', value: '555 0100', label: 'Phone', description: 'The office phone number.' } );
	await addValue( page, { name: 'prep-hours', type: 'Whole number', value: '12', label: 'Prep hours', description: 'Hours of preparation.' } );
	await editValue( page, 'phone', { value: '555 0150', reason: 'Second number' } );
	await editValue( page, 'phone', { value: '555 0199', reason: 'Third number' } );
}

test.describe( 'Filtering the history', () => {
	/**
	 * When the item filter is set to one value, the page should list only that value's entries, and Clear filters should list all again.
	 *
	 * Rule under test: "It can be narrowed by source, item, kind of change, person and dates."
	 */
	test( 'When the filter names one value, the page should list only its entries', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );
		await openPlugin( page, { tab: 'history' } );
		const all = await page.locator( 'table.rv-history tbody tr' ).count();
		expect( all ).toBeGreaterThanOrEqual( 8 );
		await expect( page.locator( 'table.rv-history' ) ).toContainText( 'Prep hours' );

		// Act.
		await page.locator( 'select[name="item"]' ).selectOption( 'value:phone' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await settled( page );

		// Assert.
		const rows = page.locator( 'table.rv-history tbody tr' );
		expect( await rows.count() ).toBeLessThan( all );
		await expect( page.locator( 'table.rv-history' ) ).not.toContainText( 'Prep hours' );
		await expect( page.locator( 'table.rv-history' ) ).toContainText( 'Third number' );

		// Act.
		await page.getByRole( 'link', { name: 'Clear filters' } ).click();
		await settled( page );

		// Assert.
		await expect( page.locator( 'table.rv-history tbody tr' ) ).toHaveCount( all );
	} );

	/**
	 * When the kind of change is set to Edited, the page should list only edits, by the person who made them.
	 *
	 * Rule under test: "It can be narrowed by source, item, kind of change, person and dates."
	 */
	test( 'When the filter names a kind of change and a person, the page should list only those entries', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );
		await openPlugin( page, { tab: 'history' } );

		// Act.
		await page.locator( 'select[name="type"]' ).selectOption( 'Edit' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await settled( page );

		// Assert.
		const rows = page.locator( 'table.rv-history tbody tr' );
		expect( await rows.count() ).toBeGreaterThanOrEqual( 2 );
		for ( const cell of await rows.locator( 'td:nth-child(6)' ).allTextContents() ) {
			expect( cell ).toContain( 'Edited' );
		}
		await expect( page.locator( 'table.rv-history' ) ).toContainText( 'admin' );

		// Act.
		const user = await page.locator( 'select[name="user"] option', { hasText: 'admin' } ).first().getAttribute( 'value' );
		await page.locator( 'select[name="user"]' ).selectOption( user );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await settled( page );

		// Assert.
		expect( await page.locator( 'table.rv-history tbody tr' ).count() ).toBeGreaterThanOrEqual( 2 );

		// Act. A person with no entries gives an empty list.
		await page.locator( 'select[name="user"]' ).selectOption( '0' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await settled( page );

		// Assert.
		await expect( page.locator( '.rv-empty' ) ).toContainText( 'No entries match.' );
	} );
} );

test.describe( 'Restoring an earlier value', () => {
	/**
	 * When an earlier value is restored from the history, the page should ask for confirmation, then show the earlier value on the edit screen and record the restore.
	 *
	 * Rule under test: "Choose Restore this value. A confirmation page shows the current value and the value to restore... the restore is saved as a new entry."
	 */
	test( 'When Restore this value is confirmed, the earlier value should come back as a new entry', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );
		await openPlugin( page, { tab: 'history', item: 'value:phone' } );
		const row = page.locator( 'table.rv-history tbody tr', { hasText: '555 0150' } ).filter( { hasText: 'Second number' } );

		// Act.
		await row.getByRole( 'link', { name: 'Restore this value' } ).click();

		// Assert.
		await expect( page.getByRole( 'heading', { name: 'Restore this value?' } ) ).toBeVisible();
		await expect( page.locator( '.rv-current-value' ) ).toContainText( '555 0199' );
		await expect( page.locator( '.rv-restore-value' ) ).toContainText( '555 0150' );

		// Act.
		await page.locator( '#rv-restore-reason' ).fill( 'Went back' );
		await page.getByRole( 'button', { name: 'Restore this value' } ).click();

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The earlier value was restored.' );
		await expect( page.locator( '#rv-value' ) ).toHaveValue( '555 0150' );
		await settled( page );
		await openPlugin( page, { tab: 'history', item: 'value:phone' } );
		await expect( page.locator( 'table.rv-history tbody tr' ).first() ).toContainText( 'Went back' );
		await expect( page.locator( 'table.rv-history tbody tr' ).first() ).toContainText( 'Restored an earlier value' );
	} );
} );

test.describe( 'Downloading the history as CSV', () => {
	/**
	 * When Download CSV is chosen, the page should send a file that starts with a byte order mark and holds the entries.
	 *
	 * Rule under test: "Download CSV saves every entry that matches the filters... The file starts with a byte order mark."
	 */
	test( 'When Download CSV is chosen, the file should hold the entries', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );
		await openPlugin( page, { tab: 'history', item: 'value:phone' } );

		// Act.
		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'link', { name: 'Download CSV' } ).click(),
		] );
		const file = path.join( DOWNLOADS, download.suggestedFilename() );
		await download.saveAs( file );

		// Assert.
		expect( download.suggestedFilename() ).toMatch( /^reusable-values-history-\d{8}-\d{6}\.csv$/ );
		const bytes = fs.readFileSync( file );
		expect( bytes.subarray( 0, 3 ).toString( 'hex' ) ).toBe( 'efbbbf' );
		const text = bytes.toString( 'utf8' );
		expect( text ).toContain( 'Time (UTC)' );
		expect( text ).toContain( '555 0199' );
		expect( text ).toContain( 'Third number' );
		expect( text ).not.toContain( 'prep-hours' );
	} );
} );

test.describe( 'The backup file', () => {
	/**
	 * Downloads the backup file through the Backup tab and keeps it in the test folder.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 * @return {Promise<string>} The path of the saved file.
	 */
	async function downloadBackup( page ) {
		await openPlugin( page, { tab: 'backup' } );
		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'button', { name: 'Download the backup file' } ).click(),
		] );
		const file = path.join( DOWNLOADS, download.suggestedFilename() );
		await download.saveAs( file );
		return file;
	}

	/**
	 * When the backup file is downloaded, the page should send JSON that holds every value and the history.
	 *
	 * Rule under test: "The file holds every value with its type, limits, label and description, and the whole history."
	 */
	test( 'When Download the backup file is chosen, the file should hold the values and their history', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );

		// Act.
		const file = await downloadBackup( page );

		// Assert.
		const backup = JSON.parse( fs.readFileSync( file, 'utf8' ) );
		expect( backup.format ).toBe( 'reusable-values-backup' );
		expect( backup.values.map( ( row ) => row.name ).sort() ).toEqual( [ 'phone', 'prep-hours' ] );
		expect( backup.values.find( ( row ) => 'phone' === row.name ).value ).toBe( '555 0199' );
		expect( backup.history.length ).toBeGreaterThanOrEqual( 8 );
	} );

	/**
	 * When a value is changed after a backup and the file is uploaded, the page should show a preview, and confirming it should put the value back.
	 *
	 * Rule under test: "You see what would change before anything is written", then the checked values are restored.
	 */
	test( 'When a downloaded file is uploaded after a change, the preview should show it and the restore should put the value back', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );
		const file = await downloadBackup( page );
		await editValue( page, 'phone', { value: '555 0000', reason: 'A change after the backup' } );
		await openPlugin( page, { tab: 'backup' } );

		// Act. This is a real upload through the file field.
		await page.locator( '#rv-backup-file' ).setInputFiles( file );
		await page.getByRole( 'button', { name: 'Show the preview' } ).click();

		// Assert.
		await expect( page.getByRole( 'heading', { name: /^Preview of reusable-values-backup-/ } ) ).toBeVisible();
		const changed = page.locator( 'table.rv-backup-preview tr[data-name="phone"]' );
		await expect( changed ).toContainText( 'Would be changed.' );
		await expect( changed ).toContainText( '555 0000' );
		await expect( changed ).toContainText( '555 0199' );
		await expect( changed.locator( 'input[type="checkbox"]' ) ).toBeChecked();
		await expect( page.locator( 'table.rv-backup-preview tr[data-name="prep-hours"]' ) ).toContainText( 'The same as on the site.' );
		await expectAccessible( page );

		// Act.
		await page.getByRole( 'button', { name: 'Restore the checked values' } ).click();

		// Assert.
		await expect( page.locator( '.notice-success' ) ).toContainText( '1 value was restored from the backup file.' );
		await settled( page );
		await openPlugin( page, { edit: 'phone' } );
		await expect( page.locator( '#rv-value' ) ).toHaveValue( '555 0199' );
		await openPlugin( page, { tab: 'history', item: 'value:phone' } );
		await expect( page.locator( 'table.rv-history tbody tr' ).first() ).toContainText( 'Restored from a backup file' );
		await expect( page.locator( '.rv-group-link' ).first() ).toContainText( 'Restore number' );
	} );

	/**
	 * When a file that is not a backup is uploaded, the page should say so and change nothing.
	 *
	 * Rule under test: only a file downloaded here can be restored, and a damaged file is refused.
	 */
	test( 'When a file that is not a backup is uploaded, the page should show an error and change nothing', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );
		const file = path.join( DOWNLOADS, 'not-a-backup.json' );
		fs.writeFileSync( file, '{"hello": "world"}' );
		await openPlugin( page, { tab: 'backup' } );

		// Act.
		await page.locator( '#rv-backup-file' ).setInputFiles( file );
		await page.getByRole( 'button', { name: 'Show the preview' } ).click();

		// Assert.
		await expect( page.locator( '.notice-error' ) ).toBeVisible();
		await expect( page.locator( 'table.rv-backup-preview' ) ).toHaveCount( 0 );
		await openPlugin( page, { edit: 'phone' } );
		await expect( page.locator( '#rv-value' ) ).toHaveValue( '555 0199' );
	} );
} );

test.describe( 'Accessibility of the History and Backup tabs', () => {
	/**
	 * When the History and Backup tabs are opened, the page should hold no serious or critical accessibility problem that axe finds in its content.
	 *
	 * Rule under test: "The form and tables work by keyboard and screen reader."
	 */
	test( 'When the History and Backup tabs are opened, they should have no serious accessibility problem', async ( { page } ) => {
		// Arrange.
		await makeHistory( page );

		// Act and assert, tab by tab.
		await openPlugin( page, { tab: 'history' } );
		await expectAccessible( page );

		await openPlugin( page, { tab: 'history', item: 'value:phone' } );
		await page.locator( 'table.rv-history tbody tr', { hasText: '555 0150' } ).getByRole( 'link', { name: 'Restore this value' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Restore this value?' } ) ).toBeVisible();
		await expectAccessible( page );

		await openPlugin( page, { tab: 'backup' } );
		await expectAccessible( page );
	} );
} );

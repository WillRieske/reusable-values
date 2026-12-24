/**
 * Tests for the catch-up loop of the admin page: it asks batch by batch, and stops at the first sign of trouble.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { runCatchUp } = require( '../../reusable-values/assets/catch-up.js' );

const FAILED_TEXT = 'The check could not finish. Open the page again to retry.';

/**
 * Makes a post function that gives the answers in turn and remembers the cursors it was given.
 *
 * @param {Array<Object|Error>} answers What each call gives. An Error is thrown.
 * @return {{post: Function, cursors: Array<string>}} The function and the cursors it saw.
 */
function fakePost( answers ) {
	const cursors = [];
	const post = ( cursor ) => {
		cursors.push( cursor );
		const answer = answers[ cursors.length - 1 ];
		if ( answer instanceof Error ) {
			return Promise.reject( answer );
		}
		return Promise.resolve( answer );
	};
	return { post, cursors };
}

test.describe( 'runCatchUp', () => {
	test( 'When three batches succeed, runCatchUp should finish after the third and total what they recorded', async () => {
		// Arrange.
		const { post, cursors } = fakePost( [
			{ next: 'live:200', recorded: 1, failed: false },
			{ next: 'gone:coupon:0', recorded: 2, failed: false },
			{ next: '', recorded: 4, failed: false }
		] );
		const messages = [];

		// Act.
		const result = await runCatchUp( post, ( text ) => messages.push( text ) );

		// Assert.
		assert.deepEqual( cursors, [ '', 'live:200', 'gone:coupon:0' ] );
		assert.deepEqual( result, { recorded: 7, stopped: false } );
		assert.ok( ! messages.includes( FAILED_TEXT ) );
	} );

	test( 'When the second batch fails, runCatchUp should stop there and say the check could not finish', async () => {
		// Arrange.
		const { post, cursors } = fakePost( [
			{ next: 'live:200', recorded: 1, failed: false },
			{ next: 'live:200', recorded: 2, failed: true },
			{ next: '', recorded: 9, failed: false }
		] );
		const messages = [];

		// Act.
		const result = await runCatchUp( post, ( text ) => messages.push( text ) );

		// Assert.
		assert.equal( cursors.length, 2 );
		assert.deepEqual( result, { recorded: 3, stopped: true } );
		assert.equal( messages[ messages.length - 1 ], FAILED_TEXT );
	} );

	test( 'When a request fails, runCatchUp should stop without retrying and say the check could not finish', async () => {
		// Arrange.
		const { post, cursors } = fakePost( [
			{ next: 'live:200', recorded: 1, failed: false },
			new Error( 'network' ),
			{ next: '', recorded: 9, failed: false }
		] );
		const messages = [];

		// Act.
		const result = await runCatchUp( post, ( text ) => messages.push( text ) );

		// Assert.
		assert.equal( cursors.length, 2 );
		assert.deepEqual( result, { recorded: 1, stopped: true } );
		assert.equal( messages[ messages.length - 1 ], FAILED_TEXT );
	} );

	test( 'When the first batch is already the last, runCatchUp should ask once', async () => {
		// Arrange.
		const { post, cursors } = fakePost( [ { next: '', recorded: 0, failed: false } ] );

		// Act.
		const result = await runCatchUp( post, () => {} );

		// Assert.
		assert.equal( cursors.length, 1 );
		assert.deepEqual( result, { recorded: 0, stopped: false } );
	} );

	test( 'When the answer repeats the cursor it was given, runCatchUp should stop instead of asking forever', async () => {
		// Arrange.
		const { post, cursors } = fakePost( [
			{ next: 'live:200', recorded: 0, failed: false },
			{ next: 'live:200', recorded: 0, failed: false },
			{ next: 'live:200', recorded: 0, failed: false }
		] );
		const messages = [];

		// Act.
		const result = await runCatchUp( post, ( text ) => messages.push( text ) );

		// Assert.
		assert.equal( cursors.length, 2 );
		assert.equal( result.stopped, true );
		assert.equal( messages[ messages.length - 1 ], FAILED_TEXT );
	} );

	test( 'When the page gives its own words, runCatchUp should use them for the failure text', async () => {
		// Arrange.
		const { post } = fakePost( [ new Error( 'network' ) ] );
		const messages = [];

		// Act.
		await runCatchUp( post, ( text ) => messages.push( text ), { failed: 'Translated.' } );

		// Assert.
		assert.equal( messages[ messages.length - 1 ], 'Translated.' );
	} );

	test( 'When an answer has no recorded number, runCatchUp should count it as none', async () => {
		// Arrange.
		const { post } = fakePost( [ { next: '', failed: false } ] );

		// Act.
		const result = await runCatchUp( post, () => {} );

		// Assert.
		assert.equal( result.recorded, 0 );
	} );
} );

/**
 * Tests for the pure helpers of the admin script: messages, limits, the Delete button's state, and the usage list.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { fillTemplate, limitsFrom, deleteState, usageItems, flashLabel } = require( '../../reusable-values/assets/admin.js' );

test.describe( 'fillTemplate', () => {
	test( 'When a message has placeholders, fillTemplate should fill them from the numbers', () => {
		// Act.
		const text = fillTemplate( 'Enter a whole number from {min} to {max}.', { min: 0, max: 100 } );

		// Assert.
		assert.equal( text, 'Enter a whole number from 0 to 100.' );
	} );

	test( 'When a value looks like a placeholder, fillTemplate should not fill it again', () => {
		// Act.
		const text = fillTemplate( 'This would loop: {names}.', { names: '{max}', max: 'SECOND' } );

		// Assert.
		assert.equal( text, 'This would loop: {max}.' );
	} );

	test( 'When a parameter is missing, fillTemplate should leave its placeholder', () => {
		// Act & Assert.
		assert.equal( fillTemplate( 'Use {max_length} characters or fewer.', {} ), 'Use {max_length} characters or fewer.' );
	} );
} );

test.describe( 'limitsFrom', () => {
	const cases = [
		[ 'whole-number', { min: '0', max: '100', max_length: '' }, { min: 0, max: 100 }, null ],
		[ 'whole-number', { min: '', max: '', max_length: '' }, {}, null ],
		[ 'number-range', { min: '-5', max: '', max_length: '' }, { min: -5 }, null ],
		[ 'whole-number', { min: '50', max: '10', max_length: '' }, {}, 'limits_order' ],
		[ 'whole-number', { min: '', max: 'lots', max_length: '' }, {}, 'limits_invalid' ],
		[ 'whole-number', { min: '1.5', max: '', max_length: '' }, {}, 'limits_invalid' ],
		[ 'whole-number', { min: '007', max: '', max_length: '' }, {}, 'limits_invalid' ],
		[ 'short-text', { min: '', max: '', max_length: '200' }, { max_length: 200 }, null ],
		[ 'short-text', { min: '', max: '', max_length: '0' }, {}, 'limits_invalid' ],
		[ 'short-text', { min: '', max: '', max_length: '1001' }, {}, 'limits_invalid' ],
		[ 'formatted-text', { min: '', max: '', max_length: '100000' }, { max_length: 100000 }, null ],
		[ 'formatted-text', { min: '', max: '', max_length: '100001' }, {}, 'limits_invalid' ],
		[ 'email', { min: '5', max: '', max_length: '5' }, {}, null ]
	];
	cases.forEach( ( [ type, raw, limits, error ] ) => {
		test( `When ${ type } has ${ JSON.stringify( raw ) }, limitsFrom should give ${ error || JSON.stringify( limits ) }`, () => {
			// Act.
			const result = limitsFrom( type, raw );

			// Assert.
			assert.equal( result.error, error );
			assert.deepEqual( result.limits, limits );
		} );
	} );
} );

test.describe( 'deleteState', () => {
	const cases = [
		[ { required: true, status: 'done', count: 0 }, false, 'deleteRequired' ],
		[ { required: false, status: 'loading', count: 0 }, false, 'deleteWaiting' ],
		[ { required: false, status: 'failed', count: 0 }, false, 'deleteFailed' ],
		[ { required: false, status: 'done', count: 2 }, false, 'deleteInUse' ],
		[ { required: false, status: 'done', count: 0 }, true, 'deleteAvailable' ]
	];
	cases.forEach( ( [ state, enabled, message ] ) => {
		test( `When ${ JSON.stringify( state ) }, deleteState should give ${ message }`, () => {
			// Act & Assert.
			assert.deepEqual( deleteState( state ), { enabled, message } );
		} );
	} );
} );

test.describe( 'usageItems', () => {
	test( 'When a hit has an address, usageItems should keep it, and when it has none the entry is plain text', () => {
		// Arrange.
		const hits = [
			{ kind: 'content', title: 'Contact', detail: 'Page, Published', url: 'https://example.test/edit' },
			{ kind: 'content', title: 'Home', detail: 'Template', url: null },
			{ kind: 'value', title: 'Intro', detail: '', url: 'https://example.test/value' }
		];

		// Act.
		const items = usageItems( hits );

		// Assert.
		assert.deepEqual( items, [
			{ text: 'Contact (Page, Published)', url: 'https://example.test/edit' },
			{ text: 'Home (Template)', url: null },
			{ text: 'Intro', url: 'https://example.test/value' }
		] );
	} );

	test( 'When a title holds markup, usageItems should pass it through as text', () => {
		// Act.
		const items = usageItems( [ { kind: 'content', title: '<b>Bold</b>', detail: '', url: null } ] );

		// Assert.
		assert.equal( items[ 0 ].text, '<b>Bold</b>' );
	} );
} );

test.describe( 'flashLabel', () => {
	test( 'When it is called twice before the first restore, flashLabel should end with the original text', () => {
		// Arrange.
		const label = { nodeValue: 'Copy shortcode' };
		const timers = new Map();
		let next = 1;
		const later = ( fn ) => {
			timers.set( next, fn );
			return next++;
		};
		const cancel = ( id ) => timers.delete( id );

		// Act.
		flashLabel( label, 'Copied', later, cancel );
		flashLabel( label, 'Copied', later, cancel );
		for ( const fn of [ ...timers.values() ] ) {
			fn();
		}

		// Assert.
		assert.equal( label.nodeValue, 'Copy shortcode' );
		assert.equal( timers.size, 1, 'The first timer was cancelled.' );
	} );

	test( 'When it is called once, flashLabel should show the text and then restore the original', () => {
		// Arrange.
		const label = { nodeValue: 'Copy shortcode' };
		let pending = null;

		// Act.
		flashLabel( label, 'Copied', ( fn ) => {
			pending = fn;
			return 1;
		}, () => {} );
		const during = label.nodeValue;
		pending();

		// Assert.
		assert.equal( during, 'Copied' );
		assert.equal( label.nodeValue, 'Copy shortcode' );
	} );
} );

test.describe( 'initCopy', () => {
	test( 'When the Copy button is clicked twice within two seconds, the click handler should leave the original label', async () => {
		// Arrange.
		const fs = require( 'node:fs' );
		const vm = require( 'node:vm' );
		const label = { nodeValue: 'Copy shortcode' };
		const button = { firstChild: label, getAttribute: () => '[rv name="a"]' };
		const timers = new Map();
		let next = 1;
		let onClick = null;
		const windowStub = {
			reusableValuesAdmin: { messages: {}, strings: { copied: 'Copied', copyFailed: 'Failed' } },
			isSecureContext: true,
			setTimeout: ( fn ) => {
				timers.set( next, fn );
				return next++;
			},
			clearTimeout: ( id ) => timers.delete( id ),
		};
		const documentStub = {
			readyState: 'complete',
			getElementById: () => null,
			querySelector: () => null,
			addEventListener: ( name, handler ) => {
				if ( 'click' === name ) {
					onClick = handler;
				}
			},
		};
		const context = vm.createContext( {
			window: windowStub,
			document: documentStub,
			navigator: { clipboard: { writeText: () => Promise.resolve() } },
			Promise,
		} );
		vm.runInContext( fs.readFileSync( require.resolve( '../../reusable-values/assets/admin.js' ), 'utf8' ), context );
		const event = { target: { closest: () => button } };

		// Act.
		onClick( event );
		await Promise.resolve();
		await Promise.resolve();
		onClick( event );
		await Promise.resolve();
		await Promise.resolve();
		const during = label.nodeValue;
		for ( const fn of [ ...timers.values() ] ) {
			fn();
		}

		// Assert.
		assert.equal( during, 'Copied' );
		assert.equal( label.nodeValue, 'Copy shortcode' );
	} );
} );

/**
 * Tests for the pure helpers of the admin script: messages, limits, the Delete button's state, and the usage list.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { fillTemplate, limitsFrom, deleteState, usageItems, flashLabel, announcement, findProblems, saveStatus } = require( '../../reusable-values/assets/admin.js' );

const sharedLimits = JSON.parse( fs.readFileSync( path.join( __dirname, '../examples/limits.json' ), 'utf8' ) );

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

test.describe( 'limitsFrom with the shared examples', () => {
	sharedLimits.forEach( ( row, index ) => {
		test( `When example ${ index } (${ row.type } ${ JSON.stringify( row.raw ) }) is read, limitsFrom should match the shared file`, () => {
			// Act.
			const result = limitsFrom( row.type, row.raw );

			// Assert.
			assert.equal( result.error, row.error );
			assert.deepEqual( result.limits, row.limits );
		} );
	} );
} );

test.describe( 'announcement', () => {
	const cases = [
		[ '', 'Enter a value.', 'Enter a value.' ],
		[ 'Enter a value.', 'Enter a value.', '' ],
		[ 'Enter a value.', 'Enter a whole number, such as 25.', 'Enter a whole number, such as 25.' ],
		[ 'Enter a value.', '', '' ],
		[ '', '', '' ],
		[ '', null, '' ]
	];
	cases.forEach( ( [ previous, message, spoken ] ) => {
		test( `When the message goes from ${ JSON.stringify( previous ) } to ${ JSON.stringify( message ) }, announcement should give ${ JSON.stringify( spoken ) }`, () => {
			// Act & Assert.
			assert.equal( announcement( previous, message ), spoken );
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

test.describe( 'findProblems', () => {
	const NONE = { min: '', max: '', max_length: '' };
	const TEXTS = { name: 'a-name', label: 'A label', description: 'What it is for.' };
	const cases = [
		[ 'everything is right', 'whole-number', null, { ...TEXTS, value: '10', limits: NONE }, [], [] ],
		[ 'everything is empty', 'short-text', null, { name: '', label: ' ', description: '', value: '', limits: NONE }, [ 'name', 'value', 'label', 'description' ], [ 'name', 'value', 'label', 'description' ] ],
		[ 'the name and the value are wrong', 'whole-number', null, { ...TEXTS, name: 'A Name', value: 'ten', limits: NONE }, [ 'name', 'value' ], [] ],
		[ 'a range is half filled', 'number-range', null, { ...TEXTS, value: [ '3', '' ], limits: NONE }, [ 'value' ], [ 'value' ] ],
		[ 'a range is upside down', 'number-range', null, { ...TEXTS, value: [ '5', '3' ], limits: NONE }, [ 'value' ], [] ],
		[ 'formatted text has only empty tags', 'formatted-text', null, { ...TEXTS, value: '<p>&nbsp;</p>', limits: NONE }, [ 'value' ], [ 'value' ] ],
		[ 'the value and the limits are wrong', 'whole-number', null, { ...TEXTS, value: 'ten', limits: { min: '9', max: '1', max_length: '' } }, [ 'value', 'limits' ], [] ],
		[ 'an edit form has no name field', 'email', null, { label: 'A label', description: '', value: 'a@example.test', limits: NONE }, [ 'description' ], [ 'description' ] ],
		[ 'code set the limits', 'whole-number', { max: 5 }, { value: '6', limits: NONE }, [ 'value' ], [] ]
	];
	cases.forEach( ( [ when, type, stored, fields, wrong, empty ] ) => {
		test( `When ${ when }, findProblems should name the wrong and the empty fields in page order`, () => {
			// Act.
			const found = findProblems( type, stored, fields );

			// Assert.
			assert.deepEqual( Object.keys( found.messages ).filter( ( field ) => found.messages[ field ] ), wrong );
			assert.deepEqual( wrong.filter( ( field ) => found.blank[ field ] ), empty );
		} );
	} );
} );

test.describe( 'saveStatus', () => {
	const words = { separator: ', ', needed: 'Still needed: {fields}.', toCorrect: 'To correct: {fields}.', name: 'Name', value: 'Value', label: 'Label' };
	const cases = [
		[ 'every field is fine', { name: null, value: null }, {}, '' ],
		[ 'fields are empty', { name: null, value: 'Enter a value.', label: 'Enter a label.' }, { value: true, label: true }, 'Still needed: Value, Label.' ],
		[ 'a field is wrong', { name: 'Use lowercase letters.', value: null }, {}, 'To correct: Name.' ],
		[ 'one field is empty and another is wrong', { name: 'Use lowercase letters.', value: null, label: 'Enter a label.' }, { label: true }, 'Still needed: Label. To correct: Name.' ]
	];
	cases.forEach( ( [ when, messages, blank, expected ] ) => {
		test( `When ${ when }, saveStatus should give "${ expected }"`, () => {
			// Act & Assert.
			assert.equal( saveStatus( messages, blank, words ), expected );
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

test.describe( 'initCatchUp', () => {
	/**
	 * Runs admin.js in a stub page that carries the catch-up data, and gives what the page ended up showing.
	 *
	 * @param {Object} options The address's query, and what the loop gives.
	 * @return {Promise<{status: Object, spoken: Array<string>, link: ?Object}>} What the status line and the page hold.
	 */
	async function runPage( options ) {
		const fs = require( 'node:fs' );
		const vm = require( 'node:vm' );
		const spoken = [];
		const status = {
			className: '',
			textContent: '',
			attributes: {},
			children: [],
			setAttribute( name, value ) {
				this.attributes[ name ] = value;
			},
			appendChild( child ) {
				this.children.push( child );
			}
		};
		const host = { insertBefore: ( node ) => ( node === status ? status : node ) };
		host.querySelector = () => null;
		const documentStub = {
			readyState: 'complete',
			getElementById: () => null,
			createElement: ( tag ) => ( 'p' === tag ? status : { tag, href: '', textContent: '' } ),
			createTextNode: ( text ) => ( { text } ),
			querySelector: ( selector ) => ( '.rv-admin' === selector ? host : null ),
			addEventListener: () => {}
		};
		const windowStub = {
			reusableValuesAdmin: { messages: {}, strings: {} },
			reusableValuesCatchUpData: { ajaxUrl: '/ajax', action: 'a', nonce: 'n', strings: { found: 'Found some.', show: 'Show the new entries' } },
			reusableValuesCatchUp: { runCatchUp: ( post, onStatus ) => {
				onStatus( 'Checking…' );
				return Promise.resolve( options.result );
			} },
			location: { search: options.search, href: 'https://example.test/wp-admin/admin.php?page=reusable-values' },
			wp: { a11y: { speak: ( text ) => spoken.push( text ) } },
			isSecureContext: true
		};
		const context = vm.createContext( { window: windowStub, document: documentStub, navigator: {}, URLSearchParams, Promise } );
		vm.runInContext( fs.readFileSync( require.resolve( '../../reusable-values/assets/admin.js' ), 'utf8' ), context );
		await Promise.resolve();
		await Promise.resolve();
		return { status, spoken, link: status.children.find( ( child ) => child.tag === 'a' ) || null };
	}

	test( 'When the check recorded something and the History tab is open, the page should offer a link to the new entries', async () => {
		// Act.
		const page = await runPage( { search: '?page=reusable-values&tab=history', result: { recorded: 2, stopped: false } } );

		// Assert.
		assert.equal( page.status.attributes.role, 'status' );
		assert.equal( page.status.textContent, 'Found some.' );
		assert.equal( page.link.textContent, 'Show the new entries' );
		assert.equal( page.link.href, 'https://example.test/wp-admin/admin.php?page=reusable-values' );
		assert.deepEqual( page.spoken, [ 'Checking…', 'Found some.' ] );
	} );

	test( 'When the check recorded something and another tab is open, the page should say so without a link', async () => {
		// Act.
		const page = await runPage( { search: '?page=reusable-values', result: { recorded: 2, stopped: false } } );

		// Assert.
		assert.equal( page.status.textContent, 'Found some.' );
		assert.equal( page.link, null );
	} );

	test( 'When the check recorded nothing, the page should clear the status line', async () => {
		// Act.
		const page = await runPage( { search: '?page=reusable-values&tab=woocommerce', result: { recorded: 0, stopped: false } } );

		// Assert.
		assert.equal( page.status.textContent, '' );
		assert.equal( page.link, null );
	} );

	test( 'When the check stopped, the page should leave the status line as the check left it and offer no link', async () => {
		// Act.
		const page = await runPage( { search: '?page=reusable-values&tab=history', result: { recorded: 1, stopped: true } } );

		// Assert.
		assert.equal( page.status.textContent, 'Checking…' );
		assert.equal( page.link, null );
	} );
} );

/**
 * Tests for the browser validation rules. They read the same example files as the PHP tests.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { validateValue, isValidName, trim, labelRefusal } = require( '../../reusable-values/assets/validation.js' );

const examples = JSON.parse( fs.readFileSync( path.join( __dirname, '../examples/validation.json' ), 'utf8' ) );
const labels = JSON.parse( fs.readFileSync( path.join( __dirname, '../examples/labels.json' ), 'utf8' ) );
const names = JSON.parse( fs.readFileSync( path.join( __dirname, '../examples/names.json' ), 'utf8' ) );

/**
 * Shortens an input for a test title.
 *
 * @param {string|string[]} input What was typed.
 * @return {string} A printable form.
 */
function shown( input ) {
	return JSON.stringify( input ).slice( 0, 50 );
}

test.describe( 'validateValue', () => {
	examples.forEach( ( row, index ) => {
		test( `When example ${ index } (${ row.type } ${ shown( row.input ) }) is checked, validateValue should match the shared file`, () => {
			// Act.
			const result = validateValue( row.type, row.limits, row.input );

			// Assert.
			if ( 'stored' in row ) {
				assert.deepEqual( result, { valid: true, value: row.stored, error: null, params: {} } );
				return;
			}
			assert.equal( result.valid, false );
			assert.equal( result.value, null );
			assert.equal( result.error, row.error );
			if ( 'params' in row ) {
				assert.deepEqual( result.params, row.params );
			}
		} );
	} );

	test( 'When short text holds the delete character, validateValue should refuse it as more than one line', () => {
		// Arrange & Act.
		const result = validateValue( 'short-text', {}, 'a' + String.fromCharCode( 0x7f ) + 'b' );

		// Assert.
		assert.equal( result.error, 'one_line' );
	} );

	test( 'When short text holds the line and paragraph separators, validateValue should refuse both', () => {
		// Arrange.
		const separators = String.fromCharCode( 0x2028, 0x2029 );

		// Act.
		const results = [ ...separators ].map( ( one ) => validateValue( 'short-text', {}, 'a' + one + 'b' ).error );

		// Assert.
		assert.deepEqual( results, [ 'one_line', 'one_line' ] );
	} );

	test( 'When a range gets one text, validateValue should throw', () => {
		// Act & Assert.
		assert.throws( () => validateValue( 'number-range', {}, '8' ), TypeError );
	} );

	test( 'When another type gets a list, validateValue should throw', () => {
		// Act & Assert.
		assert.throws( () => validateValue( 'whole-number', {}, [ '8', '9' ] ), TypeError );
	} );

	test( 'When the type is unknown, validateValue should throw', () => {
		// Act & Assert.
		assert.throws( () => validateValue( 'colour', {}, 'red' ), TypeError );
	} );
} );

test.describe( 'isValidName', () => {
	names.forEach( ( row ) => {
		test( `When the name is ${ JSON.stringify( row.name ) }, isValidName should say ${ row.valid }`, () => {
			// Act & Assert.
			assert.equal( isValidName( row.name ), row.valid );
		} );
	} );
} );

test.describe( 'trim', () => {
	// Built, so that this file holds no invisible character.
	const IDEOGRAPHIC = String.fromCharCode( 0x3000 );
	const EM_SPACE = String.fromCharCode( 0x2003 );
	const cases = [
		[ ' \t\r\n a \t\r\n ', 'a' ],
		[ '\xa0a\xa0', 'a' ],
		[ IDEOGRAPHIC + 'a' + IDEOGRAPHIC, IDEOGRAPHIC + 'a' + IDEOGRAPHIC ],
		[ EM_SPACE + 'a', EM_SPACE + 'a' ],
		[ 'a\x0b', 'a\x0b' ],
		[ '', '' ]
	];
	cases.forEach( ( [ text, expected ] ) => {
		test( `When the text is ${ JSON.stringify( text ) }, trim should give ${ JSON.stringify( expected ) }`, () => {
			// Act & Assert.
			assert.equal( trim( text ), expected );
		} );
	} );
} );

test.describe( 'labelRefusal', () => {
	labels.forEach( ( row, index ) => {
		test( `When example ${ index } (${ row.field } x${ row.times || 1 }) is checked, labelRefusal should match the shared file`, () => {
			// Act.
			const result = labelRefusal( row.field, row.text.repeat( row.times || 1 ) );

			// Assert.
			assert.equal( result, row.error );
		} );
	} );
} );

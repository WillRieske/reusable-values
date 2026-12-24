/**
 * Browser validation for reusable values. It repeats the rules of src/Core/Validator.php, and both are
 * tested against tests/examples/validation.json, limits.json and labels.json. The server stays the authority.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	var WHOLE_NUMBER = /^(0|-?[1-9][0-9]{0,14})$/;
	var EMAIL = /^[A-Za-z0-9.!#$%&'*+\/=?^_\x60{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/;
	var WEB_LINK = /^https?:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?(?:[\/?#][A-Za-z0-9\-~+_.?#=!&;,\/:%@$|*'()]*)?$/i;
	var NAME = /^[a-z][a-z0-9-]{0,63}$/;
	var TRIM = /^[ \t\r\n\xa0]+|[ \t\r\n\xa0]+$/g;
	// Control characters, then the line and paragraph separators, which are built so that this file holds no invisible character.
	var NOT_ONE_LINE = new RegExp( '[\\x00-\\x1f\\x7f' + String.fromCharCode( 0x2028, 0x2029 ) + ']' );
	var TYPES = [ 'whole-number', 'number-range', 'short-text', 'formatted-text', 'email', 'web-link' ];

	/**
	 * Builds a refusal.
	 *
	 * @param {string}                 error  The error code.
	 * @param {Object<string, number>} params Numbers for the message.
	 * @return {{valid: boolean, value: null, error: string, params: Object<string, number>}} The result.
	 */
	function refused( error, params ) {
		return { valid: false, value: null, error: error, params: params || {} };
	}

	/**
	 * Builds an accepted result.
	 *
	 * @param {string} value The text to store.
	 * @return {{valid: boolean, value: string, error: null, params: Object}} The result.
	 */
	function accepted( value ) {
		return { valid: true, value: value, error: null, params: {} };
	}

	/**
	 * Trims space, tab, carriage return, line feed and the no-break space from both ends.
	 *
	 * @param {string} text What was typed.
	 * @return {string} The trimmed text.
	 */
	function trim( text ) {
		return text.replace( TRIM, '' );
	}

	/**
	 * Reads a whole number and holds it to the limits.
	 *
	 * @param {string} text   The trimmed text.
	 * @param {Object} limits The limits, with optional min and max.
	 * @return {number|Object} The number, or the refusal.
	 */
	function integer( text, limits ) {
		var hasMin = null !== limits.min && undefined !== limits.min;
		var hasMax = null !== limits.max && undefined !== limits.max;
		var params = {};
		var number;
		if ( WHOLE_NUMBER.test( text ) ) {
			number = parseInt( text, 10 );
			if ( ( ! hasMin || number >= limits.min ) && ( ! hasMax || number <= limits.max ) ) {
				return number;
			}
		}
		if ( hasMin ) {
			params.min = limits.min;
		}
		if ( hasMax ) {
			params.max = limits.max;
		}
		if ( hasMin && hasMax ) {
			return refused( 'number_between', params );
		}
		if ( hasMin ) {
			return refused( 'number_min', params );
		}
		return refused( hasMax ? 'number_max' : 'number_any', params );
	}

	/**
	 * Holds text to a length counted in Unicode code points.
	 *
	 * @param {string} text   The text.
	 * @param {number} length The most code points allowed.
	 * @return {Object} The result.
	 */
	function lengthChecked( text, length ) {
		if ( [ ...text ].length > length ) {
			return refused( 'too_long', { max_length: length } );
		}
		return accepted( text );
	}

	/**
	 * Checks one trimmed text of any type but a range.
	 *
	 * @param {string} type   The value's type.
	 * @param {Object} limits The limits.
	 * @param {string} text   The trimmed text.
	 * @return {Object} The result.
	 */
	function single( type, limits, text ) {
		var number;
		switch ( type ) {
			case 'whole-number':
				number = integer( text, limits );
				return 'number' === typeof number ? accepted( String( number ) ) : number;
			case 'short-text':
				if ( NOT_ONE_LINE.test( text ) ) {
					return refused( 'one_line' );
				}
				return lengthChecked( text, limits.max_length || 200 );
			case 'formatted-text':
				if ( '' === trim( text.replace( /<[^>]*>/g, '' ).replace( /&nbsp;/g, ' ' ) ) ) {
					return refused( 'blank' );
				}
				return lengthChecked( text, limits.max_length || 10000 );
			case 'email':
				return EMAIL.test( text ) && text.length <= 254 ? accepted( text ) : refused( 'email' );
			default:
				if ( /%0[ad]/i.test( text ) || text.includes( ';//' ) ) {
					return refused( 'web_link' );
				}
				return WEB_LINK.test( text ) && text.length <= 2000 ? accepted( text ) : refused( 'web_link' );
		}
	}

	/**
	 * Checks what a person typed.
	 *
	 * @param {string}          type   The value's type, such as "whole-number".
	 * @param {Object}          limits The limits: min, max or max_length.
	 * @param {string|string[]} input  What was typed. A range is two texts.
	 * @return {{valid: boolean, value: ?string, error: ?string, params: Object<string, number>}} The result.
	 * @throws {TypeError} When the type is unknown, or a range does not get two texts, or another type does not get one.
	 */
	function validateValue( type, limits, input ) {
		var parts;
		var low;
		var high;
		var i;
		if ( ! TYPES.includes( type ) ) {
			throw new TypeError( 'Unknown type: ' + type );
		}
		if ( ( 'number-range' === type ) !== Array.isArray( input ) || ( Array.isArray( input ) && 2 !== input.length ) ) {
			throw new TypeError( 'A range takes two texts, and every other type takes one.' );
		}
		parts = ( Array.isArray( input ) ? input : [ input ] ).map( function ( part ) {
			if ( 'string' !== typeof part ) {
				throw new TypeError( 'Input must be text.' );
			}
			return trim( part );
		} );
		for ( i = 0; i < parts.length; i++ ) {
			if ( '' === parts[ i ] ) {
				return refused( 'blank' );
			}
		}
		if ( 'number-range' !== type ) {
			return single( type, limits, parts[ 0 ] );
		}
		low = integer( parts[ 0 ], limits );
		if ( 'number' !== typeof low ) {
			return low;
		}
		high = integer( parts[ 1 ], limits );
		if ( 'number' !== typeof high ) {
			return high;
		}
		return low > high ? refused( 'range_order' ) : accepted( '[' + low + ',' + high + ']' );
	}

	/**
	 * Whether the text is a usable name for a value.
	 *
	 * @param {string} name The text to check.
	 * @return {boolean} True when it is usable.
	 */
	function isValidName( name ) {
		return NAME.test( name );
	}

	/**
	 * Judges a label or a description the way src/Core/LabelRules.php does: trimmed, not blank, and counted in Unicode code points.
	 *
	 * @param {string} field "label" or "description".
	 * @param {string} text  What was typed.
	 * @return {?string} The error code (label_blank, label_too_long, description_blank or description_too_long), or null when the text is accepted.
	 */
	function labelRefusal( field, text ) {
		var trimmed = trim( text );
		if ( '' === trimmed ) {
			return field + '_blank';
		}
		// A line break counts as one character, however it is written (CRLF, CR or LF).
		if ( [ ...trimmed.replace( /\r\n?/g, '\n' ) ].length > ( 'label' === field ? 200 : 1000 ) ) {
			return field + '_too_long';
		}
		return null;
	}

	var api = { validateValue: validateValue, isValidName: isValidName, trim: trim, labelRefusal: labelRefusal };

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = api;
	} else {
		window.reusableValuesValidation = api;
	}
}() );

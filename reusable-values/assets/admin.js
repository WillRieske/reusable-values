/**
 * Script for the Reusable Values admin page: live validation of the form, the "where it is used" list, the delete
 * window, and the copy buttons. The server stays the authority; this only helps people on the way.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	var data = ( 'undefined' !== typeof window && window.reusableValuesAdmin ) || { messages: {}, strings: {} };
	var WHOLE_NUMBER = /^(0|-?[1-9][0-9]{0,14})$/;
	// The page loads validation.js first. Its trim() is the one rule for trimming text in the form, the same as Validator::trim() in PHP.
	var shared = 'undefined' !== typeof module && module.exports ? require( './validation.js' ) : window.reusableValuesValidation;

	/**
	 * Fills the {placeholders} of a message in one pass, so that a value that looks like a placeholder is left alone.
	 *
	 * @param {string}                 template The message with placeholders such as {min}.
	 * @param {Object<string, number>} params   The numbers and names.
	 * @return {string} The message.
	 */
	function fillTemplate( template, params ) {
		return String( template ).replace( /\{(\w+)\}/g, function ( match, key ) {
			return params && Object.prototype.hasOwnProperty.call( params, key ) ? String( params[ key ] ) : match;
		} );
	}

	/**
	 * Gives the message for an error code.
	 *
	 * @param {string}                 code   The error code.
	 * @param {Object<string, number>} params The numbers for the message.
	 * @return {string} The message.
	 */
	function messageFor( code, params ) {
		var template = data.messages && data.messages[ code ];
		return fillTemplate( template || code, params );
	}

	/**
	 * Reads the limits inputs the way the server builds its limits.
	 *
	 * @param {string}                  type The value's type, such as "whole-number".
	 * @param {Object<string, string>}  raw  What is typed in the limits inputs: min, max and max_length.
	 * @return {{limits: Object, error: ?string}} The limits for validateValue(), or the code of what is wrong with them.
	 */
	function limitsFrom( type, raw ) {
		var limits = {};
		var largest;
		var numeric = 'whole-number' === type || 'number-range' === type;
		var text = 'short-text' === type || 'formatted-text' === type;
		var keys = numeric ? [ 'min', 'max' ] : ( text ? [ 'max_length' ] : [] );
		var i;
		var typed;
		for ( i = 0; i < keys.length; i++ ) {
			typed = shared.trim( raw[ keys[ i ] ] || '' );
			if ( '' === typed ) {
				continue;
			}
			if ( ! WHOLE_NUMBER.test( typed ) ) {
				return { limits: {}, error: 'limits_invalid' };
			}
			limits[ keys[ i ] ] = parseInt( typed, 10 );
		}
		if ( numeric && undefined !== limits.min && undefined !== limits.max && limits.min > limits.max ) {
			return { limits: {}, error: 'limits_order' };
		}
		if ( text && undefined !== limits.max_length ) {
			largest = 'short-text' === type ? 1000 : 100000;
			if ( limits.max_length < 1 || limits.max_length > largest ) {
				return { limits: {}, error: 'limits_invalid' };
			}
		}
		return { limits: limits, error: null };
	}

	/**
	 * Says what to announce to screen readers when a field's message is checked again: the message, but only when it is new.
	 *
	 * Typing in a field with an error gives the same message on every key press, and that is said once.
	 *
	 * @param {string}  previous The message the field showed before.
	 * @param {?string} message  The message it shows now, or null or empty for none.
	 * @return {string} The text to announce, or an empty text.
	 */
	function announcement( previous, message ) {
		return message && message !== previous ? message : '';
	}

	/**
	 * Checks every field a form has, in the order the page shows them.
	 *
	 * @param {string}  type         The value's type, such as "whole-number".
	 * @param {?Object} storedLimits The limits that code set, or null when the form has inputs for them.
	 * @param {Object}  fields       What is typed: value and limits, and name, label and description when the form has them.
	 * @return {{messages: Object<string, ?string>, blank: Object<string, boolean>}} The message for each field that is wrong, and null for each that is fine; and which of the wrong ones are only empty.
	 */
	function findProblems( type, storedLimits, fields ) {
		var messages = {};
		var blank = {};
		var limits = storedLimits ? { limits: storedLimits, error: null } : limitsFrom( type, fields.limits );
		var result = shared.validateValue( type, limits.limits, fields.value );
		if ( undefined !== fields.name ) {
			messages.name = shared.isValidName( fields.name ) ? null : messageFor( 'name_invalid', {} );
			blank.name = '' === shared.trim( fields.name );
		}
		messages.value = result.valid ? null : messageFor( result.error, result.params );
		blank.value = 'blank' === result.error;
		if ( ! storedLimits ) {
			messages.limits = limits.error ? messageFor( limits.error, {} ) : null;
		}
		[ 'label', 'description' ].forEach( function ( field ) {
			var code;
			if ( undefined !== fields[ field ] ) {
				code = shared.labelRefusal( field, fields[ field ] );
				messages[ field ] = code ? messageFor( code, {} ) : null;
				blank[ field ] = field + '_blank' === code;
			}
		} );
		return { messages: messages, blank: blank };
	}

	/**
	 * Says beside the Save button why it does not work: the fields that are empty, then the ones to correct.
	 *
	 * @param {Object<string, ?string>} messages The message for each field that is wrong, and null for each that is fine.
	 * @param {Object<string, boolean>} blank    The wrong fields that are only empty.
	 * @param {Object<string, string>}  words    The page's strings: "needed" and "toCorrect" with {fields}, the separator between names, and each field's name.
	 * @return {string} The sentences, or an empty text when every field is fine.
	 */
	function saveStatus( messages, blank, words ) {
		var wrong = Object.keys( messages ).filter( function ( field ) {
			return messages[ field ];
		} );
		return [
			[ 'needed', wrong.filter( function ( field ) {
				return blank[ field ];
			} ) ],
			[ 'toCorrect', wrong.filter( function ( field ) {
				return ! blank[ field ];
			} ) ]
		].filter( function ( part ) {
			return part[ 1 ].length > 0;
		} ).map( function ( part ) {
			return fillTemplate( words[ part[ 0 ] ], {
				fields: part[ 1 ].map( function ( field ) {
					return words[ field ];
				} ).join( words.separator )
			} );
		} ).join( ' ' );
	}

	/**
	 * Works out whether Delete is available, and what to say beside it.
	 *
	 * @param {{required: boolean, status: string, count: number}} state Whether code requires the value, whether the search is "loading", "failed" or "done", and how many places use the value.
	 * @return {{enabled: boolean, message: string}} Whether Delete works, and the key of the sentence in the page's strings.
	 */
	function deleteState( state ) {
		if ( state.required ) {
			return { enabled: false, message: 'deleteRequired' };
		}
		if ( 'loading' === state.status ) {
			return { enabled: false, message: 'deleteWaiting' };
		}
		if ( 'failed' === state.status ) {
			return { enabled: false, message: 'deleteFailed' };
		}
		if ( state.count > 0 ) {
			return { enabled: false, message: 'deleteInUse' };
		}
		return { enabled: true, message: 'deleteAvailable' };
	}

	/**
	 * Turns the hits of the usage search into what the page prints: text, and an address when there is one.
	 *
	 * A hit without an address is plain text. The text is never HTML.
	 *
	 * @param {Array<{title: string, detail: string, url: ?string}>} hits The hits from the server.
	 * @return {Array<{text: string, url: ?string}>} One entry for each hit.
	 */
	function usageItems( hits ) {
		return hits.map( function ( hit ) {
			return {
				text: hit.detail ? hit.title + ' (' + hit.detail + ')' : hit.title,
				url: hit.url || null
			};
		} );
	}

	/**
	 * Shows a text in a label for a moment, then puts the original text back.
	 *
	 * The original is kept from the first call, and a pending restore is cancelled, so two quick calls
	 * never leave the temporary text behind.
	 *
	 * @param {{nodeValue: string}} label  The text node to change. It keeps its own state.
	 * @param {string}              text   The temporary text.
	 * @param {Function}            later  Starts a timer like setTimeout and gives its id.
	 * @param {Function}            cancel Stops a timer like clearTimeout.
	 */
	function flashLabel( label, text, later, cancel ) {
		if ( undefined === label.rvOriginal ) {
			label.rvOriginal = label.nodeValue;
		}
		if ( undefined !== label.rvTimer ) {
			cancel( label.rvTimer );
		}
		label.nodeValue = text;
		label.rvTimer = later( function () {
			label.nodeValue = label.rvOriginal;
			label.rvOriginal = undefined;
			label.rvTimer = undefined;
		}, 2000 );
	}

	if ( 'undefined' === typeof document ) {
		module.exports = { fillTemplate: fillTemplate, messageFor: messageFor, limitsFrom: limitsFrom, announcement: announcement, findProblems: findProblems, saveStatus: saveStatus, deleteState: deleteState, usageItems: usageItems, flashLabel: flashLabel };
		return;
	}

	var strings = data.strings || {};

	/**
	 * Says something to screen readers.
	 *
	 * @param {string} text What to say.
	 */
	function speak( text ) {
		if ( text && window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( text );
		}
	}

	/**
	 * Gives the element with an id.
	 *
	 * @param {string} id The id.
	 * @return {?HTMLElement} The element, or null.
	 */
	function byId( id ) {
		return document.getElementById( id );
	}

	/**
	 * Sets up the form: live checks, the Save button, and the focus on the error summary.
	 *
	 * @param {HTMLFormElement} form The form.
	 */
	function initForm( form ) {
		var type = form.getAttribute( 'data-type' );
		var required = '1' === form.getAttribute( 'data-required' );
		var storedLimits = required ? JSON.parse( form.getAttribute( 'data-limits' ) || '{}' ) : null;
		var save = byId( 'rv-save' );
		var status = byId( 'rv-save-status' );
		var touched = {};
		var shown = {};
		var groups = {
			name: [ 'rv-name' ],
			value: [ 'rv-value', 'rv-value-to' ],
			limits: [ 'rv-min', 'rv-max', 'rv-max-length' ],
			label: [ 'rv-label' ],
			description: [ 'rv-description' ]
		};

		/**
		 * Reads what is typed in an input, or an empty text.
		 *
		 * @param {string} id The input's id.
		 * @return {string} The text.
		 */
		function typed( id ) {
			var input = byId( id );
			return input ? input.value : '';
		}

		/**
		 * Reads the value as validateValue() wants it. The editor's content is saved to its text area first.
		 *
		 * @return {string|string[]} One text, or two for a range.
		 */
		function readValue() {
			var editor = window.tinymce && window.tinymce.get( 'rv-value' );
			if ( editor && ! editor.isHidden() ) {
				editor.save();
			}
			return 'number-range' === type ? [ typed( 'rv-value' ), typed( 'rv-value-to' ) ] : typed( 'rv-value' );
		}

		/**
		 * Reads the form and checks every field it has.
		 *
		 * @return {{messages: Object<string, ?string>, blank: Object<string, boolean>}} What findProblems() found.
		 */
		function problems() {
			var fields = {
				value: readValue(),
				limits: { min: typed( 'rv-min' ), max: typed( 'rv-max' ), max_length: typed( 'rv-max-length' ) }
			};
			[ 'name', 'label', 'description' ].forEach( function ( field ) {
				if ( byId( 'rv-' + field ) ) {
					fields[ field ] = typed( 'rv-' + field );
				}
			} );
			return findProblems( type, storedLimits, fields );
		}

		/**
		 * Shows or clears the message of one field, and marks its inputs.
		 *
		 * @param {string}  group   The field's name.
		 * @param {?string} message The message, or null when the field is fine.
		 */
		function show( group, message ) {
			var error = byId( 'rv-' + group + '-error' );
			if ( error ) {
				error.textContent = message || '';
			}
			groups[ group ].forEach( function ( id ) {
				var input = byId( id );
				if ( input ) {
					if ( message ) {
						input.setAttribute( 'aria-invalid', 'true' );
					} else {
						input.removeAttribute( 'aria-invalid' );
					}
				}
			} );
		}

		/**
		 * Checks the form again: messages for the fields a person has touched, and the Save button for all of them.
		 *
		 * A message is announced once, when it appears or changes for the field being edited. The error summary of a refused save announces itself.
		 *
		 * @param {?string} edited The field the person is at, or nothing when no field is being edited.
		 * @return {boolean} Whether every field is valid.
		 */
		function check( edited ) {
			var result = problems();
			var found = result.messages;
			var allValid = true;
			var words;
			Object.keys( found ).forEach( function ( group ) {
				if ( found[ group ] ) {
					allValid = false;
				}
				if ( touched[ group ] ) {
					show( group, found[ group ] );
					if ( group === edited ) {
						speak( announcement( shown[ group ] || '', found[ group ] ) );
					}
					shown[ group ] = found[ group ] || '';
				}
			} );
			if ( save ) {
				save.disabled = ! allValid;
			}
			words = saveStatus( found, result.blank, strings );
			// The text is a live region, so it is written only when it changes.
			if ( status && status.textContent !== words ) {
				status.textContent = words;
			}
			return allValid;
		}

		/**
		 * Notes that a person has been at a field, so that its message may show.
		 *
		 * @param {?string} id The id of the input.
		 * @return {?string} The name of the field the input belongs to, or null.
		 */
		function touch( id ) {
			var found = null;
			Object.keys( groups ).forEach( function ( group ) {
				if ( id && groups[ group ].indexOf( id ) > -1 ) {
					touched[ group ] = true;
					found = group;
				}
			} );
			return found;
		}

		// A message the server printed after a refused save is already known, so editing the field does not announce it again.
		Object.keys( groups ).forEach( function ( group ) {
			var error = byId( 'rv-' + group + '-error' );
			shown[ group ] = error ? error.textContent : '';
		} );

		form.addEventListener( 'input', function ( event ) {
			check( touch( event.target.id ) );
		} );
		form.addEventListener( 'focusout', function ( event ) {
			check( touch( event.target.id ) );
		} );
		form.addEventListener( 'submit', function ( event ) {
			if ( ! check() ) {
				event.preventDefault();
				Object.keys( groups ).forEach( function ( group ) {
					touched[ group ] = true;
				} );
				check();
			}
		} );

		/**
		 * Listens to the visual editor, which does not send input events to the form.
		 *
		 * @param {Object} editor A TinyMCE editor.
		 */
		function listen( editor ) {
			if ( 'rv-value' !== editor.id ) {
				return;
			}
			editor.on( 'change keyup input blur', function () {
				touched.value = true;
				check( 'value' );
			} );
		}
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'tinymce-editor-init', function ( event, editor ) {
				listen( editor );
			} );
		}
		if ( window.tinymce && window.tinymce.get( 'rv-value' ) ) {
			listen( window.tinymce.get( 'rv-value' ) );
		}

		check();

		var summary = byId( 'rv-error-summary' );
		if ( summary ) {
			summary.focus();
		}
	}

	/**
	 * Sets up the "where it is used" list, the Delete button and the confirmation window.
	 *
	 * @param {HTMLElement} usage The element that holds the list.
	 */
	function initUsage( usage ) {
		var name = usage.getAttribute( 'data-name' );
		var status = byId( 'rv-usage-status' );
		var retry = byId( 'rv-usage-retry' );
		var button = byId( 'rv-delete' );
		var reason = byId( 'rv-delete-reason' );
		var dialog = byId( 'rv-delete-dialog' );
		var cancel = byId( 'rv-delete-cancel' );
		var lists = [ byId( 'rv-usage-list' ), byId( 'rv-delete-usage-list' ) ];
		var required = !! button && '1' === button.getAttribute( 'data-required' );

		/**
		 * Updates the Delete button and the sentence beside it.
		 *
		 * @param {string} state "loading", "failed" or "done".
		 * @param {number} count How many places use the value.
		 */
		function setDelete( state, count ) {
			var result = deleteState( { required: required, status: state, count: count } );
			if ( button ) {
				button.disabled = ! result.enabled || ! dialog || 'function' !== typeof dialog.showModal;
			}
			if ( reason ) {
				reason.textContent = strings[ result.message ] || '';
			}
		}

		/**
		 * Prints the hits in both lists, as links when they have an address and as text when they do not.
		 *
		 * @param {Array<Object>} hits The hits from the server.
		 */
		function fill( hits ) {
			var items = usageItems( hits );
			lists.forEach( function ( list ) {
				if ( ! list ) {
					return;
				}
				list.textContent = '';
				items.forEach( function ( item ) {
					var li = document.createElement( 'li' );
					var node;
					if ( item.url ) {
						node = document.createElement( 'a' );
						node.href = item.url;
					} else {
						node = document.createElement( 'span' );
					}
					node.textContent = item.text;
					li.appendChild( node );
					list.appendChild( li );
				} );
			} );
		}

		/**
		 * Shows that the search failed, and offers another try.
		 *
		 * @param {string} message What went wrong.
		 */
		function failed( message ) {
			if ( status ) {
				status.textContent = message || strings.searchFailed || '';
			}
			if ( retry ) {
				retry.hidden = false;
			}
			setDelete( 'failed', 0 );
			speak( status ? status.textContent : '' );
		}

		/**
		 * Asks the server where the value is used.
		 */
		function load() {
			var body = new window.FormData();
			body.append( 'action', data.action );
			body.append( 'nonce', data.nonce );
			body.append( 'name', name );
			if ( status ) {
				status.textContent = strings.searching || '';
			}
			if ( retry ) {
				retry.hidden = true;
			}
			fill( [] );
			setDelete( 'loading', 0 );
			window.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json().then( function ( json ) {
						return { ok: response.ok, json: json };
					} );
				} )
				.then( function ( answer ) {
					var hits = answer.json && answer.json.hits;
					if ( ! answer.ok || ! Array.isArray( hits ) ) {
						failed( answer.json && answer.json.message );
						return;
					}
					fill( hits );
					if ( status ) {
						status.textContent = 0 === hits.length ? strings.notUsed : strings.usedIn;
					}
					setDelete( 'done', hits.length );
					speak( status ? status.textContent : '' );
				} )
				.catch( function () {
					failed( '' );
				} );
		}

		if ( retry ) {
			retry.addEventListener( 'click', load );
		}
		if ( button && dialog && 'function' === typeof dialog.showModal ) {
			button.addEventListener( 'click', function () {
				dialog.showModal();
				if ( cancel ) {
					cancel.focus();
				}
			} );
			dialog.addEventListener( 'close', function () {
				button.focus();
			} );
			if ( cancel ) {
				cancel.addEventListener( 'click', function () {
					dialog.close();
				} );
			}
		}
		setDelete( 'loading', 0 );
		load();
	}

	/**
	 * Copies text to the clipboard, with a fallback for pages that are not secure.
	 *
	 * @param {string} text What to copy.
	 * @return {Promise<void>} Resolves when the text is copied.
	 */
	function copyText( text ) {
		var area;
		var done;
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.top = '0';
		document.body.appendChild( area );
		area.select();
		try {
			done = document.execCommand( 'copy' );
		} catch ( error ) {
			done = false;
		}
		document.body.removeChild( area );
		return done ? Promise.resolve() : Promise.reject( new Error( 'copy failed' ) );
	}

	/**
	 * Makes every Copy shortcode button copy its shortcode and say so.
	 */
	function initCopy() {
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '.rv-copy' ) : null;
			var label;
			if ( ! button ) {
				return;
			}
			label = button.firstChild;
			copyText( button.getAttribute( 'data-shortcode' ) ).then( function () {
				flashLabel( label, strings.copied, window.setTimeout.bind( window ), window.clearTimeout.bind( window ) );
				speak( strings.copied );
			}, function () {
				speak( strings.copyFailed );
			} );
		} );
	}

	/**
	 * Makes the "How reusable values work" link open the Help tab.
	 */
	function initHelpLink() {
		var link = document.querySelector( '.rv-help-link' );
		if ( ! link ) {
			return;
		}
		link.addEventListener( 'click', function ( event ) {
			var toggle = byId( 'contextual-help-link' );
			var first = document.querySelector( '#tab-link-reusable-values-what-this-page-does a' );
			var watcher;
			event.preventDefault();
			if ( toggle && 'true' !== toggle.getAttribute( 'aria-expanded' ) ) {
				// WordPress moves the focus to the panel when it has finished opening and only then marks the link expanded, so the focus moves on at that mark.
				watcher = new MutationObserver( function () {
					if ( 'true' === toggle.getAttribute( 'aria-expanded' ) ) {
						watcher.disconnect();
						if ( first ) {
							first.focus();
						}
					}
				} );
				watcher.observe( toggle, { attributes: true, attributeFilter: [ 'aria-expanded' ] } );
				toggle.click();
			} else if ( first ) {
				first.focus();
			}
		} );
	}

	/**
	 * Runs the catch-up check in the background and says how it went in a status line at the top of the page.
	 *
	 * The check starts when the page has the data for it, which only a person who can see the store's data gets. It asks for one
	 * batch at a time and never retries by itself. When it recorded something and the person is looking at the History or the store
	 * tab, a link offers to reload so that the new entries show.
	 */
	function initCatchUp() {
		var info = window.reusableValuesCatchUpData;
		var loop = window.reusableValuesCatchUp;
		var host = document.querySelector( '.rv-admin' );
		var status;
		var tab;
		if ( ! info || ! loop || ! host ) {
			return;
		}
		tab = new URLSearchParams( window.location.search ).get( 'tab' );
		status = document.createElement( 'p' );
		status.className = 'rv-catch-up-status';
		status.setAttribute( 'role', 'status' );
		host.insertBefore( status, host.querySelector( '.rv-intro' ) );

		/**
		 * Shows a message in the status line and announces it.
		 *
		 * @param {string} text The message.
		 */
		function show( text ) {
			status.textContent = text;
			speak( text );
		}

		/**
		 * Asks the server for one batch.
		 *
		 * @param {string} cursor Where to start.
		 * @return {Promise<Object>} The answer: next, recorded and failed.
		 */
		function post( cursor ) {
			var body = new URLSearchParams();
			body.set( 'action', info.action );
			body.set( 'nonce', info.nonce );
			body.set( 'cursor', cursor );
			return window.fetch( info.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'The check failed.' );
				}
				return response.json();
			} );
		}

		loop.runCatchUp( post, show, info.strings ).then( function ( result ) {
			var link;
			if ( result.stopped ) {
				return;
			}
			if ( result.recorded < 1 ) {
				status.textContent = '';
				return;
			}
			show( info.strings.found );
			if ( 'history' === tab || 'woocommerce' === tab ) {
				link = document.createElement( 'a' );
				link.href = window.location.href;
				link.textContent = info.strings.show;
				status.appendChild( document.createTextNode( ' ' ) );
				status.appendChild( link );
			}
		} );
	}

	/**
	 * Starts whatever the current screen has.
	 */
	function init() {
		var form = byId( 'rv-form' );
		var usage = byId( 'rv-usage' );
		if ( form && window.reusableValuesValidation ) {
			initForm( form );
		}
		if ( usage ) {
			initUsage( usage );
		}
		initCopy();
		initHelpLink();
		initCatchUp();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );

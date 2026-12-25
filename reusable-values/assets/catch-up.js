/**
 * The catch-up loop of the Reusable Values admin page: it asks the server for one batch at a time, adds up what was
 * recorded, and stops at the first sign of trouble. It never retries by itself.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	var DEFAULTS = {
		checking: 'Checking WooCommerce for changes the history has not seen…',
		failed: 'The check could not finish. Open the page again to retry.'
	};

	/**
	 * Runs the check from its start to its end.
	 *
	 * @param {function(string): Promise<{next: string, recorded: number, failed: boolean}>} post      Asks for one batch, given the cursor. A rejection is a failed request.
	 * @param {function(string): void}                                                       onStatus  Gets each message to show.
	 * @param {Object<string, string>}                                                       [strings] The page's own words for `checking` and `failed`.
	 * @return {Promise<{recorded: number, stopped: boolean}>} The total recorded, and whether the check stopped before its end.
	 */
	function runCatchUp( post, onStatus, strings ) {
		var words = {
			checking: ( strings && strings.checking ) || DEFAULTS.checking,
			failed: ( strings && strings.failed ) || DEFAULTS.failed
		};
		var recorded = 0;

		/**
		 * Stops the run with the failure message.
		 *
		 * @return {{recorded: number, stopped: boolean}} The result.
		 */
		function stop() {
			onStatus( words.failed );
			return { recorded: recorded, stopped: true };
		}

		/**
		 * Asks for the batch at a cursor, and goes on from its answer.
		 *
		 * @param {string} cursor Where to start; empty for the beginning.
		 * @return {Promise<{recorded: number, stopped: boolean}>} The result.
		 */
		function step( cursor ) {
			return post( cursor ).then( function ( answer ) {
				recorded += Number( answer && answer.recorded ) || 0;
				// A failed batch ends the run: later batches would not know what it skipped.
				if ( ! answer || answer.failed ) {
					return stop();
				}
				if ( ! answer.next ) {
					return { recorded: recorded, stopped: false };
				}
				if ( answer.next === cursor ) {
					return stop();
				}
				return step( String( answer.next ) );
			}, stop );
		}

		onStatus( words.checking );
		return step( '' );
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { runCatchUp: runCatchUp };
	}
	if ( 'undefined' !== typeof window ) {
		window.reusableValuesCatchUp = { runCatchUp: runCatchUp };
	}
}() );

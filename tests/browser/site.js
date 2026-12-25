/**
 * The address of the site that the browser tests drive. The port comes from docker/test.env, which Docker Compose reads too.
 *
 * @license GPL-2.0-or-later
 */
'use strict';

const fs = require( 'node:fs' );
const path = require( 'node:path' );

const settings = fs.readFileSync( path.resolve( __dirname, '../../docker/test.env' ), 'utf8' );
const port = settings.match( /^RV_PORT=(\d+)\s*$/m );
if ( ! port ) {
	throw new Error( 'docker/test.env has no RV_PORT.' );
}

module.exports = { ORIGIN: 'http://localhost:' + port[ 1 ] };

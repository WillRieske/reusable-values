<?php
/**
 * Bootstrap for the integration suite: loads the real test site.
 *
 * Run it in the `cli` container of the tests' own site (see docker/test.env), where WordPress lives in /var/www/html.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

// This file sets up WordPress's own globals and constants, and probes the database before WordPress
// would die on it, so the plugin's prefix rules do not apply.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.RestrictedClasses, WordPress.DB.RestrictedFunctions

// WordPress runs its own startup when wp-load.php is included, and that has to happen in the
// global scope. PHPUnit includes this file from inside a function, so the globals WordPress
// needs are bound by reference first.
global $table_prefix, $wpdb, $wp_version, $wp_filter, $wp_actions, $wp_current_filter, $wp_query, $wp;

// The suite empties the plugin's tables, so it runs only on the site that is there for it.
if ( '1' !== getenv( 'RV_TEST_SITE' ) ) {
	fwrite( STDERR, "This is not the test site, and the integration suite empties the site it runs on. Add --env-file docker/test.env after docker compose.\n" );
	exit( 1 );
}

$wp_root = '/var/www/html';

if ( ! is_file( $wp_root . '/wp-load.php' ) ) {
	fwrite( STDERR, "The integration suite needs the test site in {$wp_root}. Run it with `docker compose --env-file docker/test.env run --rm -T cli`.\n" );
	exit( 1 );
}

$installed = false;
try {
	$probe     = new mysqli( (string) getenv( 'WORDPRESS_DB_HOST' ), (string) getenv( 'WORDPRESS_DB_USER' ), (string) getenv( 'WORDPRESS_DB_PASSWORD' ), (string) getenv( 'WORDPRESS_DB_NAME' ) );
	$result    = $probe->query( "SHOW TABLES LIKE 'wp\\_options'" );
	$installed = $result instanceof mysqli_result && $result->num_rows > 0;
	$probe->close();
} catch ( mysqli_sql_exception $e ) {
	$installed = false;
}
if ( ! $installed ) {
	fwrite( STDERR, "The test site is not installed. Run `docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/setup.sh` first.\n" );
	exit( 1 );
}

define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']       = 'localhost:' . getenv( 'RV_PORT' );
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

require $wp_root . '/wp-load.php';
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

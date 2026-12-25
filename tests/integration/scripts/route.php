<?php
/**
 * Prints the route the plugin detects, after setting up one scenario.
 *
 * Argument: `rest` (REST_REQUEST is true), `cli` (nothing else is set) or `admin` (an admin screen is open).
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- WP-CLI's eval-file command provides $args.
/** @var list<string> $args */

if ( 'rest' === $args[0] ) {
	define( 'REST_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
}
if ( 'admin' === $args[0] ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	set_current_screen( 'dashboard' );
}

fwrite( STDOUT, 'route=' . ( new \ReusableValues\RouteDetector() )->route()->value . "\n" );

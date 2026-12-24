<?php
/**
 * Compares every value with its history and prints how many changes it recorded.
 *
 * It prints `recorded N`. The queries that lock or read the history are slowed by 100 ms, so
 * simultaneous requests overlap.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

global $wpdb;

add_filter(
	'query',
	static function ( $query ) use ( $wpdb ) {
		if ( false !== stripos( (string) $query, 'FOR UPDATE' ) || false !== strpos( (string) $query, $wpdb->prefix . 'reusable_values_history' ) ) {
			usleep( 100000 );
		}
		return $query;
	}
);

$reusable_values_db    = new \ReusableValues\Store\Db( $wpdb );
$reusable_values_store = new \ReusableValues\Store\ValueStore(
	$reusable_values_db,
	new \ReusableValues\Store\History( $reusable_values_db, new \ReusableValues\ChangeLog() ),
	new \ReusableValues\Store\Schema( $reusable_values_db ),
	new \ReusableValues\Core\Validator( new \ReusableValues\WpHtmlCleaner() )
);

$reusable_values_changes = $reusable_values_store->recordOutsideChanges( \ReusableValues\Store\Actor::system( \ReusableValues\Core\Route::Cli ) );
fwrite( STDOUT, 'recorded ' . count( $reusable_values_changes ) . "\n" );

<?php
/**
 * Locks one item, prints `locked`, holds the lock for a number of seconds and ends.
 *
 * Arguments: the item as "source:item", then the seconds to hold it (a decimal number is fine).
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

global $wpdb;

// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- WP-CLI's eval-file command provides $args.
/** @var list<string> $args */

// Slows the queries that matter, so that overlapping requests really overlap.
add_filter(
	'query',
	static function ( $query ) use ( $wpdb ) {
		if ( false !== stripos( (string) $query, 'FOR UPDATE' ) || false !== strpos( (string) $query, $wpdb->prefix . 'reusable_values_history' ) ) {
			usleep( 100000 );
		}
		return $query;
	}
);

$reusable_values_db                                    = new \ReusableValues\Store\Db( $wpdb );
list( $reusable_values_source, $reusable_values_item ) = explode( ':', $args[0], 2 );
$reusable_values_seconds                               = (float) $args[1];

$reusable_values_result = $reusable_values_db->locked(
	array( new \ReusableValues\Store\ItemKey( $reusable_values_source, $reusable_values_item ) ),
	static function () use ( $reusable_values_seconds ): bool {
		fwrite( STDOUT, "locked\n" );
		fflush( STDOUT );
		usleep( (int) ( $reusable_values_seconds * 1000000 ) );
		return true;
	}
);

fwrite( STDOUT, null === $reusable_values_result ? "failed\n" : "done\n" );

<?php
/**
 * Locks the same two items in the order it is given, for several rounds, and reports each round.
 *
 * Arguments: the two items as "source:item", then the number of rounds. Before round N the script
 * waits for the file named by the environment variable ROUND_FILE with N added to its end, so that
 * the test can start every process's round together. It prints `round N ok` or `round N failed`.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

global $wpdb;

// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- WP-CLI's eval-file command provides $args.
/** @var list<string> $args */

add_filter(
	'query',
	static function ( $query ) use ( $wpdb ) {
		if ( false !== stripos( (string) $query, 'FOR UPDATE' ) || false !== strpos( (string) $query, $wpdb->prefix . 'reusable_values_history' ) ) {
			usleep( 100000 );
		}
		return $query;
	}
);

$reusable_values_db      = new \ReusableValues\Store\Db( $wpdb );
$reusable_values_history = new \ReusableValues\Store\History( $reusable_values_db, new \ReusableValues\ChangeLog() );
$reusable_values_keys    = array();
foreach ( array( $args[0], $args[1] ) as $reusable_values_text ) {
	list( $reusable_values_source, $reusable_values_item ) = explode( ':', $reusable_values_text, 2 );
	$reusable_values_keys[]                                = new \ReusableValues\Store\ItemKey( $reusable_values_source, $reusable_values_item );
}
$reusable_values_prefix = (string) getenv( 'ROUND_FILE' );

for ( $reusable_values_round = 0; $reusable_values_round < (int) $args[2]; $reusable_values_round++ ) {
	$reusable_values_deadline = microtime( true ) + 60;
	while ( ! file_exists( $reusable_values_prefix . $reusable_values_round ) && microtime( true ) < $reusable_values_deadline ) {
		usleep( 5000 );
	}
	$reusable_values_result = $reusable_values_db->locked(
		$reusable_values_keys,
		static function () use ( $reusable_values_history, $reusable_values_keys ): bool {
			foreach ( $reusable_values_keys as $reusable_values_key ) {
				$reusable_values_history->latest( $reusable_values_key );
			}
			usleep( 50000 );
			return true;
		}
	);
	fwrite( STDOUT, 'round ' . $reusable_values_round . ( null === $reusable_values_result ? " failed\n" : " ok\n" ) );
	fflush( STDOUT );
}

fwrite( STDOUT, "done\n" );

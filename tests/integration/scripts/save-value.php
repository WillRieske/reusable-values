<?php
/**
 * Creates or updates one value and reports what the store said.
 *
 * Arguments: `create` or `update`, the name, the type, the value as typed and, for `update`, the
 * version the form carried. It prints `result saved`, or `result` and the refusal code. The
 * queries that lock or read the history are slowed by 100 ms, so simultaneous requests overlap.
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
$reusable_values_store   = new \ReusableValues\Store\ValueStore(
	$reusable_values_db,
	$reusable_values_history,
	new \ReusableValues\Store\Schema( $reusable_values_db ),
	new \ReusableValues\Core\Validator( new \ReusableValues\WpHtmlCleaner() )
);
$reusable_values_type    = \ReusableValues\Core\Type::from( $args[2] );
$reusable_values_draft   = new \ReusableValues\Store\Draft(
	$args[1],
	$reusable_values_type,
	$args[3],
	\ReusableValues\Core\Limits::fromArray( $reusable_values_type, array() ),
	'Label ' . $args[1],
	'Description.'
);
$reusable_values_actor   = new \ReusableValues\Store\Actor( 1, 'Script', \ReusableValues\Core\Route::Cli );

$reusable_values_outcome = 'create' === $args[0]
	? $reusable_values_store->create( $reusable_values_draft, $reusable_values_actor )
	: $reusable_values_store->update( $reusable_values_draft, (int) ( $args[4] ?? 0 ), $reusable_values_actor );

$reusable_values_error = $reusable_values_outcome->errors['value'] ?? $reusable_values_outcome->errors['form'] ?? $reusable_values_outcome->errors['name'] ?? null;
if ( $reusable_values_error instanceof \ReusableValues\Core\Validation ) {
	$reusable_values_error = $reusable_values_error->error;
}
fwrite( STDOUT, 'result ' . ( $reusable_values_outcome->saved ? 'saved' : (string) $reusable_values_error ) . "\n" );

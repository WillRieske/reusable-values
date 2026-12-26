<?php
/**
 * Prints its arguments and one environment value, so HarnessTest can check the harness.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- WP-CLI's eval-file command provides $args.
/** @var list<string> $args */

fwrite( STDOUT, 'args=' . implode( ',', $args ) . "\n" );
fwrite( STDOUT, 'env=' . getenv( 'HARNESS_VALUE' ) . "\n" );
fwrite( STDOUT, "done\n" );

if ( '' !== (string) getenv( 'HARNESS_TIMING' ) ) {
	// hrtime() never goes backwards. The wall clock can, when the container's clock is corrected during the pause.
	// Priority 2 runs after the pause that _common.php adds at priority 1.
	fwrite( STDOUT, 'work=' . sprintf( '%.6f', hrtime( true ) / 1e9 ) . "\n" );
	add_action(
		'shutdown',
		static function (): void {
			fwrite( STDOUT, 'end=' . sprintf( '%.6f', hrtime( true ) / 1e9 ) . "\n" );
		},
		2
	);
}

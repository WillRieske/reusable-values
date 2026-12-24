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

<?php
/**
 * Writes to standard error and exits with status 4, so HarnessTest can check how failures show.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

fwrite( STDERR, "boom\n" );
exit( 4 );

<?php
/**
 * Shared start of every script that `wp eval-file` runs for the integration tests.
 *
 * It prints `ready`, then waits until the file named in the environment variable START_FILE
 * exists, so several scripts can begin their work at the same moment. PAUSE_BEFORE_FINISH
 * (seconds) makes the process sleep at the end of the request, in a `shutdown` action at
 * priority 1, which keeps its work visible as "just saved" for that long.
 *
 * It also defines `reusable_values_slow_queries()`, which the scripts that race against each other call.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

if ( '1' !== getenv( 'RV_TEST_SITE' ) ) {
	fwrite( STDERR, "This is not the test site, and these scripts change the site they run on. Add --env-file docker/test.env after docker compose.\n" );
	exit( 1 );
}

$reusable_values_start_file = getenv( 'START_FILE' );
$reusable_values_pause      = (float) getenv( 'PAUSE_BEFORE_FINISH' );

fwrite( STDOUT, "ready\n" );
fflush( STDOUT );

if ( is_string( $reusable_values_start_file ) && '' !== $reusable_values_start_file ) {
	$reusable_values_deadline = microtime( true ) + 60;
	while ( ! file_exists( $reusable_values_start_file ) ) {
		if ( microtime( true ) > $reusable_values_deadline ) {
			fwrite( STDERR, "The start file never appeared.\n" );
			exit( 3 );
		}
		usleep( 10000 );
	}
}

if ( $reusable_values_pause > 0 ) {
	add_action(
		'shutdown',
		static function () use ( $reusable_values_pause ): void {
			usleep( (int) ( $reusable_values_pause * 1000000 ) );
		},
		1
	);
}

/**
 * Slows the queries that matter (the locking reads and everything on the history table) by 100 milliseconds, so that overlapping requests really overlap.
 */
function reusable_values_slow_queries(): void {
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
}

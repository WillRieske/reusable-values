<?php
/**
 * Builds a backup file of a chosen size in the temporary folder, reads it the way the Backup tab does, and prints what came of it. The test starts it with PHP's limit at 256 MB, which also makes WordPress's own maximum 256 MB, like a common site.
 *
 * Arguments: the shape (`marker` for the file the plugin writes, `spaced` for the same file with a space after each colon, so that it has no marker), and the number of history entries.
 * It prints `parsed N` with the number of value rows, or `refused CODE`. The size of the file and the peak memory follow on the next lines.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

$reusable_values_shape = (string) ( $args[0] ?? 'marker' );
$reusable_values_count = (int) ( $args[1] ?? 1000 );
$reusable_values_colon = 'spaced' === $reusable_values_shape ? ': ' : ':';
$reusable_values_comma = 'spaced' === $reusable_values_shape ? ', ' : ',';
$reusable_values_path  = tempnam( sys_get_temp_dir(), 'rvbig' );
$reusable_values_out   = fopen( $reusable_values_path, 'w' );
if ( false === $reusable_values_out ) {
	fwrite( STDERR, "The file could not be opened.\n" );
	exit( 2 );
}

fwrite( $reusable_values_out, '{"format"' . $reusable_values_colon . '"reusable-values-backup"' . $reusable_values_comma . '"format_version"' . $reusable_values_colon . '1' . $reusable_values_comma . '"values"' . $reusable_values_colon . '[' );
fwrite( $reusable_values_out, '{"name":"phone","type":"short-text","value":"555","limits":{},"label":"Phone","description":"The phone number."}' );
fwrite( $reusable_values_out, '],"woocommerce"' . $reusable_values_colon . '[{"source":"product","item":"7","fields":{"regular_price":"10"}}' );
fwrite( $reusable_values_out, '],"history"' . $reusable_values_colon . '[' );
for ( $reusable_values_i = 0; $reusable_values_i < $reusable_values_count; $reusable_values_i++ ) {
	fwrite(
		$reusable_values_out,
		( 0 === $reusable_values_i ? '' : ',' ) . '{"id":' . ( $reusable_values_i + 1 ) . ',"source":"value","item":"phone","field":"value","old":"one","new":"two","change_type":"Edit","user_id":1,"user_name":"Someone","created_at":"2026-12-24T12:00:00Z","reason":"","route":"admin","restore_id":null,"restore_file":null}'
	);
}
fwrite( $reusable_values_out, ']}' );
fclose( $reusable_values_out );

ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- WP-CLI lifts the limit; the restore has to live with the admin limit.
$reusable_values_text = (string) file_get_contents( $reusable_values_path, false, null, 0, \ReusableValues\Backup\BackupFile::MAX_BYTES + 1 );
$reusable_values_size = filesize( $reusable_values_path );
unlink( $reusable_values_path );

$reusable_values_file = \ReusableValues\Backup\BackupFile::parse( $reusable_values_text );
fwrite( STDOUT, is_string( $reusable_values_file ) ? 'refused ' . $reusable_values_file . "\n" : 'parsed ' . count( $reusable_values_file->rows ) . "\n" );
fwrite( STDOUT, 'size ' . $reusable_values_size . "\n" );
fwrite( STDOUT, 'peak ' . memory_get_peak_usage() . "\n" );

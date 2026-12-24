<?php
/**
 * The plugin's one way to write to the error log.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

/**
 * Writes events as key and value pairs, never as prose.
 */
final class Log {

	/**
	 * Every event the plugin writes, with what it means. A fitness test keeps this list and the calls to {@see self::event()} in step.
	 *
	 * @var array<string,string>
	 */
	public const EVENTS = array(
		'lock_failed'          => 'The locks for a write could not be taken, so that write did not run: the wait ran out, or other code had a transaction open (reason transaction_open).',
		'write_failed'         => 'A change was not saved because a database write failed, or the tables could not be created. Nothing was kept.',
		'read_failed'          => 'A read from the plugin tables failed. The caller went on with nothing.',
		'restore_failed'       => 'A value of a backup file could not be restored, and the whole restore was undone.',
		'value_unusable'       => 'A stored value did not meet its type and limits, so the reader gave the registered default instead.',
		'recorder_skipped'     => 'A WooCommerce save was not recorded in the history. The catch-up check finds it later.',
		'catch_up_failed'      => 'A batch of the WooCommerce catch-up check could not be read or saved.',
		'usage_failed'         => 'The search for where a value is used failed.',
		'backup_export_failed' => 'A backup file could not be made.',
		'history_csv_failed'   => 'The history could not be exported as a CSV file.',
	);

	/**
	 * Writes one line to the error log: "reusable_values " and a JSON object with the event and the context.
	 *
	 * The event is one of the names in {@see self::EVENTS}.
	 *
	 * @param string               $event   The event name.
	 * @param array<string, mixed> $context What to record with it.
	 */
	public static function event( string $event, array $context = array() ): void {
		$json = wp_json_encode( array_merge( array( 'event' => $event ), $context ) );
		if ( ! is_string( $json ) ) {
			$json = '{"event":"' . $event . '","log_error":"The context could not be encoded."}';
		}
		// The log is the only place a failure of this plugin can be reported without breaking the request.
		error_log( 'reusable_values ' . $json ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

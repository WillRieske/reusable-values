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
	 * Writes one line to the error log: "reusable_values " and a JSON object with the event and the context.
	 *
	 * The events are lock_failed, write_failed, value_unusable, recorder_skipped and catch_up_failed.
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

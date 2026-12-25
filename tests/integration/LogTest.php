<?php
/**
 * Tests for the plugin's log line.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use ReusableValues\Log;

// The tests point the error log at a temporary file and put it back.
// phpcs:disable WordPress.PHP.IniSet.Risky

/**
 * Checks that each event is one machine-readable line.
 */
final class LogTest extends IntegrationTestCase {

	// region event

	/**
	 * When an event is logged with context, event should write one line that starts with the tag and holds the event and the context as JSON.
	 *
	 * Method under test: {@see Log::event()}
	 */
	public function test_an_event_is_one_tagged_json_line(): void {
		// Arrange.
		$file     = (string) tempnam( sys_get_temp_dir(), 'rvlog' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );

		// Act.
		try {
			Log::event( 'lock_failed', array( 'item' => 'a' ) );
		} finally {
			ini_set( 'error_log', $previous );
		}
		$text = (string) file_get_contents( $file );
		unlink( $file );

		// Assert. PHP puts a time stamp in front of the line when it logs to a file.
		$this->assertSame( 1, preg_match( '/^(?:\[[^\]]+\] )?reusable_values (\{.*\})\n$/', $text, $found ), $text );
		$this->assertSame(
			array(
				'event' => 'lock_failed',
				'item'  => 'a',
			),
			json_decode( $found[1] ?? '', true )
		);
	}

	/**
	 * When the context holds a line break, event should still write one line.
	 *
	 * Method under test: {@see Log::event()}
	 */
	public function test_a_line_break_in_the_context_stays_on_one_line(): void {
		// Arrange.
		$file     = (string) tempnam( sys_get_temp_dir(), 'rvlog' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );

		// Act.
		try {
			Log::event( 'write_failed', array( 'message' => "first\nsecond" ) );
		} finally {
			ini_set( 'error_log', $previous );
		}
		$text = (string) file_get_contents( $file );
		unlink( $file );

		// Assert.
		$this->assertSame( 1, substr_count( $text, "\n" ), $text );
	}

	/**
	 * When the context cannot be encoded as JSON, event should still write one line that names the event and says why.
	 *
	 * Method under test: {@see Log::event()}
	 */
	public function test_a_context_that_cannot_be_encoded_still_gives_a_line(): void {
		// Arrange.
		$events   = array();
		$resource = fopen( 'php://memory', 'r' );

		// Act.
		$this->loggedEvents(
			static function () use ( $resource ): void {
				Log::event( 'read_failed', array( 'handle' => $resource ) );
			},
			$events
		);

		// Assert.
		$this->assertSame(
			array(
				array(
					'event'     => 'read_failed',
					'log_error' => 'The context could not be encoded.',
				),
			),
			$events
		);
	}

	// endregion event
}

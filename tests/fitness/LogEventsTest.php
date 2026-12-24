<?php
/**
 * Checks that the log's list of events matches the events the code writes.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Fitness;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Keeps `Log::EVENTS` and the `Log::event()` calls in step, so that a person can rely on the list.
 */
final class LogEventsTest extends TestCase {

	private const SRC = __DIR__ . '/../../reusable-values/src';

	// region event names

	/**
	 * When every `Log::event()` call in src/ is read, each should name an event that `Log::EVENTS` lists.
	 *
	 * Rule under test: every event the plugin writes is listed, with its meaning, in `Log::EVENTS`.
	 */
	public function test_every_event_written_is_listed(): void {
		// Arrange.
		$listed = self::listed_events();

		// Act.
		$unlisted = array_values( array_diff( array_keys( self::written_events() ), $listed ) );

		// Assert.
		$this->assertNotEmpty( $listed, 'Log::EVENTS was not found or is empty, so the check proves nothing.' );
		$this->assertSame( array(), $unlisted, 'These events are written but not listed in Log::EVENTS.' );
	}

	/**
	 * When every `Log::event()` call in src/ is read, each name in `Log::EVENTS` should be written somewhere.
	 *
	 * Rule under test: `Log::EVENTS` lists no event the plugin never writes.
	 */
	public function test_every_event_listed_is_written(): void {
		// Arrange.
		$written = array_keys( self::written_events() );

		// Act.
		$unused = array_values( array_diff( self::listed_events(), $written ) );

		// Assert.
		$this->assertNotEmpty( $written, 'No Log::event() call was found, so the check proves nothing.' );
		$this->assertSame( array(), $unused, 'These events are listed in Log::EVENTS but never written.' );
	}

	/**
	 * When each event's meaning in `Log::EVENTS` is read, it should be one line of text.
	 *
	 * Rule under test: each listed event has one line of meaning.
	 */
	public function test_every_listed_event_has_one_line_of_meaning(): void {
		// Arrange.
		$source = (string) file_get_contents( self::SRC . '/Log.php' );

		// Act.
		$found = preg_match_all( "/^\\t\\t'([a-z_]+)'\\s*=>\\s*'([^'\\n]{10,})',\$/m", $source, $matches );

		// Assert.
		$this->assertNotEmpty( self::listed_events(), 'Log::EVENTS was not found or is empty, so the check proves nothing.' );
		$this->assertSame( count( self::listed_events() ), $found, 'Each entry of Log::EVENTS must be one line: a name, =>, and its meaning in single quotes.' );
	}

	/**
	 * When every `Log::event(` call in src/ is read, each should give its event name as a plain string.
	 *
	 * Rule under test: a name built at run time would hide an event from the checks above.
	 */
	public function test_every_call_names_its_event_as_a_literal(): void {
		// Arrange.
		$calls    = 0;
		$literals = 0;

		// Act.
		foreach ( self::source_files() as $file ) {
			$source    = (string) file_get_contents( $file );
			$calls    += preg_match_all( '/Log::event\(/', $source );
			$literals += preg_match_all( "/Log::event\\(\\s*'[a-z_]+'/", $source );
		}

		// Assert.
		$this->assertGreaterThan( 0, $calls );
		$this->assertSame( $calls, $literals );
	}

	// endregion event names

	/**
	 * Gives the names in the `Log::EVENTS` list, read from the file because a plugin file cannot be loaded here.
	 *
	 * @return list<string>
	 */
	private static function listed_events(): array {
		$source = (string) file_get_contents( self::SRC . '/Log.php' );
		if ( 1 !== preg_match( '/const EVENTS\s*=\s*array\((.*?)\n\t\);/s', $source, $block ) ) {
			return array();
		}
		preg_match_all( "/^\\t\\t'([a-z_]+)'\\s*=>/m", $block[1], $names );

		return $names[1];
	}

	/**
	 * Gives each event name that a `Log::event( '...'` call writes, with the files that write it.
	 *
	 * @return array<string,list<string>>
	 */
	private static function written_events(): array {
		$out = array();
		foreach ( self::source_files() as $file ) {
			preg_match_all( "/Log::event\\(\\s*'([a-z_]+)'/", (string) file_get_contents( $file ), $found );
			foreach ( $found[1] as $name ) {
				$out[ $name ][] = basename( $file );
			}
		}

		return $out;
	}

	/**
	 * Gives the paths of the plugin's PHP files that can write events: all of src/ except the log itself.
	 *
	 * @return list<string>
	 */
	private static function source_files(): array {
		$files = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::SRC, RecursiveDirectoryIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() && 'Log.php' !== $file->getFilename() ) {
				$files[] = $file->getPathname();
			}
		}

		return $files;
	}
}

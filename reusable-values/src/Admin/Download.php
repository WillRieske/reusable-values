<?php
/**
 * The plumbing that the History and Backup tabs share to send a file.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Store\DbError;

/**
 * Builds a whole file first, and only when it is complete sends its headers, its length and its content.
 *
 * A file that cannot be built is never offered, so nobody can keep a CSV or a backup that stops half-way and looks whole. The file is
 * built in a stream that PHP moves to a temporary file when it grows, so a long history does not have to fit in memory.
 */
final class Download {

	/**
	 * How many bytes of the file go out at a time.
	 */
	private const PIECE = 65536;

	/**
	 * Ends the request after the file.
	 *
	 * @var \Closure():void
	 */
	private \Closure $finish;

	/**
	 * Sends one header line.
	 *
	 * @var \Closure(string):void
	 */
	private \Closure $sendHeader;

	/**
	 * The output buffer level at construction, which a download goes back to.
	 *
	 * @var int
	 */
	private int $baseLevel;

	/**
	 * Creates the download.
	 *
	 * @param callable():void|null       $finish     Ends the request after the file. The default ends it with `exit`.
	 * @param callable(string):void|null $sendHeader Sends one header line. The default is PHP's `header()`.
	 */
	public function __construct( ?callable $finish = null, ?callable $sendHeader = null ) {
		$this->baseLevel  = ob_get_level();
		$this->finish     = null === $finish
			? static function (): void {
				exit;
			}
			: \Closure::fromCallable( $finish );
		$this->sendHeader = null === $sendHeader
			? static function ( string $line ): void {
				header( $line );
			}
			: \Closure::fromCallable( $sendHeader );
	}

	/**
	 * Builds the file, and when that worked sends it and ends the request.
	 *
	 * @param string                               $contentType The `Content-Type` value.
	 * @param string                               $filename    The name the browser saves the file under. It must hold only safe characters.
	 * @param callable(callable(string):void):void $build       Writes the file: it gets a function that takes each piece of the file.
	 * @return DbError|null Null when the file was sent and the request ended instead of returning (only a test's `$finish` returns); the failure when the file could not be built, in which case nothing was sent.
	 */
	public function send( string $contentType, string $filename, callable $build ): ?DbError {
		// A long history takes longer than a host's time limit, and a request that PHP stops half-way would leave nothing at all to say so.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A big file takes as long as it takes.
		}
		$stream = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream that PHP spills to disk, not a file of the site.
		if ( false === $stream ) {
			return new DbError( 'The temporary stream for the file could not be opened.' );
		}
		$emit = static function ( string $text ) use ( $stream ): void {
			fwrite( $stream, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- As above.
		};
		try {
			$build( $emit );
		} catch ( DbError $e ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
			return $e;
		}
		$length = ftell( $stream );
		rewind( $stream );

		$this->clearOutput();
		( $this->sendHeader )( 'Content-Type: ' . $contentType );
		( $this->sendHeader )( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		( $this->sendHeader )( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		( $this->sendHeader )( 'X-Content-Type-Options: nosniff' );
		if ( false !== $length && ! self::compresses() ) {
			( $this->sendHeader )( 'Content-Length: ' . $length );
		}
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response itself, not a file.
		if ( false !== $out ) {
			while ( ! feof( $stream ) ) {
				$piece = fread( $stream, self::PIECE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- As above.
				if ( false === $piece || '' === $piece ) {
					break;
				}
				fwrite( $out, $piece ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The response itself, not a file.
			}
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
		( $this->finish )();

		return null;
	}

	/**
	 * Throws away what was printed before the file, so that none of it ends up in the file. Buffers that were open before the download was made stay open.
	 */
	private function clearOutput(): void {
		while ( ob_get_level() > $this->baseLevel ) {
			ob_end_clean();
		}
		if ( ob_get_level() > 0 ) {
			ob_clean();
		}
	}

	/**
	 * Tells whether PHP compresses its own output, which would make the length of the file wrong. It tries to switch the compression off first.
	 */
	private static function compresses(): bool {
		if ( ! self::compressionIsOn() ) {
			return false;
		}
		if ( ! headers_sent() ) {
			ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- A file's length must be the length that arrives.
		}

		return self::compressionIsOn();
	}

	/**
	 * Tells whether the setting `zlib.output_compression` is on, as PHP reads it: `1`, `on`, or a buffer size.
	 */
	private static function compressionIsOn(): bool {
		$setting = ini_get( 'zlib.output_compression' );
		if ( false === $setting || '' === $setting ) {
			return false;
		}

		return filter_var( $setting, FILTER_VALIDATE_BOOLEAN ) || ( is_numeric( $setting ) && (int) $setting > 0 );
	}
}

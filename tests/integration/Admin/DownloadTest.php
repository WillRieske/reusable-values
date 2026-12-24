<?php
/**
 * Tests for the download plumbing the History and Backup tabs share.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\Admin\Download;
use ReusableValues\Admin\DownloadError;
use ReusableValues\Store\DbError;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Sends files through recording header and finish functions, so that nothing real is sent or ended.
 */
final class DownloadTest extends IntegrationTestCase {

	/**
	 * The header lines sent.
	 *
	 * @var list<string>
	 */
	private array $headers = array();

	/**
	 * How many times the request was ended.
	 *
	 * @var int
	 */
	private int $finished = 0;

	/**
	 * Clears what the recorders saw.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->headers  = array();
		$this->finished = 0;
	}

	// region send

	/**
	 * When the file is built without a failure, send should send the four headers and the length, then the content, then end the request.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_it_sends_the_headers_the_length_and_the_content(): void {
		// Arrange.
		ob_start();
		$download = $this->download();

		// Act.
		try {
			$failure = $download->send(
				'text/csv; charset=utf-8',
				'file.csv',
				static function ( callable $emit ): void {
					$emit( 'one,' );
					$emit( 'two' );
				}
			);
		} finally {
			$out = (string) ob_get_clean();
		}

		// Assert.
		$this->assertNull( $failure );
		$this->assertSame( 'one,two', $out );
		$this->assertSame( 1, $this->finished );
		$this->assertContains( 'Content-Type: text/csv; charset=utf-8', $this->headers );
		$this->assertContains( 'Content-Disposition: attachment; filename="file.csv"', $this->headers );
		$this->assertContains( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', $this->headers );
		$this->assertContains( 'X-Content-Type-Options: nosniff', $this->headers );
		$this->assertContains( 'Content-Length: 7', $this->headers );
	}

	/**
	 * When the file is bigger than one piece, send should still send all of it, and say its whole length.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_a_file_of_many_pieces_arrives_whole(): void {
		// Arrange.
		$text = str_repeat( 'abcdefghij', 30000 );
		ob_start();
		$download = $this->download();

		// Act.
		try {
			$download->send(
				'text/plain',
				'big.txt',
				static function ( callable $emit ) use ( $text ): void {
					foreach ( str_split( $text, 1000 ) as $piece ) {
						$emit( $piece );
					}
				}
			);
		} finally {
			$out = (string) ob_get_clean();
		}

		// Assert.
		$this->assertTrue( $text === $out );
		$this->assertContains( 'Content-Length: 300000', $this->headers );
	}

	/**
	 * When building the file fails half-way, send should send no header and no byte, not end the request, and give the failure back.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_a_failed_build_sends_nothing(): void {
		// Arrange.
		ob_start();
		$download = $this->download();
		$error    = new DbError( 'The read failed.' );

		// Act.
		try {
			$failure = $download->send(
				'text/csv',
				'file.csv',
				static function ( callable $emit ) use ( $error ): void {
					$emit( 'the first part' );
					throw $error;
				}
			);
		} finally {
			$out = (string) ob_get_clean();
		}

		// Assert.
		$this->assertSame( $error, $failure );
		$this->assertSame( '', $out );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
	}

	/**
	 * When output was printed before the file, send should discard it, and keep the buffers that were open before the download was made.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_earlier_output_never_reaches_the_file(): void {
		// Arrange.
		ob_start();
		$download = $this->download();
		echo 'junk before the file';
		ob_start();
		echo 'more junk';
		$level = ob_get_level();

		// Act.
		try {
			$download->send(
				'text/plain',
				'a.txt',
				static function ( callable $emit ): void {
					$emit( 'the file' );
				}
			);
			$after = ob_get_level();
		} finally {
			$out = (string) ob_get_clean();
		}

		// Assert.
		$this->assertSame( 'the file', $out );
		$this->assertSame( $level - 1, $after );
	}

	/**
	 * When the file is being made, send should have lifted the time limit, so that PHP cannot stop a long build half-way.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_it_lifts_the_time_limit(): void {
		// Arrange.
		set_time_limit( 600 );
		$limit = null;
		ob_start();
		$download = $this->download();

		// Act.
		try {
			$download->send(
				'text/plain',
				'a.txt',
				static function ( callable $emit ) use ( &$limit ): void {
					$limit = ini_get( 'max_execution_time' );
					$emit( 'x' );
				}
			);
		} finally {
			ob_get_clean();
		}

		// Assert.
		$this->assertSame( '0', $limit );
	}

	/**
	 * When PHP compresses its own output, send should leave the length out: it cannot switch the compression off once PHP's handler is running.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_a_length_is_never_sent_with_php_compression_on(): void {
		// Arrange.
		$before = (string) ini_get( 'zlib.output_compression' );
		ini_set( 'zlib.output_compression', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The test needs to see the file's response to it.
		ob_start();
		$download = $this->download();

		// Act.
		try {
			$download->send(
				'text/plain',
				'a.txt',
				static function ( callable $emit ): void {
					$emit( 'abc' );
				}
			);
		} finally {
			ob_get_clean();
			ini_set( 'zlib.output_compression', $before ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back.
		}

		// Assert.
		$this->assertNotContains( 'Content-Length: 3', $this->headers );
	}

	/**
	 * When PHP compresses the response, a real request should receive a body that matches its headers, and when it does not, the length of the file.
	 *
	 * Method under test: {@see Download::send()}
	 *
	 * @param string $setting The value of `zlib.output_compression` the server starts with.
	 */
	#[DataProvider( 'provide_compression_settings' )]
	public function test_a_real_response_matches_its_headers( string $setting ): void {
		// Arrange.
		$port    = 8800 + random_int( 0, 150 );
		$command = array( PHP_BINARY, '-d', 'zlib.output_compression=' . $setting, '-S', '127.0.0.1:' . $port, dirname( __DIR__ ) . '/fixtures/download-server.php' );
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );
		$body    = false;
		$headers = array();

		// Act.
		try {
			$context = stream_context_create(
				array(
					'http' => array(
						'header'        => "Accept-Encoding: gzip\r\n",
						'timeout'       => 10,
						'ignore_errors' => true,
					),
				)
			);
			$handle  = false;
			for ( $try = 0; $try < 50 && false === $handle; ++$try ) {
				usleep( 100000 );
				$handle = @fopen( 'http://127.0.0.1:' . $port . '/', 'r', false, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The server needs a moment to start.
			}
			if ( false !== $handle ) {
				$body    = stream_get_contents( $handle );
				$meta    = stream_get_meta_data( $handle );
				$headers = is_array( $meta['wrapper_data'] ?? null ) ? array_map( 'strval', $meta['wrapper_data'] ) : array();
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
			}
		} finally {
			proc_terminate( $process );
			proc_close( $process );
		}

		// Assert.
		$this->assertIsString( $body );
		$lines    = strtolower( implode( "\n", $headers ) );
		$gzipped  = str_contains( $lines, 'content-encoding: gzip' );
		$expected = str_repeat( 'x', 200000 );
		if ( 1 === preg_match( '/^content-length: (\d+)/m', $lines, $m ) ) {
			$this->assertSame( (int) $m[1], strlen( $body ) );
		}
		$this->assertSame( $expected, $gzipped ? gzdecode( $body ) : $body );
		if ( '0' === $setting ) {
			$this->assertSame( 1, preg_match( '/^content-length: 200000$/m', $lines ) );
		}
	}

	/**
	 * Gives the settings of PHP's output compression to test with.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_compression_settings(): array {
		return array(
			'compression off' => array( '0' ),
			'compression on'  => array( '1' ),
		);
	}

	/**
	 * When the temporary storage refuses a write, send should send nothing and return a failure about the storage.
	 *
	 * Method under test: {@see Download::send()}
	 */
	public function test_a_refused_write_sends_nothing(): void {
		// Arrange.
		stream_wrapper_register( 'rvfull', RefusingStream::class );
		ob_start();
		$download = new Download(
			function (): void {
				++$this->finished;
			},
			function ( string $line ): void {
				$this->headers[] = $line;
			},
			static fn() => fopen( 'rvfull://file', 'w+' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream that refuses.
		);

		// Act.
		try {
			$failure = $download->send(
				'text/plain',
				'a.txt',
				static function ( callable $emit ): void {
					$emit( str_repeat( 'x', 100 ) );
					$emit( str_repeat( 'y', 100 ) );
				}
			);
			$sent    = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			stream_wrapper_unregister( 'rvfull' );
		}

		// Assert.
		$this->assertInstanceOf( DownloadError::class, $failure );
		$this->assertSame( '', $sent );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
	}

	// endregion send

	/**
	 * Makes a download whose headers and end of request are recorded.
	 */
	private function download(): Download {
		return new Download(
			function (): void {
				++$this->finished;
			},
			function ( string $line ): void {
				$this->headers[] = $line;
			}
		);
	}
}

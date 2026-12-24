<?php
/**
 * Tests for the download plumbing the History and Backup tabs share.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\Download;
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
	 * When PHP compresses its own output, the length of the file is not the length that arrives, so send should switch the compression off or leave the length out.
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
			$compressing = filter_var( ini_get( 'zlib.output_compression' ), FILTER_VALIDATE_BOOLEAN );
		} finally {
			ob_get_clean();
			ini_set( 'zlib.output_compression', $before ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back.
		}

		// Assert.
		$sentLength = in_array( 'Content-Length: 3', $this->headers, true );
		$this->assertTrue( ! $sentLength || ! $compressing );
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

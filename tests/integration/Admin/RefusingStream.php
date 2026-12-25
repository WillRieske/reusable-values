<?php
/**
 * A stream that refuses writes, for the download tests.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

/**
 * A stream that takes the first 150 bytes written to it and nothing after that, as a full temporary disk does.
 */
final class RefusingStream {

	/**
	 * Unused, but PHP sets it.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * How many bytes were taken so far.
	 *
	 * @var int
	 */
	private int $taken = 0;

	/**
	 * Opens the stream.
	 *
	 * @param string $path   Unused.
	 * @param string $mode   Unused.
	 * @param int    $flags  Unused.
	 * @param string $opened Unused.
	 */
	public function stream_open( string $path, string $mode, int $flags, ?string &$opened ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- PHP's signature.
		return true;
	}

	/**
	 * Takes what fits.
	 *
	 * @param string $data What is written.
	 */
	public function stream_write( string $data ): int {
		$take         = max( 0, min( strlen( $data ), 150 - $this->taken ) );
		$this->taken += $take;

		return $take;
	}

	/**
	 * Tells how many bytes were taken.
	 */
	public function stream_tell(): int {
		return $this->taken;
	}

	/**
	 * Gives the size of the file.
	 *
	 * @return array<string,int>
	 */
	public function stream_stat(): array {
		return array( 'size' => $this->taken );
	}
}

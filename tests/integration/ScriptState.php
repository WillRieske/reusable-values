<?php
/**
 * What the integration harness knows about one running script.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

/**
 * Shared by reference between the copies of a script handle, so output read early is kept.
 */
final class ScriptState {

	/**
	 * Everything the script has printed to standard output so far.
	 *
	 * @var string
	 */
	public string $out = '';

	/**
	 * Everything the script has printed to standard error so far.
	 *
	 * @var string
	 */
	public string $err = '';

	/**
	 * The script's exit status, once it has ended and the status was seen; null before that.
	 *
	 * @var int|null
	 */
	public ?int $exit_code = null;

	/**
	 * Creates the state of a script that is allowed to run until a deadline.
	 *
	 * @param string $script   The script's file name, for failure messages.
	 * @param float  $deadline The time, as microtime( true ), when the script is killed.
	 */
	public function __construct(
		public readonly string $script,
		public readonly float $deadline
	) {
	}
}

<?php
/**
 * The result of one call of the catch-up check.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Where the check goes next, and what the call did.
 *
 * A caller must stop at the first step with `failed` set and not continue the cursor. The check keeps no state between calls,
 * so a later failure-free call would otherwise set the finished time for a run that skipped an item.
 */
final class CatchUpStep {

	/**
	 * Creates the result.
	 *
	 * @param string $next     The cursor for the next call. It is empty only when both phases are done.
	 * @param int    $recorded How many items this call recorded.
	 * @param bool   $failed   Whether a database error occurred. A lock that could not be had in time is not an error.
	 */
	public function __construct(
		public readonly string $next,
		public readonly int $recorded,
		public readonly bool $failed
	) {
	}
}

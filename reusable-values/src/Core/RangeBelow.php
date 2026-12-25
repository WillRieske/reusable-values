<?php
/**
 * The range_below rule.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Turns a whole number into a range that ends at it, such as 8 to 10.
 */
final class RangeBelow {

	/**
	 * The range from the value minus range_below up to the value, or null when the plain value should be shown instead.
	 *
	 * The plain value is shown when range_below is not a whole number of 1 or more (at most 15 digits, no leading zero),
	 * or when the lower end would be below 1 or below the value's minimum.
	 *
	 * @param int      $value The whole number.
	 * @param int|null $min   The value's minimum, if it has one.
	 * @param string   $below The text of the range_below attribute.
	 * @return array{0:int,1:int}|null The lower and upper ends.
	 */
	public static function from( int $value, ?int $min, string $below ): ?array {
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,14}\z/', $below ) ) {
			return null;
		}
		$low = $value - (int) $below;
		if ( $low < 1 || ( null !== $min && $low < $min ) ) {
			return null;
		}
		return array( $low, $value );
	}
}

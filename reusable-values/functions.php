<?php
/**
 * The two functions other plugins call.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use ReusableValues\Plugin;

if ( ! function_exists( 'reusable_values_register' ) ) {
	/**
	 * Registers a required value. Call it from a callback on the `reusable_values_init` action.
	 *
	 * The settings are `type`, `default`, `label` and `description`, plus `min` and `max` for numbers or `max_length` for text.
	 * It fails with a developer warning, and returns false, when it is called at another time or the settings cannot be used.
	 *
	 * @param string               $name The value's name, such as `discount-percent`.
	 * @param array<string, mixed> $args The settings.
	 */
	function reusable_values_register( string $name, array $args ): bool {
		return Plugin::registry()->register( $name, $args );
	}
}

if ( ! function_exists( 'reusable_values_get' ) ) {
	/**
	 * Reads a value as PHP data: an integer for a whole number, a list of two integers for a range, and a string for the rest.
	 *
	 * A registered value that is missing or unusable gives its registered default. A name that is neither registered nor stored gives null.
	 *
	 * @param string $name The value's name.
	 * @return int|string|array{0:int,1:int}|null
	 */
	function reusable_values_get( string $name ): int|string|array|null {
		return Plugin::reader()->native( $name );
	}
}

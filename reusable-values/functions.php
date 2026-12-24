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
	 * Call it on or after the `init` action at priority 5, when the registry opens and the registrations are known. Before that, a registered value
	 * that has no row gives null instead of its default, and a stored value is judged by its stored limits, not the tighter limits in the code.
	 * A call before then still gives that answer, and a developer warning.
	 *
	 * @param string $name The value's name.
	 * @return int|string|array{0:int,1:int}|null
	 */
	function reusable_values_get( string $name ): int|string|array|null {
		if ( ! Plugin::registry()->hasOpened() ) {
			// 0.1.0 is the version that introduced this function, which is what WordPress wants here.
			_doing_it_wrong( __FUNCTION__, 'Values can only be read once the registry has opened. Call reusable_values_get() on or after the init action at priority 5.', '0.1.0' );
		}
		return Plugin::reader()->native( $name );
	}
}

<?php
/**
 * The rule for a value's name.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Names are what shortcodes and other plugins use to find a value.
 */
final class Name {

	/**
	 * Whether the text is a usable name: a lowercase letter, then lowercase letters, digits and hyphens, 64 characters at most.
	 *
	 * @param string $name The text to check.
	 */
	public static function isValid( string $name ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9-]{0,63}\z/D', $name );
	}
}

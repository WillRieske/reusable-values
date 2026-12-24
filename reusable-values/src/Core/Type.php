<?php
/**
 * The kinds of value a person can store.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * A value's type, as stored in the database.
 */
enum Type: string {
	case WholeNumber   = 'whole-number';
	case NumberRange   = 'number-range';
	case ShortText     = 'short-text';
	case FormattedText = 'formatted-text';
	case Email         = 'email';
	case WebLink       = 'web-link';

	/**
	 * Whether the type holds a whole number or a range of them.
	 */
	public function isNumeric(): bool {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- The sniff does not know that enum methods have $this.
		return self::WholeNumber === $this || self::NumberRange === $this;
	}

	/**
	 * Whether the type holds short or formatted text.
	 */
	public function isText(): bool {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- The sniff does not know that enum methods have $this.
		return self::ShortText === $this || self::FormattedText === $this;
	}
}

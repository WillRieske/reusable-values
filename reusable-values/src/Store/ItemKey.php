<?php
/**
 * The name of one lockable item.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

/**
 * An item the plugin keeps a history for: a value, a product, a variation or a coupon.
 */
final class ItemKey {

	/**
	 * The item that stands for all of this plugin's own values, locked before any single value.
	 */
	private const ALL_VALUES = '*';

	/**
	 * Creates the key.
	 *
	 * @param string $source One of `value`, `product`, `variation` or `coupon`.
	 * @param string $item   The value's name, or the post's ID as text.
	 */
	public function __construct(
		public readonly string $source,
		public readonly string $item
	) {
	}

	/**
	 * Gives the key of one of this plugin's values.
	 *
	 * @param string $name The value's name.
	 */
	public static function value( string $name ): self {
		return new self( 'value', $name );
	}

	/**
	 * Gives the extra lock every write to this plugin's own values takes first.
	 */
	public static function allValues(): self {
		return new self( 'value', self::ALL_VALUES );
	}

	/**
	 * Gives "source:item", which is also the order in which items are locked.
	 */
	public function __toString(): string {
		return $this->source . ':' . $this->item;
	}
}

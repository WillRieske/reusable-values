<?php
/**
 * Something that has items with a history.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Source;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Store\ItemKey;

/**
 * A kind of item the history tracks: this plugin's own values, or WooCommerce products and coupons.
 */
interface Source {

	/**
	 * Gives the history sources this source owns, such as `product`, `variation` and `coupon`.
	 *
	 * @return list<string>
	 */
	public function ids(): array;

	/**
	 * Gives the name people see for the source.
	 */
	public function title(): string;

	/**
	 * Tells whether the current person may see this source's items and history.
	 */
	public function isVisible(): bool;

	/**
	 * Gives the existing items with an ID above $afterId, in ID order.
	 *
	 * @param int    $afterId Only items after this ID; 0 starts from the beginning.
	 * @param int    $limit   How many items at most.
	 * @param string $search  Only items that match this text. A number matches the item's ID exactly; other text matches its name anywhere, and `%` and `_` stand for themselves. An empty text matches every item.
	 * @return list<Item>
	 */
	public function items( int $afterId, int $limit, string $search = '' ): array;

	/**
	 * Gives one existing item, or null when there is none.
	 *
	 * @param ItemKey $key The item.
	 */
	public function item( ItemKey $key ): ?Item;

	/**
	 * Gives the names of many items at once, so that a list of items costs one query and not one for each item.
	 *
	 * An item that does not exist, and an item of another source, is left out.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,string> The names keyed by "source:item".
	 */
	public function titles( array $keys ): array;

	/**
	 * Gives the stored values of the items, never from a cache.
	 *
	 * A null marks a field the item does not have. An item that does not exist is left out.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,array<string,?string>> Keyed by "source:item".
	 */
	public function read( array $keys ): array;

	/**
	 * Gives the label of a history field.
	 *
	 * @param string $field The field's name.
	 */
	public function fieldLabel( string $field ): string;

	/**
	 * Gives a value as people read it.
	 *
	 * @param ItemKey $key   The item.
	 * @param string  $field The field's name.
	 * @param string  $value The stored text.
	 */
	public function display( ItemKey $key, string $field, string $value ): string;

	/**
	 * Gives the address of the item's edit page, or null when it has none.
	 *
	 * @param ItemKey $key The item.
	 */
	public function editUrl( ItemKey $key ): ?string;
}

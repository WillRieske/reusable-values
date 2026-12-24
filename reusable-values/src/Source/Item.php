<?php
/**
 * One item of a source.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Source;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Store\ItemKey;

/**
 * An existing item, with the name people know it by.
 */
final class Item {

	/**
	 * Creates the item.
	 *
	 * @param ItemKey $key   The item's key.
	 * @param string  $label The name people know it by.
	 * @param int     $id    The number that orders the source's items, which {@see Source::items()} pages by.
	 */
	public function __construct(
		public readonly ItemKey $key,
		public readonly string $label,
		public readonly int $id
	) {
	}
}

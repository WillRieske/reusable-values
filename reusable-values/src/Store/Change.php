<?php
/**
 * One change that was written to the history.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ChangeType;

/**
 * A field of one item changing from one text to another, with the ID of its history entry.
 */
final class Change {

	/**
	 * Creates the record.
	 *
	 * @param ItemKey     $item  The item.
	 * @param string      $field The field that changed.
	 * @param string|null $old   The old text, or null for none.
	 * @param string|null $new   The new text, or null for none.
	 * @param ChangeType  $type  The kind of change.
	 * @param int         $id    The history entry's ID.
	 */
	public function __construct(
		public readonly ItemKey $item,
		public readonly string $field,
		public readonly ?string $old,
		public readonly ?string $new, // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- The property is named for what it holds.
		public readonly ChangeType $type,
		public readonly int $id
	) {
	}
}

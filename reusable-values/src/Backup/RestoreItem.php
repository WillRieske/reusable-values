<?php
/**
 * One value from a backup file, ready to be checked and restored.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Backup;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Type;

/**
 * A value as the backup file holds it, in the form the database stores: a range is `[8,10]` and the limits are JSON text.
 */
final class RestoreItem {

	/**
	 * Creates the item.
	 *
	 * @param string $name        The name.
	 * @param Type   $type        The type.
	 * @param string $value       The value as stored.
	 * @param string $limits      The limits as JSON text, from {@see \ReusableValues\Core\Limits::toJson()}.
	 * @param string $label       The label.
	 * @param string $description The description.
	 */
	public function __construct(
		public readonly string $name,
		public readonly Type $type,
		public readonly string $value,
		public readonly string $limits,
		public readonly string $label,
		public readonly string $description
	) {
	}
}

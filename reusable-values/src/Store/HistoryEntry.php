<?php
/**
 * One row of the history.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;

/**
 * Every column of a history entry, exactly as stored.
 */
final class HistoryEntry {

	/**
	 * Creates the record.
	 *
	 * @param int         $id          The entry's ID.
	 * @param string      $source      value, product, variation or coupon.
	 * @param string      $item        The value's name, or the post's ID as text.
	 * @param string      $field       The field that changed.
	 * @param string|null $oldValue    The old text, or null for none.
	 * @param string|null $newValue    The new text, or null for none.
	 * @param ChangeType  $type        The kind of change.
	 * @param int|null    $userId      The user's ID, 0 for the system, null when unknown.
	 * @param string      $userName    The user's display name when it was saved.
	 * @param string      $createdAt   The time in UTC, as "Y-m-d H:i:s".
	 * @param string      $reason      The reason the person gave, or an empty string.
	 * @param Route       $route       How the request arrived.
	 * @param int|null    $restoreId   The restore number, for entries made by restoring a backup.
	 * @param string|null $restoreFile The backup file's name, for the same entries.
	 * @param string|null $storedType  The change type code as stored, when it may differ from the case, as it does for Unknown.
	 * @param string|null $storedRoute The route code as stored, for the same reason.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $source,
		public readonly string $item,
		public readonly string $field,
		public readonly ?string $oldValue,
		public readonly ?string $newValue,
		public readonly ChangeType $type,
		public readonly ?int $userId,
		public readonly string $userName,
		public readonly string $createdAt,
		public readonly string $reason,
		public readonly Route $route,
		public readonly ?int $restoreId,
		public readonly ?string $restoreFile,
		private readonly ?string $storedType = null,
		private readonly ?string $storedRoute = null
	) {
	}

	/**
	 * Gives the change type code as stored, which for an entry of type Unknown is the code this version does not know.
	 */
	public function typeCode(): string {
		return $this->storedType ?? $this->type->value;
	}

	/**
	 * Gives the route code as stored, which for an entry of route Unknown is the code this version does not know.
	 */
	public function routeCode(): string {
		return $this->storedRoute ?? $this->route->value;
	}

	/**
	 * Builds an entry from a row of the history table.
	 *
	 * A change type or route code this version does not know becomes the display-only Unknown, so that the row stays visible.
	 *
	 * @param array<string,?string> $row The row, with every column of the table.
	 */
	public static function fromRow( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['source'],
			(string) $row['item'],
			(string) $row['field'],
			$row['old_value'],
			$row['new_value'],
			ChangeType::fromStored( (string) $row['change_type'] ),
			null === $row['user_id'] ? null : (int) $row['user_id'],
			(string) $row['user_name'],
			(string) $row['created_at'],
			(string) $row['reason'],
			Route::fromStored( (string) $row['route'] ),
			null === $row['restore_id'] ? null : (int) $row['restore_id'],
			$row['restore_file'],
			(string) $row['change_type'],
			(string) $row['route']
		);
	}
}

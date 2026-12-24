<?php
/**
 * One row of the values table.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;

/**
 * A value exactly as stored, so that a damaged row can still be shown.
 */
final class StoredValue {

	/**
	 * Creates the record.
	 *
	 * @param string $name        The name.
	 * @param string $type        The type's code, which a direct change may have made unknown.
	 * @param string $value       The value as stored; a range is stored as `[8,10]`.
	 * @param string $limits      The limits as stored (JSON text).
	 * @param string $label       The label.
	 * @param string $description The description.
	 * @param int    $version     The ID of the value's latest history entry, which forms carry.
	 * @param string $createdAt   The time it was created, in UTC, as "Y-m-d H:i:s".
	 * @param int    $createdBy   The user who created it, or 0.
	 * @param string $modifiedAt  The time it last changed, in the same form.
	 * @param int    $modifiedBy  The user who last changed it, or 0 for the system or an unknown user.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $type,
		public readonly string $value,
		public readonly string $limits,
		public readonly string $label,
		public readonly string $description,
		public readonly int $version,
		public readonly string $createdAt,
		public readonly int $createdBy,
		public readonly string $modifiedAt,
		public readonly int $modifiedBy
	) {
	}

	/**
	 * Builds the record from a row of the values table.
	 *
	 * @param array<string,?string> $row The row, with every column.
	 */
	public static function fromRow( array $row ): self {
		return new self(
			(string) $row['name'],
			(string) $row['type'],
			(string) $row['value'],
			(string) $row['limits'],
			(string) $row['label'],
			(string) $row['description'],
			(int) $row['version'],
			(string) $row['created_at'],
			(int) $row['created_by'],
			(string) $row['modified_at'],
			(int) $row['modified_by']
		);
	}

	/**
	 * Gives the type, or null when the stored code is not one this plugin knows.
	 */
	public function typeOrNull(): ?Type {
		return Type::tryFrom( $this->type );
	}

	/**
	 * Gives the limits, or null when the type is unknown or the stored limits are damaged.
	 */
	public function limitsOrNull(): ?Limits {
		$type = $this->typeOrNull();
		return null === $type ? null : Limits::fromJson( $type, $this->limits );
	}

	/**
	 * Gives the five fields the history keeps, as stored.
	 *
	 * @return array<string,string>
	 */
	public function fields(): array {
		return array(
			'type'        => $this->type,
			'limits'      => $this->limits,
			'label'       => $this->label,
			'description' => $this->description,
			'value'       => $this->value,
		);
	}
}

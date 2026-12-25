<?php
/**
 * One row of the restore preview.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * What restoring one value from the file would do, and what a person needs to decide about it.
 */
final class PreviewRow {

	/**
	 * The value is not on the site, and restoring would create it.
	 */
	public const ADD = 'add';

	/**
	 * The value is on the site, and restoring would change it.
	 */
	public const CHANGE = 'change';

	/**
	 * The value is on the site and is the same as in the file.
	 */
	public const SAME = 'same';

	/**
	 * The value cannot be restored: see the reason.
	 */
	public const CANNOT = 'cannot';

	/**
	 * Creates the row.
	 *
	 * @param string                                          $name        The name, as the file gives it.
	 * @param string                                          $status      One of the status constants.
	 * @param string|null                                     $reason      The code that says why the value cannot be restored, for the status `cannot`.
	 * @param string|null                                     $note        The names of the other values in a loop with this one, separated by commas.
	 * @param bool                                            $required    Whether plugin code depends on the value.
	 * @param bool                                            $checked     Whether the row starts checked.
	 * @param string                                          $old         The value on the site as people read it, or an empty text when there is none.
	 * @param string                                          $new         The value in the file as people read it.
	 * @param string                                          $label       The label in the file.
	 * @param string                                          $description The description in the file.
	 * @param RestoreItem|null                                $item        What to restore, or null for a row that cannot be restored.
	 * @param list<array{field:string,old:string,new:string}> $changes What would be written: each differing field with the text on the site and in the file, in full. An `add` row lists every field that would be written, with an empty old text. The list is empty only for `same` and `cannot` rows.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $status,
		public readonly ?string $reason,
		public readonly ?string $note,
		public readonly bool $required,
		public readonly bool $checked,
		public readonly string $old,
		public readonly string $new, // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- The property is named for what it holds.
		public readonly string $label,
		public readonly string $description,
		public readonly ?RestoreItem $item,
		public readonly array $changes = array()
	) {
	}

	/**
	 * Tells whether a person can choose to restore the row.
	 */
	public function canRestore(): bool {
		return self::ADD === $this->status || self::CHANGE === $this->status;
	}

	/**
	 * Gives the row with another note and starting unchecked.
	 *
	 * @param string $note The names of the other values in the loop.
	 */
	public function inLoop( string $note ): self {
		return new self( $this->name, $this->status, $this->reason, $note, $this->required, false, $this->old, $this->new, $this->label, $this->description, $this->item, $this->changes );
	}
}

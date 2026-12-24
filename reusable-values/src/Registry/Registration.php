<?php
/**
 * What a plugin's code says a required value is.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Registry;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;

/**
 * One registered value: its fixed type, limits, label and description, and the value it starts with.
 */
final class Registration {

	/**
	 * Creates the record.
	 *
	 * @param string $name        The name.
	 * @param Type   $type        The type.
	 * @param string $default     The value it starts with, as stored; a range is `[8,10]`.
	 * @param Limits $limits      The limits.
	 * @param string $label       The label, already trimmed and checked by {@see \ReusableValues\Core\LabelRules}.
	 * @param string $description The description, already trimmed and checked by {@see \ReusableValues\Core\LabelRules}.
	 */
	public function __construct(
		public readonly string $name,
		public readonly Type $type,
		public readonly string $default, // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- The property is named for what it holds.
		public readonly Limits $limits,
		public readonly string $label,
		public readonly string $description
	) {
	}
}

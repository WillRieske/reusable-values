<?php
/**
 * What a caller wants a value to be.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;

/**
 * A value as someone typed it, before the store checks it.
 */
final class Draft {

	/**
	 * Creates the draft.
	 *
	 * @param string          $name        The name.
	 * @param Type            $type        The type.
	 * @param string|string[] $value       The value as typed; a range takes its two texts as a list, every other type takes one text.
	 * @param Limits          $limits      The limits.
	 * @param string          $label       The label as typed.
	 * @param string          $description The description as typed.
	 */
	public function __construct(
		public readonly string $name,
		public readonly Type $type,
		public readonly string|array $value,
		public readonly Limits $limits,
		public readonly string $label,
		public readonly string $description
	) {
	}
}

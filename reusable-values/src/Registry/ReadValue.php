<?php
/**
 * A value as the reader found it.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Registry;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;

/**
 * Usable stored text with the type and the limits that judged it.
 */
final class ReadValue {

	/**
	 * Creates the record.
	 *
	 * @param string $stored The stored text; a range is `[8,10]`.
	 * @param Type   $type   The type.
	 * @param Limits $limits The limits that judged the text.
	 */
	public function __construct(
		public readonly string $stored,
		public readonly Type $type,
		public readonly Limits $limits
	) {
	}
}

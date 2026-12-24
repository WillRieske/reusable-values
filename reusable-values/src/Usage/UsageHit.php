<?php
/**
 * One place that uses a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * A page, widget or other value that shows a value, as the usage search found it.
 */
final class UsageHit {

	/**
	 * Creates the hit.
	 *
	 * @param string      $kind      One of `content` (a post, product, pattern or template), `widget` or `value`.
	 * @param string      $title     The title as plain text.
	 * @param string      $detail    Words that tell it apart, such as the post type and status.
	 * @param string|null $url       The address of its edit screen, or null when it has none.
	 * @param string|null $valueName The name of the value, for a hit of kind `value`; its title is the label.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $title,
		public readonly string $detail,
		public readonly ?string $url,
		public readonly ?string $valueName = null
	) {
	}
}

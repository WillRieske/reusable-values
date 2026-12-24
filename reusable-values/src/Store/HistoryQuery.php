<?php
/**
 * A filter for reading the history.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ChangeType;

/**
 * Which entries to read. Each filter that is set narrows the result; the ones left out match everything.
 */
final class HistoryQuery {

	/**
	 * Creates the filter.
	 *
	 * @param list<string>     $sources   Only these sources, or none listed for all.
	 * @param string|null      $item      Only this item.
	 * @param list<ChangeType> $types     Only these change types, or none listed for all.
	 * @param int|null         $userId    Only this user. Use 0 for the system.
	 * @param string|null      $fromUtc   Only entries from this time on, as "Y-m-d H:i:s" in UTC.
	 * @param string|null      $toUtc     Only entries up to this time, in the same form.
	 * @param int|null         $restoreId Only the entries of this restore.
	 */
	public function __construct(
		public readonly array $sources = array(),
		public readonly ?string $item = null,
		public readonly array $types = array(),
		public readonly ?int $userId = null,
		public readonly ?string $fromUtc = null,
		public readonly ?string $toUtc = null,
		public readonly ?int $restoreId = null
	) {
	}
}

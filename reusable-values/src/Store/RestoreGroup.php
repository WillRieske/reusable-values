<?php
/**
 * The entries of one restore from a backup file.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every entry of one restore the same number: the ID of the first entry written.
 */
final class RestoreGroup {

	/**
	 * The ID of the first entry, set when it has been written.
	 *
	 * @var int|null
	 */
	public ?int $number = null;

	/**
	 * Creates a group.
	 *
	 * @param string $file The name of the backup file.
	 */
	public function __construct( public readonly string $file ) {
	}
}

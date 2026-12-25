<?php
/**
 * The error every failed query or write raises.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

/**
 * A database query or write failed, or a lock could not be taken. {@see Db::locked()} turns it into a null result.
 */
final class DbError extends \RuntimeException {
}

<?php
/**
 * Thrown in place of `wp_die()` so a test can see that a request was stopped.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

/**
 * Carries the message `wp_die()` was given.
 */
final class DieException extends \RuntimeException {
}

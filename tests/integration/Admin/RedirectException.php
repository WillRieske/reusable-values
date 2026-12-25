<?php
/**
 * Thrown in place of a redirect so a test can read where the request would have gone.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

/**
 * Holds the address of the redirect.
 */
final class RedirectException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string $url The address the request would have gone to.
	 */
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirect to ' . $url );
	}
}

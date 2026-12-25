<?php
/**
 * The short warning that people who manage values see in place of a problem.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Shortcode;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;

/**
 * Builds the warning markup, and shows it to managers only.
 */
final class Warning {

	/**
	 * Gives the warning, or nothing for people who may not manage values.
	 *
	 * The message is plain text and is escaped here. Square brackets are encoded too, so that a name in a message can never run as a shortcode.
	 *
	 * @param string $message The plain-text message.
	 */
	public static function html( string $message ): string {
		if ( ! Access::canManage() ) {
			return '';
		}
		return '<span class="reusable-values-warning" role="note">' . ValueRenderer::withoutBrackets( esc_html( $message ) ) . '</span>';
	}
}

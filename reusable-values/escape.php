<?php
/**
 * Escapes stored plain text for HTML.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'reusable_values_escape_text' ) ) {
	/**
	 * Gives plain text that is safe inside an HTML element or a quoted attribute, with every ampersand encoded.
	 *
	 * WordPress's `esc_html()` and `esc_attr()` leave text such as `&amp;` or `&#91;` unchanged, so a page would show `&` and
	 * `[`, and a form would save the changed text. A plain-text value, label or description may hold such text, and it must
	 * show as typed. This is a plain function, not a method, so that the coding standard can be told it escapes.
	 *
	 * @param string $text Plain text, as stored.
	 */
	function reusable_values_escape_text( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
	}
}

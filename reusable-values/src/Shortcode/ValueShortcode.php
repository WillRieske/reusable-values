<?php
/**
 * The `reusable_value` shortcode.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Shortcode;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ShortcodeText;

/**
 * Connects the shortcode tag to the renderer.
 */
final class ValueShortcode {

	/**
	 * Creates the shortcode.
	 *
	 * @param ValueRenderer $renderer Turns a value into safe HTML.
	 */
	public function __construct( private readonly ValueRenderer $renderer ) {
	}

	/**
	 * Registers the shortcode with WordPress.
	 */
	public function register(): void {
		add_shortcode( ShortcodeText::TAG, array( $this, 'handle' ) );
	}

	/**
	 * Gives the HTML for one use of the shortcode.
	 *
	 * @param array<int|string,mixed>|string $atts The attributes; WordPress gives an empty string when there are none.
	 */
	public function handle( array|string $atts = array() ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$name = $atts['name'] ?? '';

		return $this->renderer->render( is_string( $name ) ? $name : '', $atts );
	}
}

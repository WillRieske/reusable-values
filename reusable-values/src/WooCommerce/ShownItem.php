<?php
/**
 * Finds the published product or coupon a shortcode asks for.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\WooCommerce;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Shortcode\Warning;

/**
 * Only published products and coupons are shown. Anything else follows the unknown-name rule: nothing for visitors, a short warning for people who manage values.
 */
final class ShownItem {

	/**
	 * Gives the published post an ID attribute names, or null.
	 *
	 * A variation counts only when its parent product is published too.
	 *
	 * @param mixed        $raw   The attribute's text.
	 * @param list<string> $types The post types that may be shown.
	 */
	public static function find( mixed $raw, array $types ): ?\WP_Post {
		$text = is_string( $raw ) ? trim( $raw ) : '';
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,17}$/', $text ) ) {
			return null;
		}
		$post = get_post( (int) $text );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $types, true ) || 'publish' !== $post->post_status ) {
			return null;
		}
		if ( 'product_variation' === $post->post_type ) {
			$parent = get_post( $post->post_parent );
			if ( ! $parent instanceof \WP_Post || 'product' !== $parent->post_type || 'publish' !== $parent->post_status ) {
				return null;
			}
		}
		return $post;
	}

	/**
	 * Gives what the shortcode shows for an item that is not shown.
	 *
	 * @param string $what The kind of item, such as "product", for the message.
	 * @param mixed  $raw  The ID attribute's text.
	 */
	public static function unknown( string $what, mixed $raw ): string {
		$text = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $text ) {
			/* translators: %s: the kind of item, such as "product" or "coupon". */
			return Warning::html( sprintf( __( 'The shortcode needs the ID of a %s, such as id="123".', 'reusable-values' ), $what ) );
		}
		/* translators: 1: the kind of item, such as "product" or "coupon". 2: the ID that was given. */
		return Warning::html( sprintf( __( 'There is no published %1$s with the ID "%2$s".', 'reusable-values' ), $what, $text ) );
	}
}

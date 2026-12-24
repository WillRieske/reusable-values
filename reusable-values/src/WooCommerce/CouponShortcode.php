<?php
/**
 * The `reusable_coupon_discount` shortcode.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\WooCommerce;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Shortcode\ValueRenderer;

/**
 * Shows what a published coupon takes off, such as `20%` or `$20`, and never its code.
 */
final class CouponShortcode {

	/**
	 * The shortcode's tag.
	 */
	public const TAG = 'reusable_coupon_discount';

	/**
	 * Registers the shortcode with WordPress.
	 */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'handle' ) );
	}

	/**
	 * Gives the HTML for one use of the shortcode.
	 *
	 * @param array<int|string,mixed>|string $atts The attributes: `id`. WordPress gives an empty string when there are none.
	 */
	public function handle( array|string $atts = array() ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$raw  = $atts['id'] ?? '';
		$post = function_exists( 'wc_get_product' ) ? ShownItem::find( $raw, array( 'shop_coupon' ) ) : null;
		// The stored type is read as it is: WooCommerce replaces a type it does not know with a default when it loads a coupon.
		$type = null === $post ? '' : (string) get_post_meta( $post->ID, 'discount_type', true );
		if ( null === $post || ! in_array( $type, array( 'percent', 'percent_product', 'fixed_cart', 'fixed_product' ), true ) ) {
			return ShownItem::unknown( __( 'coupon', 'reusable-values' ), $raw );
		}
		$amount = wc_format_decimal( ( new \WC_Coupon( $post->ID ) )->get_amount(), false, true );
		if ( '' === $amount ) {
			return '';
		}
		if ( 'fixed_cart' !== $type && 'fixed_product' !== $type ) {
			return ValueRenderer::withoutBrackets( esc_html( $amount . '%' ) );
		}
		$number = (float) $amount;

		return ValueRenderer::withoutBrackets( wc_price( $number, floor( $number ) === $number ? array( 'decimals' => 0 ) : array() ) );
	}
}

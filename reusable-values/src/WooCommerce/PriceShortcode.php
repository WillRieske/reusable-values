<?php
/**
 * The `reusable_product_price` shortcode.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\WooCommerce;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Shortcode\ValueRenderer;

/**
 * Shows the current, regular or sale price of a published product or variation, as the store shows prices.
 */
final class PriceShortcode {

	/**
	 * The shortcode's tag.
	 */
	public const TAG = 'reusable_product_price';

	/**
	 * Registers the shortcode with WordPress.
	 */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'handle' ) );
	}

	/**
	 * Gives the HTML for one use of the shortcode.
	 *
	 * @param array<int|string,mixed>|string $atts The attributes: `id`, and `show` (`current`, `regular` or `sale`). WordPress gives an empty string when there are none.
	 */
	public function handle( array|string $atts = array() ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$raw  = $atts['id'] ?? '';
		$post = function_exists( 'wc_get_product' ) ? ShownItem::find( $raw, array( 'product', 'product_variation' ) ) : null;
		if ( null === $post ) {
			return ShownItem::unknown( __( 'product', 'reusable-values' ), $raw );
		}
		$product = wc_get_product( $post );
		if ( ! $product instanceof \WC_Product ) {
			return ShownItem::unknown( __( 'product', 'reusable-values' ), $raw );
		}
		$show = $atts['show'] ?? 'current';
		$show = is_string( $show ) && in_array( $show, array( 'regular', 'sale' ), true ) ? $show : 'current';

		return ValueRenderer::withoutBrackets( $product instanceof \WC_Product_Variable ? $this->range( $product, $show ) : $this->single( $product, $show ) );
	}

	/**
	 * Gives the price of a product that has one price, or nothing.
	 *
	 * A sale is on when the sale price is set and the current price equals it. That is WooCommerce's own rule for variations. The sale dates are not used,
	 * because a sale can be on by date while the stored current price still holds the regular price until WooCommerce's scheduled job runs.
	 *
	 * @param \WC_Product $product The product.
	 * @param string      $show    `current`, `regular` or `sale`.
	 */
	private function single( \WC_Product $product, string $show ): string {
		$sale   = (string) $product->get_sale_price();
		$amount = match ( $show ) {
			'regular' => (string) $product->get_regular_price(),
			'sale'    => '' !== $sale && (string) $product->get_price() === $sale ? $sale : '',
			default   => (string) $product->get_price(),
		};
		if ( '' === $amount ) {
			return '';
		}

		return $this->money( (float) wc_get_price_to_display( $product, array( 'price' => $amount ) ) );
	}

	/**
	 * Gives the lowest and highest price of a variable product, or one price when they are equal.
	 *
	 * @param \WC_Product_Variable $product The product.
	 * @param string               $show    `current`, `regular` or `sale`.
	 */
	private function range( \WC_Product_Variable $product, string $show ): string {
		$prices = $product->get_variation_prices( true );
		$chosen = match ( $show ) {
			'regular' => $prices['regular_price'],
			'sale'    => array_filter(
				$prices['sale_price'],
				static fn( $sale, $id ): bool => (float) ( $prices['regular_price'][ $id ] ?? $sale ) !== (float) $sale,
				ARRAY_FILTER_USE_BOTH
			),
			default   => $prices['price'],
		};
		$values = array_map( 'floatval', array_values( $chosen ) );
		if ( array() === $values ) {
			return '';
		}
		$low  = $this->money( min( $values ) );
		$high = $this->money( max( $values ) );

		return $low === $high ? $low : $low . ' – ' . $high;
	}

	/**
	 * Formats an amount as the store shows prices, with zero cents left out.
	 *
	 * @param float $amount The amount.
	 */
	private function money( float $amount ): string {
		$rounded = round( $amount, wc_get_price_decimals() );

		return wc_price( $rounded, floor( $rounded ) === $rounded ? array( 'decimals' => 0 ) : array() );
	}
}

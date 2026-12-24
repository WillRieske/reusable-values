<?php
/**
 * Creates what the browser tests need on the clean site, and prints it as one JSON line that starts with `SEED `.
 *
 * Arguments (any order): `page` makes a published page that shows the value named `phone`; `store` makes two simple
 * products, a coupon and a page that shows the first product's price and the coupon's discount, when WooCommerce is
 * active. With no arguments it makes all of them.
 *
 * Run it with `wp eval-file`, which rejects a strict_types declaration, so the file has none.
 *
 * @package ReusableValues
 */

$reusable_values_wanted = isset( $args ) && is_array( $args ) && array() !== $args ? $args : array( 'page', 'store' );
$reusable_values_made   = array();

if ( in_array( 'page', $reusable_values_wanted, true ) ) {
	$reusable_values_made['page']     = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Contact us',
			'post_name'    => 'contact-us',
			'post_content' => '<p>Call us on <span class="rv-test-phone">[reusable_value name="phone"]</span> today.</p>',
		)
	);
	$reusable_values_made['page_url'] = get_permalink( $reusable_values_made['page'] );
}

if ( in_array( 'store', $reusable_values_wanted, true ) && class_exists( 'WC_Product_Simple' ) ) {
	$reusable_values_product = new WC_Product_Simple();
	$reusable_values_product->set_name( 'Test widget' );
	$reusable_values_product->set_regular_price( '10' );
	$reusable_values_product->set_status( 'publish' );
	$reusable_values_made['product'] = $reusable_values_product->save();

	$reusable_values_other = new WC_Product_Simple();
	$reusable_values_other->set_name( 'Test gadget' );
	$reusable_values_other->set_regular_price( '20' );
	$reusable_values_other->set_status( 'publish' );
	$reusable_values_made['product_quick'] = $reusable_values_other->save();

	$reusable_values_coupon = new WC_Coupon();
	$reusable_values_coupon->set_code( 'spring-test' );
	$reusable_values_coupon->set_discount_type( 'fixed_cart' );
	$reusable_values_coupon->set_amount( '5' );
	$reusable_values_coupon->set_status( 'publish' );
	$reusable_values_made['coupon'] = $reusable_values_coupon->save();

	$reusable_values_made['prices']     = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Prices',
			'post_name'    => 'prices',
			'post_content' => sprintf(
				'<p>Widget: <span class="rv-test-price">[reusable_product_price id="%1$d"]</span> Coupon: <span class="rv-test-discount">[reusable_coupon_discount id="%2$d"]</span></p>',
				$reusable_values_made['product'],
				$reusable_values_made['coupon']
			),
		)
	);
	$reusable_values_made['prices_url'] = get_permalink( $reusable_values_made['prices'] );
}

echo 'SEED ' . wp_json_encode( $reusable_values_made ) . "\n";

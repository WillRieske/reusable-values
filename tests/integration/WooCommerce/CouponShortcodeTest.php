<?php
/**
 * Tests for the reusable_coupon_discount shortcode.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\WooCommerce\CouponShortcode;

/**
 * Checks the discount the shortcode shows for each kind of coupon, and what it shows for coupons that are not shown.
 */
#[Group( 'woocommerce' )]
final class CouponShortcodeTest extends WooCommerceTestCase {

	/**
	 * The store settings the tests change, with the values to put back.
	 *
	 * @var array<string,mixed>
	 */
	private array $settings = array();

	/**
	 * Sets a known currency and number format.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->assertTrue( shortcode_exists( 'reusable_coupon_discount' ), 'The plugin did not register its shortcode.' );
		foreach (
			array(
				'woocommerce_currency'           => 'USD',
				'woocommerce_currency_pos'       => 'left',
				'woocommerce_price_thousand_sep' => ',',
				'woocommerce_price_decimal_sep'  => '.',
				'woocommerce_price_num_decimals' => 2,
			) as $name => $value
		) {
			$this->settings[ $name ] = get_option( $name, false );
			update_option( $name, $value );
		}
	}

	/**
	 * Puts the store settings back.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'woocommerce_currency_symbol' );
		foreach ( $this->settings as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		$this->settings = array();
		parent::tearDown();
	}

	// region handle

	/**
	 * When a coupon has a discount, the shortcode should show a percentage with a percent sign and a fixed amount as a price.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 *
	 * @param string $type     The coupon's discount type.
	 * @param string $amount   The stored amount.
	 * @param string $expected The text shown.
	 */
	#[DataProvider( 'discounts' )]
	public function test_a_coupon_shows_its_discount( string $type, string $amount, string $expected ): void {
		// Arrange.
		$id = $this->makeCouponOf( $type, $amount );

		// Act.
		$html = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );

		// Assert.
		$this->assertSame( $expected, $this->text( $html ) );
	}

	/**
	 * Gives discount types, stored amounts and the text shown.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function discounts(): array {
		return array(
			'a percentage'                      => array( 'percent', '20', '20%' ),
			'a percentage with a fraction'      => array( 'percent', '12.5', '12.5%' ),
			'a percentage stored with zeros'    => array( 'percent', '20.00', '20%' ),
			'a percentage stored with one zero' => array( 'percent', '7.50', '7.5%' ),
			'a legacy percentage'               => array( 'percent_product', '15', '15%' ),
			'a fixed cart amount'               => array( 'fixed_cart', '20', '$20' ),
			'a fixed product amount'            => array( 'fixed_product', '20', '$20' ),
			'a fixed amount with cents'         => array( 'fixed_cart', '20.5', '$20.50' ),
			'a fixed amount stored with zeros'  => array( 'fixed_cart', '20.00', '$20' ),
			'a large fixed amount'              => array( 'fixed_cart', '1500', '$1,500' ),
		);
	}

	/**
	 * When a coupon has no stored amount, the shortcode should show what WooCommerce says the amount is, which is zero.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 */
	public function test_a_coupon_with_no_stored_amount_shows_zero(): void {
		// Arrange.
		$id = $this->makeCouponOf( 'percent', '' );

		// Act.
		$html = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '0%', $this->text( $html ) );
	}

	/**
	 * When the amount WooCommerce gives is empty, the shortcode should show nothing, to visitors and to managers.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 */
	public function test_an_empty_amount_shows_nothing(): void {
		// Arrange.
		$id    = $this->makeCouponOf( 'percent', '20' );
		$empty = static fn(): string => '';
		add_filter( 'woocommerce_coupon_get_amount', $empty );

		// Act.
		try {
			$visitor = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );
			$this->asManager();
			$manager = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );
		} finally {
			remove_filter( 'woocommerce_coupon_get_amount', $empty );
		}

		// Assert.
		$this->assertSame( '', $visitor );
		$this->assertSame( '', $manager );
	}

	/**
	 * When a coupon's code is the only thing that names it, the shortcode should never output the code.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 */
	public function test_the_coupons_code_is_never_shown(): void {
		// Arrange.
		$id   = $this->makeCouponOf( 'percent', '20' );
		$code = (string) get_the_title( $id );

		// Act.
		$html = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );

		// Assert.
		$this->assertNotSame( '', $code );
		$this->assertStringNotContainsStringIgnoringCase( $code, $html );
	}

	/**
	 * When the coupon is not shown, the shortcode should show nothing to visitors and a warning to managers, without the code, the title or the type.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 *
	 * @param string $kind Which kind of item the test makes.
	 */
	#[DataProvider( 'notShown' )]
	public function test_a_coupon_that_is_not_shown_follows_the_unknown_name_rule( string $kind ): void {
		// Arrange.
		$id   = $this->idOfKind( $kind );
		$code = '' !== $id && ctype_digit( $id ) ? (string) get_the_title( (int) $id ) : '';

		// Act.
		$visitor = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '', $visitor );
		$this->assertStringContainsString( 'class="reusable-values-warning"', $manager );
		$this->assertStringNotContainsString( 'weird', $manager );
		if ( '' !== $code ) {
			$this->assertStringNotContainsStringIgnoringCase( $code, $manager );
		}
	}

	/**
	 * Gives the kinds of items that are not shown.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function notShown(): array {
		return array(
			'an unknown discount type' => array( 'weird-type' ),
			'a draft coupon'           => array( 'draft' ),
			'a trashed coupon'         => array( 'trash' ),
			'a product'                => array( 'product' ),
			'an unknown ID'            => array( 'unknown' ),
			'text'                     => array( 'text' ),
			'nothing'                  => array( 'empty' ),
		);
	}

	/**
	 * When the ID attribute is missing, the shortcode should follow the unknown-name rule.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 */
	public function test_a_missing_id_follows_the_unknown_name_rule(): void {
		// Arrange.
		$this->asManager();

		// Act.
		$html = ( new CouponShortcode() )->handle( '' );

		// Assert.
		$this->assertStringContainsString( 'class="reusable-values-warning"', $html );
	}

	/**
	 * When the currency symbol contains square brackets, the output should not.
	 *
	 * Method under test: {@see CouponShortcode::handle()}
	 */
	public function test_brackets_never_appear_in_the_output(): void {
		// Arrange.
		$id = $this->makeCouponOf( 'fixed_cart', '20' );
		add_filter( 'woocommerce_currency_symbol', static fn(): string => '[reusable_coupon_discount id="1"]' );

		// Act.
		$html = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );

		// Assert.
		$this->assertStringNotContainsString( '[', $html );
		$this->assertStringNotContainsString( ']', $html );
		$this->assertStringContainsString( '&#x5B;', $html );
		$this->assertSame( $html, do_shortcode( $html ) );
	}

	// endregion handle

	/**
	 * Gives the visible text of some HTML.
	 *
	 * @param string $html The HTML.
	 */
	private function text( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Makes a published coupon with a discount type and amount.
	 *
	 * @param string $type   The discount type.
	 * @param string $amount The amount.
	 * @param string $status The status.
	 * @return positive-int
	 */
	private function makeCouponOf( string $type, string $amount, string $status = 'publish' ): int {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'CODE' . strtoupper( wp_generate_password( 6, false ) ) );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->set_status( $status );
		$id = $coupon->save();
		$this->assertPositive( $id );
		$this->forgetHistory();

		return $id;
	}

	/**
	 * Makes the item a test needs and gives the text for the ID attribute.
	 *
	 * @param string $kind The kind of item.
	 */
	private function idOfKind( string $kind ): string {
		switch ( $kind ) {
			case 'weird-type':
				$id = $this->makeCouponOf( 'percent', '20' );
				update_post_meta( $id, 'discount_type', 'weird' );
				wp_cache_flush();
				return (string) $id;
			case 'draft':
				return (string) $this->makeCouponOf( 'percent', '20', 'draft' );
			case 'trash':
				return (string) $this->makeCouponOf( 'percent', '20', 'trash' );
			case 'product':
				return (string) $this->makeProduct( '10' );
			case 'unknown':
				return '999999999';
			case 'text':
				return 'abc';
			case 'empty':
				return '';
		}
		$this->fail( 'Unknown kind ' . $kind );
	}
}

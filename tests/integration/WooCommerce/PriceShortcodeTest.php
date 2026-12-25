<?php
/**
 * Tests for the reusable_product_price shortcode.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\WooCommerce\PriceShortcode;

// The tests set up sale states that WooCommerce's own save would not leave behind, so they write meta directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Checks the price the shortcode shows for simple and variable products, in every sale state, and what it shows for items that are not shown.
 */
#[Group( 'woocommerce' )]
final class PriceShortcodeTest extends WooCommerceTestCase {

	/**
	 * The store settings the tests change, with the values to put back.
	 *
	 * @var array<string,mixed>
	 */
	private array $settings = array();

	/**
	 * The tax rates a test made.
	 *
	 * @var list<int>
	 */
	private array $rates = array();

	/**
	 * Sets a known currency and number format.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->assertTrue( shortcode_exists( 'reusable_product_price' ), 'The plugin did not register its shortcode.' );
		$this->setting( 'woocommerce_currency', 'USD' );
		$this->setting( 'woocommerce_currency_pos', 'left' );
		$this->setting( 'woocommerce_price_thousand_sep', ',' );
		$this->setting( 'woocommerce_price_decimal_sep', '.' );
		$this->setting( 'woocommerce_price_num_decimals', 2 );
		$this->setting( 'woocommerce_calc_taxes', 'no' );
	}

	/**
	 * Puts the store settings back and removes the tax rates.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'woocommerce_currency_symbol' );
		foreach ( $this->rates as $rate ) {
			\WC_Tax::_delete_tax_rate( $rate );
		}
		$this->rates = array();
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
	 * When a simple product has a price, the shortcode should show it without zero cents.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 *
	 * @param string $price    The regular price.
	 * @param string $expected The text shown.
	 */
	#[DataProvider( 'plainPrices' )]
	public function test_a_simple_product_shows_its_price( string $price, string $expected ): void {
		// Arrange.
		$id = $this->makeProduct( $price );

		// Act.
		$html = do_shortcode( '[reusable_product_price id="' . $id . '"]' );

		// Assert.
		$this->assertSame( $expected, $this->text( $html ) );
		$this->assertStringContainsString( 'woocommerce-Price-amount', $html );
	}

	/**
	 * Gives prices and the text they show.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function plainPrices(): array {
		return array(
			'a whole amount'       => array( '995', '$995' ),
			'an amount with cents' => array( '995.50', '$995.50' ),
			'zero cents'           => array( '995.00', '$995' ),
			'thousands'            => array( '1234.5', '$1,234.50' ),
		);
	}

	/**
	 * When a product is on sale, the shortcode should show each of the three prices that were asked for.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 *
	 * @param string $atts     The attributes after the ID.
	 * @param string $expected The text shown.
	 */
	#[DataProvider( 'onSale' )]
	public function test_a_product_on_sale_shows_the_price_asked_for( string $atts, string $expected ): void {
		// Arrange.
		$id = $this->makeSale( '10', '8' );

		// Act.
		$html = do_shortcode( '[reusable_product_price id="' . $id . '" ' . $atts . ']' );

		// Assert.
		$this->assertSame( $expected, $this->text( $html ) );
	}

	/**
	 * Gives the attributes and the text each shows for a product that costs $10 and is on sale for $8.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function onSale(): array {
		return array(
			'no show'               => array( '', '$8' ),
			'current'               => array( 'show="current"', '$8' ),
			'regular'               => array( 'show="regular"', '$10' ),
			'sale'                  => array( 'show="sale"', '$8' ),
			'an invalid show value' => array( 'show="bogus"', '$8' ),
		);
	}

	/**
	 * When a product has no sale price, the shortcode should show nothing for show="sale", and the regular price for the others.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_no_sale_price_shows_nothing_for_sale(): void {
		// Arrange.
		$id = $this->makeProduct( '10' );

		// Act.
		$sale    = do_shortcode( '[reusable_product_price id="' . $id . '" show="sale"]' );
		$regular = do_shortcode( '[reusable_product_price id="' . $id . '" show="regular"]' );
		$current = do_shortcode( '[reusable_product_price id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '', $sale );
		$this->assertSame( '$10', $this->text( $regular ) );
		$this->assertSame( '$10', $this->text( $current ) );
	}

	/**
	 * When a sale has not started, the shortcode should show nothing for show="sale", and the regular price as the current one.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_a_sale_that_has_not_started_shows_nothing_for_sale(): void {
		// Arrange.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Later sale' );
		$product->set_regular_price( '10' );
		$product->set_sale_price( '8' );
		$product->set_date_on_sale_from( time() + 2 * DAY_IN_SECONDS );
		$product->set_date_on_sale_to( time() + 9 * DAY_IN_SECONDS );
		$product->set_status( 'publish' );
		$id = $product->save();
		$this->forgetHistory();

		// Act.
		$sale    = do_shortcode( '[reusable_product_price id="' . $id . '" show="sale"]' );
		$current = do_shortcode( '[reusable_product_price id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '', $sale );
		$this->assertSame( '$10', $this->text( $current ) );
	}

	/**
	 * When the sale dates say the sale is on but the stored current price is still the regular price, the shortcode should show nothing for show="sale".
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_a_sale_the_stored_price_does_not_follow_shows_nothing_for_sale(): void {
		// Arrange.
		$id = $this->makeSale( '10', '8' );
		update_post_meta( $id, '_price', '10' );
		wp_cache_flush();

		// Act.
		$sale    = do_shortcode( '[reusable_product_price id="' . $id . '" show="sale"]' );
		$current = do_shortcode( '[reusable_product_price id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '', $sale );
		$this->assertSame( '$10', $this->text( $current ) );
	}

	/**
	 * When a product's stored price is empty, the shortcode should show nothing.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_a_product_with_no_price_shows_nothing(): void {
		// Arrange.
		$id = $this->makeProduct( '' );
		update_post_meta( $id, '_price', '' );
		wp_cache_flush();

		// Act.
		$html = do_shortcode( '[reusable_product_price id="' . $id . '"]' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_product_price id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '', $html );
		$this->assertSame( '', $manager );
	}

	/**
	 * When a variable product has several prices, the shortcode should show the lowest and the highest, or one price when they are equal.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 *
	 * @param list<array{0:string,1:string,2?:string}> $variations The regular and sale price of each variation, and `future` when the sale starts later.
	 * @param string                                   $atts       The attributes after the ID.
	 * @param string                                   $expected   The text shown.
	 */
	#[DataProvider( 'variablePrices' )]
	public function test_a_variable_product_shows_its_range( array $variations, string $atts, string $expected ): void {
		// Arrange.
		$id = $this->makeVariableWith( $variations );

		// Act.
		$html = do_shortcode( '[reusable_product_price id="' . $id . '" ' . $atts . ']' );

		// Assert.
		$this->assertSame( $expected, $this->text( $html ) );
	}

	/**
	 * Gives variations, the attributes and the text shown.
	 *
	 * @return array<string, array{0: list<array{0:string,1:string,2?:string}>, 1: string, 2: string}>
	 */
	public static function variablePrices(): array {
		return array(
			'a range'                       => array( array( array( '10', '' ), array( '20.50', '' ) ), '', '$10 – $20.50' ),
			'a range, in any order'         => array( array( array( '20.50', '' ), array( '10', '' ) ), '', '$10 – $20.50' ),
			'equal prices'                  => array( array( array( '10', '' ), array( '10', '' ) ), '', '$10' ),
			'one variation'                 => array( array( array( '10', '' ) ), '', '$10' ),
			'regular prices'                => array( array( array( '10', '8' ), array( '20.50', '' ) ), 'show="regular"', '$10 – $20.50' ),
			'current prices with a sale'    => array( array( array( '10', '8' ), array( '20.50', '' ) ), '', '$8 – $20.50' ),
			'sale prices of the sales only' => array( array( array( '10', '8' ), array( '20.50', '' ) ), 'show="sale"', '$8' ),
			'two sales'                     => array( array( array( '10', '8' ), array( '20.50', '19' ) ), 'show="sale"', '$8 – $19' ),
			'no sale on any variation'      => array( array( array( '10', '' ), array( '20.50', '' ) ), 'show="sale"', '' ),
			'a sale that has not started'   => array( array( array( '10', '8', 'future' ), array( '20.50', '' ) ), 'show="sale"', '' ),
			'a later sale, current prices'  => array( array( array( '10', '8', 'future' ), array( '20.50', '' ) ), '', '$10 – $20.50' ),
			'one sale on, one not started'  => array( array( array( '10', '8', 'future' ), array( '20.50', '19' ) ), 'show="sale"', '$19' ),
		);
	}

	/**
	 * When the store shows prices with tax, the shortcode should show the price with tax, and without it when the store shows prices without.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 *
	 * @param string $display `incl` or `excl`.
	 * @param string $expected The price of a product that costs 100 before 10 percent tax.
	 */
	#[DataProvider( 'taxDisplay' )]
	public function test_the_stores_tax_display_setting_is_followed( string $display, string $expected ): void {
		// Arrange.
		$this->setting( 'woocommerce_calc_taxes', 'yes' );
		$this->setting( 'woocommerce_prices_include_tax', 'no' );
		$this->setting( 'woocommerce_tax_display_shop', $display );
		$this->rates[] = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Test tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$simple        = $this->makeProduct( '100' );
		$variable      = $this->makeVariableWith( array( array( '100', '' ), array( '200', '' ) ) );

		// Act.
		$one   = do_shortcode( '[reusable_product_price id="' . $simple . '"]' );
		$range = do_shortcode( '[reusable_product_price id="' . $variable . '"]' );

		// Assert.
		$this->assertSame( $expected, $this->text( $one ) );
		$this->assertSame( 'incl' === $display ? '$110 – $220' : '$100 – $200', $this->text( $range ) );
	}

	/**
	 * Gives the display setting and the price it shows.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function taxDisplay(): array {
		return array(
			'with tax'    => array( 'incl', '$110' ),
			'without tax' => array( 'excl', '$100' ),
		);
	}

	/**
	 * When a variation's ID is given, the shortcode should show the variation's price.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_a_variations_id_shows_its_price(): void {
		// Arrange.
		$made = $this->makeVariable( '12' );

		// Act.
		$html = do_shortcode( '[reusable_product_price id="' . $made['variation'] . '"]' );

		// Assert.
		$this->assertSame( '$12', $this->text( $html ) );
	}

	/**
	 * When the ID is not a published product, the shortcode should show nothing to visitors and a warning to managers, without any title or code.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 *
	 * @param string $kind Which kind of item the test makes.
	 */
	#[DataProvider( 'notShown' )]
	public function test_an_item_that_is_not_shown_follows_the_unknown_name_rule( string $kind ): void {
		// Arrange.
		$id = $this->idOfKind( $kind );

		// Act.
		$visitor = do_shortcode( '[reusable_product_price id="' . $id . '"]' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_product_price id="' . $id . '"]' );

		// Assert.
		$this->assertSame( '', $visitor );
		$this->assertStringContainsString( 'class="reusable-values-warning"', $manager );
		$this->assertStringNotContainsString( 'Secret title', $manager );
		$this->assertStringNotContainsString( '$', $manager );
	}

	/**
	 * Gives the kinds of items that are not shown.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function notShown(): array {
		return array(
			'a draft'                => array( 'draft' ),
			'a trashed product'      => array( 'trash' ),
			'a private product'      => array( 'private' ),
			'a variation of a draft' => array( 'variation-of-draft' ),
			'an unknown ID'          => array( 'unknown' ),
			'text'                   => array( 'text' ),
			'a number with text'     => array( 'number-and-text' ),
			'a negative number'      => array( 'negative' ),
			'zero'                   => array( 'zero' ),
			'a decimal number'       => array( 'decimal' ),
			'nothing'                => array( 'empty' ),
			'a coupon'               => array( 'coupon' ),
			'a page'                 => array( 'page' ),
		);
	}

	/**
	 * When the ID attribute is missing, the shortcode should follow the unknown-name rule.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_a_missing_id_follows_the_unknown_name_rule(): void {
		// Arrange.
		$this->asManager();

		// Act.
		$html = do_shortcode( '[reusable_product_price]' );

		// Assert.
		$this->assertStringContainsString( 'class="reusable-values-warning"', $html );
	}

	/**
	 * When the currency symbol contains square brackets, the output should not, and a second pass over it should run no shortcode.
	 *
	 * Method under test: {@see PriceShortcode::handle()}
	 */
	public function test_brackets_never_appear_in_the_output(): void {
		// Arrange.
		$id = $this->makeProduct( '10' );
		add_filter( 'woocommerce_currency_symbol', static fn(): string => '[reusable_product_price id="1"]' );

		// Act.
		$html = do_shortcode( '[reusable_product_price id="' . $id . '"]' );
		$this->asManager();
		$unknown = ( new PriceShortcode() )->handle( array( 'id' => '[x]' ) );

		// Assert.
		$this->assertStringNotContainsString( '[', $html );
		$this->assertStringNotContainsString( ']', $html );
		$this->assertStringContainsString( '&#x5B;', $html );
		$this->assertStringContainsString( 'class="reusable-values-warning"', $unknown );
		$this->assertStringNotContainsString( '[', $unknown );
		$this->assertSame( $html, do_shortcode( $html ) );
	}

	// endregion handle

	/**
	 * Changes a store setting for this test.
	 *
	 * @param string $name  The option.
	 * @param mixed  $value The value.
	 */
	private function setting( string $name, mixed $value ): void {
		if ( ! array_key_exists( $name, $this->settings ) ) {
			$this->settings[ $name ] = get_option( $name, false );
		}
		update_option( $name, $value );
	}

	/**
	 * Makes a product on sale now.
	 *
	 * @param string $regular The regular price.
	 * @param string $sale    The sale price.
	 * @return positive-int
	 */
	private function makeSale( string $regular, string $sale ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'On sale' );
		$product->set_regular_price( $regular );
		$product->set_sale_price( $sale );
		$product->set_status( 'publish' );
		$id = $product->save();
		$this->assertPositive( $id );
		$this->forgetHistory();

		return $id;
	}

	/**
	 * Makes a published variable product with a variation for each pair of prices.
	 *
	 * @param list<array{0:string,1:string,2?:string}> $variations The regular and the sale price of each variation, and `future` as a third item when the sale starts later.
	 * @return positive-int The parent's ID.
	 */
	private function makeVariableWith( array $variations ): int {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable' );
		$parent->set_status( 'publish' );
		$parent_id = $parent->save();
		$this->assertPositive( $parent_id );
		foreach ( $variations as $prices ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_regular_price( $prices[0] );
			if ( '' !== $prices[1] ) {
				$variation->set_sale_price( $prices[1] );
			}
			if ( 'future' === ( $prices[2] ?? '' ) ) {
				$variation->set_date_on_sale_from( time() + 2 * DAY_IN_SECONDS );
				$variation->set_date_on_sale_to( time() + 9 * DAY_IN_SECONDS );
			}
			$variation->set_status( 'publish' );
			$variation->save();
		}
		\WC_Product_Variable::sync( $parent_id );
		wc_delete_product_transients( $parent_id );
		$this->forgetHistory();

		return $parent_id;
	}

	/**
	 * Makes the item a test needs and gives the text for the ID attribute.
	 *
	 * @param string $kind The kind of item.
	 */
	private function idOfKind( string $kind ): string {
		return match ( $kind ) {
			'draft'              => (string) $this->makeProduct( '10', 'draft' ),
			'trash'              => (string) $this->makeProduct( '10', 'trash' ),
			'private'            => (string) $this->makeProduct( '10', 'private' ),
			'variation-of-draft' => (string) $this->variationOfDraft(),
			'unknown'            => '999999999',
			'text'               => 'abc',
			'number-and-text'    => $this->makeProduct( '10' ) . 'abc',
			'negative'           => '-' . $this->makeProduct( '10' ),
			'zero'               => '0',
			'decimal'            => $this->makeProduct( '10' ) . '.5',
			'empty'              => '',
			'coupon'             => (string) $this->makeCoupon( '5' ),
			'page'               => (string) $this->makePage(),
			default              => $this->fail( 'Unknown kind ' . $kind ),
		};
	}

	/**
	 * Makes a variation whose parent is a draft.
	 *
	 * @return positive-int
	 */
	private function variationOfDraft(): int {
		$made   = $this->makeVariable( '12' );
		$parent = new \WC_Product_Variable( $made['parent'] );
		$parent->set_status( 'draft' );
		$parent->save();
		$this->forgetHistory();

		return $made['variation'];
	}

	/**
	 * Makes a published page.
	 *
	 * @return int
	 */
	private function makePage(): int {
		$id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Secret title',
			)
		);
		$this->assertPositive( $id );

		return $id;
	}
}

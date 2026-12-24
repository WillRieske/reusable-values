<?php
/**
 * Tests for reading WooCommerce products, variations and coupons.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Store\ItemKey;
use ReusableValues\WooCommerce\Recorder;
use ReusableValues\WooCommerce\WooCommerceSource;

// The tests write meta rows and posts directly, to make the states WooCommerce itself would not.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Checks what the source reads from the database, field by field.
 */
#[Group( 'woocommerce' )]
final class WooCommerceSourceTest extends WooCommerceTestCase {

	/**
	 * The source under test.
	 *
	 * @var WooCommerceSource
	 */
	private WooCommerceSource $source;

	/**
	 * Builds the source.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->source = new WooCommerceSource( $this->db, $wpdb );
	}

	// region read

	/**
	 * When a simple product is read, read should give its six fields from the stored meta.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_a_product_reads_its_prices_and_status(): void {
		// Arrange.
		$id = $this->makeProduct( '10' );
		update_post_meta( $id, '_sale_price', '8' );
		update_post_meta( $id, '_price', '8' );
		update_post_meta( $id, '_sale_price_dates_from', '1900000000' );
		update_post_meta( $id, '_sale_price_dates_to', '1900100000' );

		// Act.
		$read = $this->source->read( array( new ItemKey( 'product', (string) $id ) ) );

		// Assert.
		$this->assertSame(
			array(
				'current_price' => '8',
				'regular_price' => '10',
				'sale_price'    => '8',
				'sale_start'    => '1900000000',
				'sale_end'      => '1900100000',
				'status'        => 'publish',
			),
			$read[ 'product:' . $id ]
		);
	}

	/**
	 * When a variation is read, read should give its prices.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_a_variation_reads_its_prices(): void {
		// Arrange.
		$ids = $this->makeVariable( '12' );

		// Act.
		$read = $this->source->read( array( new ItemKey( 'variation', (string) $ids['variation'] ) ) );

		// Assert.
		$this->assertSame( '12', $read[ 'variation:' . $ids['variation'] ]['regular_price'] );
		$this->assertSame( 'publish', $read[ 'variation:' . $ids['variation'] ]['status'] );
	}

	/**
	 * When a variable or grouped product is read, read should give a status and none for every price field.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_variable_and_grouped_products_have_only_a_status(): void {
		// Arrange.
		$variable = $this->makeVariable();
		$grouped  = $this->makeGrouped();

		// Act.
		$read = $this->source->read( array( new ItemKey( 'product', (string) $variable['parent'] ), new ItemKey( 'product', (string) $grouped['parent'] ) ) );

		// Assert.
		foreach ( array( $variable['parent'], $grouped['parent'] ) as $id ) {
			$this->assertSame(
				array(
					'current_price' => null,
					'regular_price' => null,
					'sale_price'    => null,
					'sale_start'    => null,
					'sale_end'      => null,
					'status'        => 'publish',
				),
				$read[ 'product:' . $id ]
			);
		}
	}

	/**
	 * When a coupon is read, read should give its four fields.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_a_coupon_reads_its_settings(): void {
		// Arrange.
		$id = $this->makeCoupon( '5' );
		update_post_meta( $id, 'date_expires', '1900000000' );

		// Act.
		$read = $this->source->read( array( new ItemKey( 'coupon', (string) $id ) ) );

		// Assert.
		$this->assertSame(
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => '5',
				'expires'       => '1900000000',
				'status'        => 'publish',
			),
			$read[ 'coupon:' . $id ]
		);
	}

	/**
	 * When a coupon has only the old expiry date, read should give it as the timestamp WooCommerce saves for it.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_a_legacy_expiry_date_is_converted_to_a_timestamp(): void {
		// Arrange. The site is set far from UTC, because WooCommerce reads the date in the site's time zone.
		$id = $this->makeCoupon();
		update_post_meta( $id, 'expiry_date', '2030-06-15' );
		delete_post_meta( $id, 'date_expires' );

		// Act.
		$zone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/New_York' );
		try {
			$read = $this->source->read( array( new ItemKey( 'coupon', (string) $id ) ) );
		} finally {
			update_option( 'timezone_string', $zone );
		}

		// Assert. Local midnight in New York is 04:00 UTC in June.
		$this->assertSame( (string) gmmktime( 4, 0, 0, 6, 15, 2030 ), $read[ 'coupon:' . $id ]['expires'] );
	}

	/**
	 * When a coupon has an empty `date_expires` row and an old expiry date, read should use the empty row, as WooCommerce does.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_an_empty_date_expires_row_hides_the_legacy_date(): void {
		// Arrange.
		$id = $this->makeCoupon();
		update_post_meta( $id, 'expiry_date', '2030-06-15' );
		update_post_meta( $id, 'date_expires', '' );

		// Act.
		$read = $this->source->read( array( new ItemKey( 'coupon', (string) $id ) ) );

		// Assert.
		$this->assertSame( '', $read[ 'coupon:' . $id ]['expires'] );
	}

	/**
	 * When a coupon's expiry is the zero date, read should give an empty expires field.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_a_zero_date_expiry_reads_as_empty(): void {
		// Arrange.
		$id = $this->makeCoupon();
		update_post_meta( $id, 'date_expires', '0000-00-00 00:00:00' );

		// Act.
		$read = $this->source->read( array( new ItemKey( 'coupon', (string) $id ) ) );

		// Assert.
		$this->assertSame( '', $read[ 'coupon:' . $id ]['expires'] );
	}

	/**
	 * When the fields of a deleted item are asked for, goneFields should give every field empty and the status deleted.
	 *
	 * Method under test: {@see WooCommerceSource::goneFields()}
	 */
	public function test_gone_fields_are_empty_with_the_status_deleted(): void {
		// Act.
		$coupon  = WooCommerceSource::goneFields( 'coupon' );
		$product = WooCommerceSource::goneFields( 'product' );

		// Assert.
		$this->assertSame( array( 'discount_type', 'amount', 'expires', 'status' ), array_keys( $coupon ) );
		$this->assertSame( array( null, null, null, Recorder::GONE ), array_values( $coupon ) );
		$this->assertSame( Recorder::GONE, $product['status'] );
		$this->assertSame( WooCommerceSource::fields( 'product' ), array_keys( $product ) );
	}

	/**
	 * When a meta row is missing, read should give an empty string for it.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_a_missing_meta_row_reads_as_an_empty_string(): void {
		// Arrange.
		global $wpdb;
		$id = $this->makeProduct();
		$wpdb->delete(
			$wpdb->postmeta,
			array(
				'post_id'  => $id,
				'meta_key' => '_sale_price',
			)
		);

		// Act.
		$read = $this->source->read( array( new ItemKey( 'product', (string) $id ) ) );

		// Assert.
		$this->assertSame( '', $read[ 'product:' . $id ]['sale_price'] );
	}

	/**
	 * When a meta key has several rows, read should use the one with the lowest meta ID.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_the_lowest_meta_id_wins(): void {
		// Arrange.
		global $wpdb;
		$id = $this->makeProduct( '10' );
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $id,
				'meta_key'   => '_regular_price',
				'meta_value' => '99',
			)
		);

		// Act.
		$read = $this->source->read( array( new ItemKey( 'product', (string) $id ) ) );

		// Assert.
		$this->assertSame( '10', $read[ 'product:' . $id ]['regular_price'] );
	}

	/**
	 * When an item is missing, or the post is of another type, read should leave it out.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_missing_items_and_other_post_types_are_left_out(): void {
		// Arrange.
		$page = wp_insert_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'A page',
			)
		);
		$id   = $this->makeProduct();

		// Act.
		$read = $this->source->read(
			array(
				new ItemKey( 'product', '999999' ),
				new ItemKey( 'product', (string) $page ),
				new ItemKey( 'coupon', (string) $id ),
				new ItemKey( 'product', 'abc' ),
				new ItemKey( 'order', '1' ),
			)
		);

		// Assert.
		$this->assertSame( array(), $read );
	}

	/**
	 * When the stored price changes behind WordPress's back, read should show the new price, not a cached one.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_read_never_uses_a_cache(): void {
		// Arrange.
		global $wpdb;
		$id = $this->makeProduct( '10' );
		$this->assertSame( '10', get_post_meta( $id, '_regular_price', true ) ); // Fills WordPress's meta cache.
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => '77' ),
			array(
				'post_id'  => $id,
				'meta_key' => '_regular_price',
			)
		);

		// Act.
		$read = $this->source->read( array( new ItemKey( 'product', (string) $id ) ) );

		// Assert.
		$this->assertSame( '77', $read[ 'product:' . $id ]['regular_price'] );
		$this->assertSame( '10', get_post_meta( $id, '_regular_price', true ), 'The cache still holds the old price.' );
	}

	/**
	 * When more than 200 items are read, read should still give every one of them.
	 *
	 * Method under test: {@see WooCommerceSource::read()}
	 */
	public function test_more_than_two_hundred_items_are_read(): void {
		// Arrange.
		$keys = array();
		for ( $i = 0; $i < 205; $i++ ) {
			$id     = wp_insert_post(
				array(
					'post_type'   => 'product',
					'post_title'  => "Bulk {$i}",
					'post_status' => 'publish',
					'meta_input'  => array( '_regular_price' => (string) $i ),
				)
			);
			$keys[] = new ItemKey( 'product', (string) $id );
		}

		// Act.
		$read = $this->source->read( $keys );

		// Assert.
		$this->assertCount( 205, $read );
		$this->assertSame( '204', $read[ (string) $keys[204] ]['regular_price'] );
		$this->assertSame( '0', $read[ (string) $keys[0] ]['regular_price'] );
	}

	// endregion read

	// region items

	/**
	 * When items are listed, items should give products, variations and coupons in ID order, with trashed ones and without auto-drafts.
	 *
	 * Method under test: {@see WooCommerceSource::items()}
	 */
	public function test_items_are_listed_in_id_order(): void {
		// Arrange.
		$product = $this->makeProduct();
		$coupon  = $this->makeCoupon();
		$trashed = $this->makeProduct( '10', 'trash' );
		wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'auto-draft',
			)
		);
		$page = wp_insert_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'A page',
			)
		);

		// Act.
		$items = $this->source->items( 0, 100 );

		// Assert.
		$keys = array_map( static fn( $item ): string => (string) $item->key, $items );
		$this->assertSame( array( 'product:' . $product, 'coupon:' . $coupon, 'product:' . $trashed ), $keys );
		$this->assertSame( array( $product, $coupon, $trashed ), array_map( static fn( $item ): int => $item->id, $items ) );
		$this->assertNotContains( 'page:' . $page, $keys );
	}

	/**
	 * When items are listed after an ID with a limit, items should give only the next ones.
	 *
	 * Method under test: {@see WooCommerceSource::items()}
	 */
	public function test_items_can_be_paged(): void {
		// Arrange.
		$first  = $this->makeProduct();
		$second = $this->makeProduct();
		$third  = $this->makeProduct();

		// Act.
		$page = $this->source->items( $first, 1 );
		$rest = $this->source->items( $second, 100 );

		// Assert.
		$this->assertSame( array( $second ), array_map( static fn( $item ): int => $item->id, $page ) );
		$this->assertSame( array( $third ), array_map( static fn( $item ): int => $item->id, $rest ) );
	}

	/**
	 * When one item is asked for, item should give it with its title, and null for a missing one or one of another type.
	 *
	 * Method under test: {@see WooCommerceSource::item()}
	 */
	public function test_item_finds_one_item(): void {
		// Arrange.
		$id = $this->makeProduct();

		// Act.
		$found = $this->source->item( new ItemKey( 'product', (string) $id ) );

		// Assert.
		$this->assertNotNull( $found );
		$this->assertSame( get_the_title( $id ), $found->label );
		$this->assertSame( $id, $found->id );
		$this->assertNull( $this->source->item( new ItemKey( 'coupon', (string) $id ) ) );
		$this->assertNull( $this->source->item( new ItemKey( 'product', '999999' ) ) );
		$this->assertNull( $this->source->item( new ItemKey( 'product', 'x' ) ) );
	}

	// endregion items

	// region people

	/**
	 * When people with different permissions look, isVisible should need both permissions.
	 *
	 * Method under test: {@see WooCommerceSource::isVisible()}
	 */
	public function test_it_is_visible_only_to_managers_of_both(): void {
		// Arrange.
		$shop_manager = wp_insert_user(
			array(
				'user_login' => 'shop_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'shop-' . wp_generate_password( 6, false ) . '@example.test',
				'role'       => 'shop_manager',
			)
		);
		$this->assertIsInt( $shop_manager );

		// Act & Assert.
		try {
			$this->assertFalse( $this->source->isVisible(), 'A visitor.' );
			wp_set_current_user( $shop_manager );
			$this->assertFalse( $this->source->isVisible(), 'A shop manager lacks the permission to manage values.' );
			$this->asManager();
			$this->assertTrue( $this->source->isVisible() );
		} finally {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $shop_manager );
		}
	}

	/**
	 * When the source is asked for its names, ids and title should list the three history sources.
	 *
	 * Method under test: {@see WooCommerceSource::ids()}
	 */
	public function test_it_owns_three_history_sources(): void {
		// Arrange & Act & Assert.
		$this->assertSame( array( 'product', 'variation', 'coupon' ), $this->source->ids() );
		$this->assertSame( 'WooCommerce', $this->source->title() );
	}

	// endregion people

	// region display

	/**
	 * When a value is shown, display should give dates, statuses and discount types as people read them.
	 *
	 * Method under test: {@see WooCommerceSource::display()}
	 */
	public function test_display_shows_values_as_people_read_them(): void {
		// Arrange.
		$key = new ItemKey( 'product', '1' );

		// Act & Assert.
		$this->assertSame( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1900000000 ), $this->source->display( $key, 'sale_start', '1900000000' ) );
		$this->assertSame( 'Published', $this->source->display( $key, 'status', 'publish' ) );
		$this->assertSame( 'Deleted', $this->source->display( $key, 'status', Recorder::GONE ) );
		$this->assertSame( 'Fixed cart discount', $this->source->display( new ItemKey( 'coupon', '1' ), 'discount_type', 'fixed_cart' ) );
		$this->assertSame( '', $this->source->display( $key, 'sale_start', '' ) );
		$this->assertSame( '19.99', $this->source->display( $key, 'regular_price', '19.99' ) );
	}

	/**
	 * When a field's label is asked for, fieldLabel should give a name for each field and the field itself for any other.
	 *
	 * Method under test: {@see WooCommerceSource::fieldLabel()}
	 */
	public function test_field_labels(): void {
		// Arrange & Act & Assert.
		$this->assertSame( 'Current price', $this->source->fieldLabel( 'current_price' ) );
		$this->assertSame( 'Expires', $this->source->fieldLabel( 'expires' ) );
		$this->assertSame( 'other', $this->source->fieldLabel( 'other' ) );
	}

	/**
	 * When an edit address is asked for, editUrl should give the product's edit page, and the parent's for a variation.
	 *
	 * Method under test: {@see WooCommerceSource::editUrl()}
	 */
	public function test_edit_url_points_to_the_product_or_the_parent(): void {
		// Arrange.
		$this->asManager();
		$product = $this->makeProduct();
		$ids     = $this->makeVariable();

		// Act & Assert.
		$this->assertStringContainsString( "post={$product}&action=edit", (string) $this->source->editUrl( new ItemKey( 'product', (string) $product ) ) );
		$this->assertStringContainsString( "post={$ids['parent']}&action=edit", (string) $this->source->editUrl( new ItemKey( 'variation', (string) $ids['variation'] ) ) );
		$this->assertNull( $this->source->editUrl( new ItemKey( 'product', '999999' ) ) );
	}

	// region titles

	/**
	 * When products, variations and coupons are asked for together, titles should give each one's title with one call, and leave out missing items, items of another source and bad IDs.
	 *
	 * Method under test: {@see WooCommerceSource::titles()}
	 */
	public function test_titles_give_the_titles_of_existing_items_at_once(): void {
		// Arrange.
		$product = $this->makeProduct();
		$ids     = $this->makeVariable();
		$keys    = array(
			new ItemKey( 'product', (string) $product ),
			new ItemKey( 'variation', (string) $ids['variation'] ),
			new ItemKey( 'product', (string) $ids['variation'] ), // A variation is not a product.
			new ItemKey( 'product', '999999' ),
			new ItemKey( 'product', 'abc' ),
			new ItemKey( 'value', 'phone' ),
		);

		// Act.
		$titles = $this->source->titles( $keys );

		// Assert.
		$this->assertSame( array( 'product:' . $product, 'variation:' . $ids['variation'] ), array_keys( $titles ) );
		$this->assertSame( get_the_title( $product ), $titles[ 'product:' . $product ] );
		$this->assertSame( get_the_title( $ids['variation'] ), $titles[ 'variation:' . $ids['variation'] ] );
	}

	// endregion titles

	// endregion display
}

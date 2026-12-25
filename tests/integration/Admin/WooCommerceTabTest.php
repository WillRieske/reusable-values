<?php
/**
 * Tests for the store tab: the live values of products, variations and coupons.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Admin\WooCommerceTab;
use ReusableValues\Plugin;
use ReusableValues\WooCommerce\CatchUp;
use ReusableValues\WooCommerce\WooCommerceSource;

// The tests make many posts at once with plain SQL, and remove them again.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Opens the tab as people with and without the store's permission.
 */
#[Group( 'woocommerce' )]
final class WooCommerceTabTest extends AdminTestCase {

	use HistoryFixtures;

	/**
	 * Signs in a manager.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
		$this->forgetStoreHistory();
	}

	// region render

	/**
	 * When the tab is opened, it should list products and coupons with their live values, edit links and coupon codes.
	 *
	 * Method under test: {@see WooCommerceTab::render()}
	 */
	public function test_it_lists_items_with_live_values_links_and_coupon_codes(): void {
		// Arrange.
		$product = $this->makeProduct( 'Widget', '12.50' );
		$coupon  = $this->makeCoupon( 'SUMMERTEN', '7' );
		// A price changed directly in the database is shown as it is stored now.
		update_post_meta( $product, '_regular_price', '13.75' );

		// Act.
		$html = $this->open(
			array(
				'tab' => 'woocommerce',
				's'   => 'Widget',
			)
		);
		$more = $this->open(
			array(
				'tab' => 'woocommerce',
				's'   => 'SUMMERTEN',
			)
		);

		// Assert.
		$path = $this->xpath( $html );
		$row  = '//tr[@data-item="product:' . $product . '"]';
		$this->assertSame( 'Widget', $this->textAt( $path, $row . '/th/a' ) );
		$this->assertStringContainsString( 'post=' . $product, (string) $this->attributeAt( $path, $row . '/th/a', 'href' ) );
		$this->assertStringContainsString( '13.75', (string) $this->textAt( $path, $row . '//dd[preceding-sibling::dt[1][text()="Regular price"]]' ) );
		$this->assertStringContainsString( 'SUMMERTEN', $more );
		$this->assertSame( 1, $this->countAt( $this->xpath( $more ), '//tr[@data-item="coupon:' . $coupon . '"]' ) );
	}

	/**
	 * When there are more than 100 items, the tab should show 100, link to the next page after the last ID, and offer a way back to the first page.
	 *
	 * Method under test: {@see WooCommerceTab::render()}
	 */
	public function test_it_pages_by_a_hundred_after_the_last_id(): void {
		// Arrange.
		$this->makeBulk( 105 );

		// Act.
		$first  = $this->open( array( 'tab' => 'woocommerce' ) );
		$rows   = $this->ids( $first );
		$next   = (string) $this->attributeAt( $this->xpath( $first ), '//a[contains(@class,"rv-next")]', 'href' );
		$after  = $this->queryArgOf( $next, 'after' );
		$second = $this->open(
			array(
				'tab'   => 'woocommerce',
				'after' => $after,
			)
		);

		// Assert.
		$this->assertCount( 100, $rows );
		$this->assertSame( (string) end( $rows ), $after );
		$this->assertSame( 0, $this->countAt( $this->xpath( $first ), '//a[contains(@class,"rv-first")]' ) );
		$this->assertSame( 1, $this->countAt( $this->xpath( $second ), '//a[contains(@class,"rv-first")]' ) );
		$this->assertGreaterThan( (int) $after, min( array_merge( array( PHP_INT_MAX ), $this->ids( $second ) ) ) );
	}

	/**
	 * When a search is typed, the tab should find items by name and by exact number, keep the search on the paging links, and match `%` and `_` as themselves.
	 *
	 * Method under test: {@see WooCommerceTab::render()}
	 */
	public function test_search_goes_through_the_source_and_matches_characters_literally(): void {
		// Arrange.
		$zebra   = $this->makeProduct( 'Zebra crossing' );
		$percent = $this->makeProduct( 'Rv%Test' );
		$plain   = $this->makeProduct( 'RvXTest' );
		$under   = $this->makeProduct( 'Rv_Mark' );
		$other   = $this->makeProduct( 'RvQMark' );

		// Act & Assert.
		$this->assertSame(
			array( $zebra ),
			$this->ids(
				$this->open(
					array(
						'tab' => 'woocommerce',
						's'   => 'zebra cross',
					)
				)
			)
		);
		$this->assertSame(
			array( $zebra ),
			$this->ids(
				$this->open(
					array(
						'tab' => 'woocommerce',
						's'   => (string) $zebra,
					)
				)
			)
		);
		$this->assertSame(
			array( $percent ),
			$this->ids(
				$this->open(
					array(
						'tab' => 'woocommerce',
						's'   => 'Rv%T',
					)
				)
			)
		);
		$this->assertSame(
			array( $under ),
			$this->ids(
				$this->open(
					array(
						'tab' => 'woocommerce',
						's'   => 'Rv_M',
					)
				)
			)
		);
		$this->assertContains(
			$plain,
			$this->ids(
				$this->open(
					array(
						'tab' => 'woocommerce',
						's'   => 'RvXT',
					)
				)
			)
		);
		$this->assertContains(
			$other,
			$this->ids(
				$this->open(
					array(
						'tab' => 'woocommerce',
						's'   => 'RvQ',
					)
				)
			)
		);
	}

	/**
	 * When a search holds entity-like text, the search box should show it as typed.
	 *
	 * Method under test: {@see WooCommerceTab::render()}
	 */
	public function test_the_search_box_shows_entity_like_text_as_typed(): void {
		// Arrange.
		$typed = 'Tom &amp; Jo &#91;x&#93;';

		// Act.
		$html = $this->open(
			array(
				'tab' => 'woocommerce',
				's'   => $typed,
			)
		);

		// Assert.
		$this->assertSame( $typed, $this->attributeAt( $this->xpath( $html ), '//input[@id="rv-store-search"]', 'value' ) );
	}

	/**
	 * When a check has finished, the tab should say when, and otherwise that none has.
	 *
	 * Method under test: {@see WooCommerceTab::render()}
	 */
	public function test_it_shows_when_the_last_check_finished(): void {
		// Arrange.
		$before = $this->open( array( 'tab' => 'woocommerce' ) );
		update_option( CatchUp::FINISHED_OPTION, 1766570400 );

		// Act.
		$after = $this->open( array( 'tab' => 'woocommerce' ) );

		// Assert.
		$this->assertStringContainsString( 'has not finished yet', $before );
		$this->assertStringContainsString( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1766570400 ), $after );
	}

	// endregion render

	// region isVisible

	/**
	 * When a manager lacks the store's own permission, the tab should be hidden, and an address that asks for it should show another tab without any item.
	 *
	 * Method under test: {@see WooCommerceTab::isVisible()}
	 */
	public function test_it_is_hidden_without_the_stores_permission(): void {
		// Arrange.
		$this->makeCoupon( 'SECRETCODE' );
		$this->asRole( 'editor' );
		wp_get_current_user()->add_cap( 'manage_reusable_values' );
		$tab = Plugin::page()->tabs()[2];

		// Act.
		$html = $this->open( array( 'tab' => 'woocommerce' ) );

		// Assert.
		$this->assertInstanceOf( WooCommerceTab::class, $tab );
		$this->assertFalse( $tab->isVisible() );
		$this->assertStringNotContainsString( 'SECRETCODE', $html );
		$this->assertSame( 0, $this->countAt( $this->xpath( $html ), '//table[contains(@class,"rv-store")]' ) );
	}

	// endregion isVisible

	// region items

	/**
	 * When the source is asked directly, a number should match an ID exactly and text should match the title with `%` and `_` as themselves.
	 *
	 * Method under test: {@see WooCommerceSource::items()}
	 */
	public function test_the_source_searches_by_id_and_by_title(): void {
		// Arrange.
		global $wpdb;
		$source  = new WooCommerceSource( new \ReusableValues\Store\Db( $wpdb ), $wpdb );
		$percent = $this->makeProduct( 'Rv%Test' );
		$this->makeProduct( 'RvXTest' );

		// Act.
		$by_title = $source->items( 0, 10, 'v%T' );
		$by_id    = $source->items( 0, 10, (string) $percent );
		$none     = $source->items( 0, 10, 'No such thing at all' );

		// Assert.
		$this->assertSame( array( $percent ), array_map( static fn( $item ): int => $item->id, $by_title ) );
		$this->assertSame( array( $percent ), array_map( static fn( $item ): int => $item->id, $by_id ) );
		$this->assertSame( array(), $none );
	}

	// endregion items

	/**
	 * Gives the IDs of the items in a page's table.
	 *
	 * @param string $html The page.
	 * @return list<int>
	 */
	private function ids( string $html ): array {
		$ids  = array();
		$rows = $this->xpath( $html )->query( '//table[contains(@class,"rv-store")]//tr[@data-item]' );
		if ( false !== $rows ) {
			foreach ( $rows as $row ) {
				if ( $row instanceof \DOMElement ) {
					$ids[] = (int) substr( $row->getAttribute( 'data-item' ), (int) strpos( $row->getAttribute( 'data-item' ), ':' ) + 1 );
				}
			}
		}

		return $ids;
	}

	/**
	 * Makes many products with plain SQL. They are removed with the other test posts.
	 *
	 * @param int $count How many.
	 */
	private function makeBulk( int $count ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_author'           => 0,
					'post_date'             => '2026-01-01 00:00:00',
					'post_date_gmt'         => '2026-01-01 00:00:00',
					'post_content'          => '',
					'post_title'            => 'Bulk ' . $i,
					'post_excerpt'          => '',
					'post_status'           => 'publish',
					'post_name'             => 'bulk-' . $i . '-' . wp_generate_password( 6, false ),
					'post_modified'         => '2026-01-01 00:00:00',
					'post_modified_gmt'     => '2026-01-01 00:00:00',
					'post_content_filtered' => '',
					'post_type'             => 'product',
					'to_ping'               => '',
					'pinged'                => '',
				)
			);
		}
	}
}

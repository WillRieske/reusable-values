<?php
/**
 * Tests for the History tab: the filters, the paging, what each person may see, and restoring.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Admin\EntryView;
use ReusableValues\Admin\HistoryTab;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Draft;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;

/**
 * Opens the tab and posts its forms, then reads the HTML the tab prints.
 */
final class HistoryTabTest extends AdminTestCase {

	use HistoryFixtures;

	/**
	 * Signs in a manager.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->zone = (string) get_option( 'timezone_string', '' );
		$this->asManager();
	}

	/**
	 * Puts the time zone back.
	 */
	protected function tearDown(): void {
		update_option( 'timezone_string', $this->zone );
		parent::tearDown();
	}


	// region render

	/**
	 * When an item is chosen, the tab should list only the entries of that item.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_it_filters_by_item(): void {
		// Arrange.
		$phone = $this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$this->entry( 'value', 'email', 'label', 'a', 'b' );

		// Act.
		$html = $this->open(
			array(
				'tab'  => 'history',
				'item' => 'value:phone',
			)
		);

		// Assert.
		$this->assertSame( array( $phone ), $this->entryIds( $html ) );
	}

	/**
	 * When an entry holds entity-like text in its values, reason and user name, the tab should show the typed characters.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_entity_like_text_is_shown_as_typed(): void {
		// Arrange.
		$typed = 'Tom &amp; Jo &#91;x&#93;';
		$id    = $this->entry( 'value', 'phone', 'label', $typed, $typed . '!', 'Edit', 7, $typed, '2026-06-01 12:00:00', $typed );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );
		$text = (string) $this->textAt( $this->xpath( $html ), '//tr[@data-entry="' . $id . '"]' );

		// Assert.
		$this->assertSame( 4, substr_count( $text, $typed ) );
		$this->assertSame( 1, substr_count( $text, $typed . '!' ) );
	}

	/**
	 * When a change type is chosen, the tab should list only entries of that type.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_it_filters_by_change_type(): void {
		// Arrange.
		$create = $this->entry( 'value', 'phone', 'label', null, 'a', 'Create' );
		$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit' );

		// Act.
		$html = $this->open(
			array(
				'tab'  => 'history',
				'type' => 'Create',
			)
		);

		// Assert.
		$this->assertSame( array( $create ), $this->entryIds( $html ) );
	}

	/**
	 * When a person, or the system, is chosen, the tab should list only their entries.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 *
	 * @param string $user    The `user` argument.
	 * @param int    $expects Which of the two entries is listed: 0 for the person's, 1 for the system's.
	 */
	#[DataProvider( 'provide_users' )]
	public function test_it_filters_by_user( string $user, int $expects ): void {
		// Arrange.
		$ids = array(
			$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', 7, 'Ann' ),
			$this->entry( 'value', 'phone', 'label', 'b', 'c', 'Edit', 0 ),
		);

		// Act.
		$html = $this->open(
			array(
				'tab'  => 'history',
				'user' => $user,
			)
		);

		// Assert.
		$this->assertSame( array( $ids[ $expects ] ), $this->entryIds( $html ) );
	}

	/**
	 * Gives the user filters and which entry each one finds.
	 *
	 * @return array<string,array{string,int}>
	 */
	public static function provide_users(): array {
		return array(
			'a person' => array( '7', 0 ),
			'system'   => array( '0', 1 ),
		);
	}

	/**
	 * When a source is chosen, the tab should list only entries of that source.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_it_filters_by_source_and_ignores_a_source_it_does_not_know(): void {
		// Arrange.
		$value = $this->entry( 'value', 'phone', 'label', 'a', 'b' );

		// Act.
		$chosen = $this->open(
			array(
				'tab'    => 'history',
				'source' => 'value',
			)
		);
		$other  = $this->open(
			array(
				'tab'    => 'history',
				'source' => 'nonsense',
			)
		);

		// Assert.
		$this->assertSame( array( $value ), $this->entryIds( $chosen ) );
		$this->assertSame( array(), $this->entryIds( $other ) );
	}

	/**
	 * When dates are chosen, the tab should list the entries of those days in the site's time zone.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 *
	 * @param string $zone     The site's time zone.
	 * @param string $from     The first day.
	 * @param string $to       The last day.
	 * @param string $at       The time of the entry, in UTC.
	 * @param bool   $expected Whether the entry is listed.
	 */
	#[DataProvider( 'provide_day_edges' )]
	public function test_the_days_are_the_sites_days( string $zone, string $from, string $to, string $at, bool $expected ): void {
		// Arrange.
		update_option( 'timezone_string', $zone );
		$id = $this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', 0, '', $at );

		// Act.
		$html = $this->open(
			array(
				'tab'  => 'history',
				'from' => $from,
				'to'   => $to,
			)
		);

		// Assert.
		$this->assertSame( $expected ? array( $id ) : array(), $this->entryIds( $html ) );
	}

	/**
	 * Gives entries at the edges of a site day, also on a day with a clock change (New York, 8 March 2026, which has 23 hours).
	 *
	 * @return array<string,array{string,string,string,string,bool}>
	 */
	public static function provide_day_edges(): array {
		$ny = 'America/New_York';

		return array(
			'last second of the day'              => array( $ny, '2026-01-15', '2026-01-15', '2026-01-16 04:59:59', true ),
			'first second of the next day'        => array( $ny, '2026-01-15', '2026-01-15', '2026-01-16 05:00:00', false ),
			'first second of the day'             => array( $ny, '2026-01-15', '2026-01-15', '2026-01-15 05:00:00', true ),
			'last second of the day before'       => array( $ny, '2026-01-15', '2026-01-15', '2026-01-15 04:59:59', false ),
			'last second of the short day'        => array( $ny, '2026-03-08', '2026-03-08', '2026-03-09 03:59:59', true ),
			'first second after the short day'    => array( $ny, '2026-03-08', '2026-03-08', '2026-03-09 04:00:00', false ),
			'first second of the short day'       => array( $ny, '2026-03-08', '2026-03-08', '2026-03-08 05:00:00', true ),
			'last second before the short day'    => array( $ny, '2026-03-08', '2026-03-08', '2026-03-08 04:59:59', false ),
			'a day range across the clock change' => array( $ny, '2026-03-07', '2026-03-09', '2026-03-09 03:59:59', true ),
			'a day that is not a date is ignored' => array( $ny, '2026-02-30', '2026-13-45', '2026-01-15 05:00:00', true ),
		);
	}



	/**
	 * When the history has more than 50 entries, the tab should show the newest 50 and link to the older ones by ID.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_it_shows_fifty_rows_a_page_by_id(): void {
		// Arrange.
		$this->manyEntries( 120 );

		// Act.
		$first  = $this->open( array( 'tab' => 'history' ) );
		$ids    = $this->entryIds( $first );
		$older  = $this->attributeAt( $this->xpath( $first ), '//a[contains(@class,"rv-older")]', 'href' );
		$before = $this->queryArgOf( (string) $older, 'before' );
		$second = $this->open(
			array(
				'tab'    => 'history',
				'before' => $before,
			)
		);

		// Assert.
		$this->assertCount( 50, $ids );
		$this->assertSame( $ids, array_reverse( range( $ids[49], $ids[0] ) ) );
		$this->assertSame( (string) $ids[49], $before );
		$this->assertSame( range( $ids[49] - 1, $ids[49] - 50 ), $this->entryIds( $second ) );
	}

	/**
	 * When the last page holds exactly 50 entries or just one more than a page, only a longer history should offer an Older link.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 *
	 * @param int  $count   How many entries exist.
	 * @param bool $offered Whether the first page links to older ones.
	 */
	#[DataProvider( 'provide_counts' )]
	public function test_the_older_link_only_shows_when_there_is_more( int $count, bool $offered ): void {
		// Arrange.
		$this->manyEntries( $count );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$this->assertSame( $offered ? 1 : 0, $this->countAt( $this->xpath( $html ), '//a[contains(@class,"rv-older")]' ) );
	}

	/**
	 * Gives entry counts around the page size.
	 *
	 * @return array<string,array{int,bool}>
	 */
	public static function provide_counts(): array {
		return array(
			'exactly 50' => array( 50, false ),
			'fifty-one'  => array( 51, true ),
		);
	}

	/**
	 * When the second page holds the one entry that did not fit, it should have no Older link, and a link to the newest entries.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_the_last_page_of_fifty_one_has_no_older_link(): void {
		// Arrange.
		$this->manyEntries( 51 );
		$first = $this->entryIds( $this->open( array( 'tab' => 'history' ) ) );

		// Act.
		$html = $this->open(
			array(
				'tab'    => 'history',
				'before' => (string) $first[49],
			)
		);

		// Assert.
		$path = $this->xpath( $html );
		$this->assertCount( 1, $this->entryIds( $html ) );
		$this->assertSame( 0, $this->countAt( $path, '//a[contains(@class,"rv-older")]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//p[@class="rv-pager"]/a[1]' ) );
	}

	/**
	 * When `before` is not a number, the tab should ignore it and show the newest entries.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 *
	 * @param string $before What the address carries.
	 */
	#[DataProvider( 'provide_bad_before' )]
	public function test_a_bad_before_is_ignored( string $before ): void {
		// Arrange.
		$this->manyEntries( 3 );

		// Act.
		$html = $this->open(
			array(
				'tab'    => 'history',
				'before' => $before,
			)
		);

		// Assert.
		$this->assertCount( 3, $this->entryIds( $html ) );
	}

	/**
	 * Gives values of `before` that are not plain positive numbers.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_bad_before(): array {
		return array(
			'letters'  => array( 'abc' ),
			'sql'      => array( '1 OR 1=1' ),
			'negative' => array( '-5' ),
			'huge'     => array( '99999999999999999999999' ),
			'empty'    => array( '' ),
		);
	}



	/**
	 * When an old or new value is none, or blank, the tab should show them in different words.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_none_and_blank_look_different(): void {
		// Arrange.
		$none  = $this->entry( 'value', 'phone', 'label', null, 'x' );
		$blank = $this->entry( 'value', 'phone', 'label', '', 'y' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( '(none)', $this->textAt( $path, '//tr[@data-entry="' . $none . '"]/td[4]' ) );
		$this->assertSame( '(blank)', $this->textAt( $path, '//tr[@data-entry="' . $blank . '"]/td[4]' ) );
	}

	/**
	 * When the page has rows of products and of values, the tab should read the stored values once for all its rows, and no row should ask for its own value.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_no_row_reads_a_stored_value_of_its_own(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$this->entry( 'product', '123', 'regular_price', '10', '12' );
		$this->entry( 'variation', '124', 'regular_price', '10', '12' );
		$this->entry( 'coupon', '125', 'amount', '10', '12' );
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$reads = 0;
		$count = static function ( string $query ) use ( &$reads ): string {
			Plugin::store()->forget(); // The page may have the values in memory by now; without them each find() is a query.
			if ( str_contains( $query, 'WHERE name = ' ) ) {
				// Only the reads a table row asks for count; the page reads values for other reasons too.
				foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Tells who asked.
					if ( 'printRow' === $frame['function'] ) {
						++$reads;
						break;
					}
				}
			}
			return $query;
		};
		add_filter( 'query', $count );

		// Act.
		try {
			$html = $this->open( array( 'tab' => 'history' ) );
		} finally {
			remove_filter( 'query', $count );
		}

		// Assert.
		$this->assertSame( 0, $reads );
		$this->assertSame( 1, $this->countAt( $this->xpath( $html ), '//a[contains(@class,"rv-offer")]' ), 'The older value entry still offers a restore; the newer one holds the current value.' );
	}

	/**
	 * When an old or new value is a long text, the tab should show all of it.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_a_long_value_shows_in_full(): void {
		// Arrange.
		$long = str_repeat( 'abcdefghij', 30 ) . 'END';
		$id   = $this->entry( 'value', 'phone', 'description', 'short', $long );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$this->assertSame( $long, $this->textAt( $this->xpath( $html ), '//tr[@data-entry="' . $id . '"]/td[5]' ) );
	}

	/**
	 * When entries have change types, routes and people, the tab should show their plain labels.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_it_shows_plain_labels_for_type_route_and_person(): void {
		// Arrange.
		$id = $this->entry( 'value', 'phone', 'label', 'a', 'b', 'RestoreVersion', 0, '', '2026-06-01 12:00:00', 'oops', null, null, 'rest' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$path = $this->xpath( $html );
		$row  = '//tr[@data-entry="' . $id . '"]';
		$this->assertStringContainsString( 'Restored an earlier value', (string) $this->textAt( $path, $row . '/td[6]' ) );
		$this->assertStringContainsString( 'System', (string) $this->textAt( $path, $row . '/td[7]' ) );
		$this->assertStringContainsString( 'REST API', (string) $this->textAt( $path, $row . '/td[7]' ) );
		$this->assertSame( 'oops', $this->textAt( $path, $row . '/td[8]' ) );
	}

	/**
	 * When an entry has a change type and a route this version does not know, the tab should still list it, as Unknown, and not offer Unknown as a filter.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_an_entry_with_unknown_codes_stays_visible(): void {
		// Arrange.
		$id = $this->entry( 'value', 'phone', 'label', 'a', 'b', 'FromANewerVersion', 0, '', '2026-06-01 12:00:00', '', null, null, 'telepathy' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$path = $this->xpath( $html );
		$row  = '//tr[@data-entry="' . $id . '"]';
		$this->assertStringContainsString( 'Unknown', (string) $this->textAt( $path, $row . '/td[6]' ) );
		$this->assertStringContainsString( 'Unknown', (string) $this->textAt( $path, $row . '/td[7]' ) );
		$options = $path->query( '//select[@name="type"]/option[normalize-space(.)="Unknown"]' );
		$this->assertNotFalse( $options );
		$this->assertCount( 0, $options );
	}

	/**
	 * When the address asks for the type Unknown, the tab should ignore it and show every entry, because no filter chooses that display-only case.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_a_request_for_the_unknown_type_is_not_a_filter(): void {
		// Arrange.
		$known   = $this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$unknown = $this->entry( 'value', 'email', 'label', 'a', 'b', 'FromANewerVersion', 0, '', '2026-06-01 12:00:00', '', null, null, 'telepathy' );

		// Act.
		$path = $this->xpath(
			$this->open(
				array(
					'tab'  => 'history',
					'type' => 'Unknown',
				)
			)
		);

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//tr[@data-entry="' . $known . '"]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//tr[@data-entry="' . $unknown . '"]' ) );
	}

	/**
	 * When entries come from one restore, the tab should link them to a view of that restore only.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_restores_are_grouped_by_a_link_that_filters_to_their_number(): void {
		// Arrange.
		$first = $this->entry( 'value', 'phone', 'label', 'a', 'b', 'RestoreBackup', 0, '', '2026-06-01 12:00:00', '', 5, 'backup.json' );
		$this->entry( 'value', 'email', 'label', 'a', 'b', 'RestoreBackup', 0, '', '2026-06-01 12:00:00', '', 5, 'backup.json' );
		$this->entry( 'value', 'other', 'label', 'a', 'b' );

		// Act.
		$page   = $this->open( array( 'tab' => 'history' ) );
		$link   = (string) $this->attributeAt( $this->xpath( $page ), '//tr[@data-entry="' . $first . '"]//a[contains(@class,"rv-group-link")]', 'href' );
		$number = $this->queryArgOf( $link, 'group' );
		$group  = $this->open(
			array(
				'tab'   => 'history',
				'group' => $number,
			)
		);

		// Assert.
		$this->assertSame( '5', $number );
		$this->assertCount( 3, $this->entryIds( $page ) );
		$this->assertCount( 2, $this->entryIds( $group ) );
	}

	/**
	 * When a person with entries has been deleted, the user choices should still list them, and the system, and never "Unknown".
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_the_user_choices_hold_the_system_and_deleted_people_but_not_unknown(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', 98765, 'Gone Person' );
		$this->entry( 'value', 'phone', 'label', 'b', 'c', 'Edit', null, '' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$path    = $this->xpath( $html );
		$options = $path->query( '//select[@name="user"]/option' );
		$this->assertNotFalse( $options );
		/**
		 * The option texts. PHP turns the key '0' into an integer.
		 *
		 * @var array<int|string,string> $texts
		 */
		$texts = array();
		foreach ( $options as $option ) {
			$this->assertInstanceOf( \DOMElement::class, $option );
			$texts[ $option->getAttribute( 'value' ) ] = trim( $option->textContent );
		}
		$this->assertSame( 'System', $texts['0'] );
		$this->assertSame( 'Gone Person (deleted)', $texts['98765'] );
		$this->assertNotContains( 'Unknown', $texts );
	}

	/**
	 * When an item has been deleted, the item choices should still list it, and only items of the visible sources.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_the_item_choices_hold_items_of_the_visible_sources(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$this->entry( 'product', '123', 'status', 'a', 'b' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$values = array();
		$nodes  = $this->xpath( $html )->query( '//select[@name="item"]/option' );
		$this->assertNotFalse( $nodes );
		foreach ( $nodes as $node ) {
			$this->assertInstanceOf( \DOMElement::class, $node );
			$values[] = $node->getAttribute( 'value' );
		}
		$this->assertContains( 'value:phone', $values );
		$this->assertTrue( in_array( 'product:123', $values, true ) === class_exists( 'WooCommerce' ) );
	}



	/**
	 * When a manager lacks the store's own permission, the tab should show no product or coupon row and offer no such choice, also for a hand-written address.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_store_rows_need_the_stores_own_permission(): void {
		// Arrange.
		$value   = $this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$product = $this->entry( 'product', '123', 'status', 'a', 'b' );
		$coupon  = $this->entry( 'coupon', '456', 'amount', '1', '2' );
		$this->asRole( 'editor' );
		wp_get_current_user()->add_cap( 'manage_reusable_values' );

		// Act.
		$all    = $this->open( array( 'tab' => 'history' ) );
		$source = $this->open(
			array(
				'tab'    => 'history',
				'source' => 'coupon',
			)
		);
		$item   = $this->open(
			array(
				'tab'  => 'history',
				'item' => 'product:123',
			)
		);

		// Assert.
		$this->assertSame( array( $value ), $this->entryIds( $all ) );
		$this->assertSame( array(), $this->entryIds( $source ) );
		$this->assertSame( array(), $this->entryIds( $item ) );
		$this->assertStringNotContainsString( 'product:123', $all );
		$this->assertStringNotContainsString( 'value="coupon"', $all );
		$this->assertNotContains( $product, $this->entryIds( $all ) );
		$this->assertNotContains( $coupon, $this->entryIds( $all ) );
	}

	/**
	 * When a manager has the store's permission and no filter is posted, the tab should list the store's entries with the values, and coupons without their codes.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_store_manager_sees_store_rows_and_no_coupon_code(): void {
		// Arrange.
		$product_id = $this->makeProduct( 'Widget' );
		$coupon_id  = $this->makeCoupon( 'SECRETCODE' );
		$product    = $this->entry( 'product', (string) $product_id, 'regular_price', '10', '12' );
		$coupon     = $this->entry( 'coupon', (string) $coupon_id, 'amount', '5', '6' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$this->assertSame( array( $coupon, $product ), $this->entryIds( $html ) );
		$this->assertStringContainsString( 'Widget', $html );
		$this->assertStringContainsString( 'Coupon ' . $coupon_id, $html );
		$this->assertStringNotContainsString( 'SECRETCODE', $html );
	}

	/**
	 * When the item filter and the table name many products, the tab should read their titles in one query and not one query for each product.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_the_titles_of_many_products_cost_one_query(): void {
		// Arrange.
		$names = array( 'Alpha', 'Bravo', 'Charlie', 'Delta' );
		$ids   = array();
		foreach ( $names as $name ) {
			$ids[] = $this->makeProduct( $name ); // Each product empties the history, so the entries come after.
		}
		foreach ( $ids as $id ) {
			$this->entry( 'product', (string) $id, 'regular_price', '10', '12' );
		}
		$singles = 0;
		$count   = static function ( string $query ) use ( &$singles ): string {
			if ( str_contains( $query, 'post_title AS title' ) && str_contains( $query, 'WHERE ID = ' ) ) {
				++$singles;
			}
			return $query;
		};
		add_filter( 'query', $count );

		// Act.
		try {
			$html = $this->open( array( 'tab' => 'history' ) );
		} finally {
			remove_filter( 'query', $count );
		}

		// Assert.
		$this->assertSame( 0, $singles );
		foreach ( $names as $name ) {
			$this->assertStringContainsString( 'Product: ' . $name . ' (', $html );
		}
	}

	/**
	 * When an entry was found by the catch-up check, the tab should print the reason it carries, which is when the previous check finished.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_catch_up_entry_shows_when_the_previous_check_finished(): void {
		// Arrange.
		$id = $this->entry( 'product', '123', 'regular_price', '10', '12', 'WooCommerceCatchUp', null, '', '2026-06-01 12:00:00', 'Previous check finished 2026-12-20 10:00 UTC' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$this->assertSame( 'Previous check finished 2026-12-20 10:00 UTC', $this->textAt( $this->xpath( $html ), '//tr[@data-entry="' . $id . '"]/td[8]' ) );
		$this->assertStringContainsString( 'Found by the check', $html );
	}



	/**
	 * When a value was changed, the restore button should show only on a value entry that holds a value other than the current one.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_restore_this_value_shows_only_where_it_applies(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entries = $this->historyReader()->page( new HistoryQuery( array( 'value' ), 'phone' ), 50 );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$path = $this->xpath( $html );
		foreach ( $entries as $entry ) {
			$expected = 'value' === $entry->field && '555 0100' === $entry->newValue ? 1 : 0;
			$this->assertSame( $expected, $this->countAt( $path, '//tr[@data-entry="' . $entry->id . '"]//a[contains(@class,"rv-offer")]' ), 'Entry ' . $entry->id . ' ' . $entry->field );
		}
		$button = $path->query( '//a[contains(@class,"rv-offer")]' );
		$this->assertNotFalse( $button );
		$this->assertSame( 1, $button->length );
		$this->assertSame( 'Restore this value', trim( (string) $this->textAt( $path, '//a[contains(@class,"rv-offer")]' ) ) );
	}

	/**
	 * When the restore link is followed, the tab should show the current value and the value to restore in a form with a token, the version and a reason.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_the_confirmation_form_shows_both_values(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );

		// Act.
		$html = $this->open(
			array(
				'tab'   => 'history',
				'offer' => 'restore',
				'entry' => (string) $entry,
			)
		);

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( '555 0200', $this->textAt( $path, '//td[contains(@class,"rv-current-value")]' ) );
		$this->assertStringContainsString( '555 0100', (string) $this->textAt( $path, '//td[contains(@class,"rv-restore-value")]' ) );
		$this->assertSame( 'restore', $this->attributeAt( $path, '//input[@name="rv_action"]', 'value' ) );
		$this->assertSame( 1, $this->countAt( $path, '//input[@name="_wpnonce"]' ) );
		$this->assertSame( (string) Plugin::store()->find( 'phone' )?->version, $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ) );
		$this->assertSame( 1, $this->countAt( $path, '//input[@name="rv_reason"]' ) );
	}

	/**
	 * When a restore changes only the value, the form should list no other field.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_a_restore_of_only_the_value_lists_no_other_field(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );

		// Act.
		$html = $this->open(
			array(
				'tab'   => 'history',
				'offer' => 'restore',
				'entry' => (string) $entry,
			)
		);

		// Assert.
		$this->assertSame( 0, $this->countAt( $this->xpath( $html ), '//div[contains(@class,"rv-field-change")]' ) );
	}

	/**
	 * When the type of the value was changed in the database after the entry, the form should list the type and the limits that the restore would put back.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_a_restore_lists_the_type_and_limits_it_would_put_back(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The test changes the type behind the plugin's back.
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'type' => 'formatted-text', 'limits' => '{}' ), array( 'name' => 'phone' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		Plugin::store()->forget();

		// Act.
		$html = $this->open(
			array(
				'tab'   => 'history',
				'offer' => 'restore',
				'entry' => (string) $entry,
			)
		);

		// Assert.
		$path   = $this->xpath( $html );
		$fields = (string) $this->textAt( $path, '//tr[contains(@class,"rv-other-fields")]' );
		$this->assertStringContainsString( 'Type: formatted-text', $fields );
		$this->assertStringContainsString( 'short-text', $fields );
		$this->assertStringContainsString( 'Limits:', $fields );
		$this->assertStringNotContainsString( 'Label:', $fields );
	}

	/**
	 * When a deleted value is offered back, the form should list all five fields as they were, so that nothing comes back unseen.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_bring_back_lists_every_field_it_would_put_back(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone', array( 'max_length' => 40 ), 'The main number.' );
		$stored = Plugin::store()->find( 'phone' );
		$this->assertNotNull( $stored );
		Plugin::store()->delete( 'phone', $stored->version, static fn(): array => array(), Actor::current( Route::Admin ) );
		Plugin::store()->forget();
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );

		// Act.
		$html = $this->open(
			array(
				'tab'   => 'history',
				'offer' => 'bring-back',
				'entry' => (string) $entry,
			)
		);

		// Assert.
		$fields = (string) $this->textAt( $this->xpath( $html ), '//tr[contains(@class,"rv-other-fields")]' );
		$this->assertStringContainsString( 'Type: (none)', $fields );
		$this->assertStringContainsString( 'short-text', $fields );
		$this->assertStringContainsString( '{"max_length":40}', $fields );
		$this->assertStringContainsString( 'Label: (none)', $fields );
		$this->assertStringContainsString( 'Phone', $fields );
		$this->assertStringContainsString( 'The main number.', $fields );
	}

	/**
	 * When the restore form is shown for a value with entity-like text, it should show the typed characters in both values.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	public function test_the_confirmation_form_shows_entity_like_text_as_typed(): void {
		// Arrange.
		$typed = 'Tom &amp; Jo &#91;x&#93;';
		$this->createValue( 'phone', Type::ShortText, $typed, 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', $typed );
		$this->changeValue( 'phone', $typed . '!' );

		// Act.
		$path = $this->xpath(
			$this->open(
				array(
					'tab'   => 'history',
					'offer' => 'restore',
					'entry' => (string) $entry,
				)
			)
		);

		// Assert.
		$this->assertSame( $typed . '!', $this->textAt( $path, '//td[contains(@class,"rv-current-value")]' ) );
		$this->assertStringStartsWith( $typed, (string) $this->textAt( $path, '//td[contains(@class,"rv-restore-value")]' ) );
	}

	/**
	 * When a product or coupon entry is listed, the tab should offer no button, whatever the entry holds.
	 *
	 * Method under test: {@see HistoryTab::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_store_entries_get_no_button(): void {
		// Arrange.
		$this->entry( 'product', '123', 'regular_price', '10', '12' );
		$this->entry( 'coupon', '456', 'amount', '5', '6' );
		$this->entry( 'product', '999', 'regular_price', null, '6' );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$this->assertCount( 3, $this->entryIds( $html ) );
		$this->assertSame( 0, $this->countAt( $this->xpath( $html ), '//a[contains(@class,"rv-offer")]' ) );
	}

	// endregion render

	// region handle

	/**
	 * When the confirmation is posted, the tab should restore the value as a new entry with the reason, and go to the value's screen.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_restoring_writes_the_old_value_as_a_new_entry(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );
		$post  = $this->form(
			'restore',
			array(
				'rv_entry'   => (string) $entry,
				'rv_version' => (string) Plugin::store()->find( 'phone' )?->version,
				'rv_reason'  => 'Wrong number',
			)
		);

		// Act.
		$location = '';
		try {
			$this->open( array( 'tab' => 'history' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $e ) {
			$location = $e->getMessage();
		}

		// Assert.
		Plugin::store()->forget();
		$this->assertSame( '555 0100', Plugin::store()->find( 'phone' )?->value );
		$this->assertStringContainsString( 'notice=restored', $location );
		$latest = $this->historyReader()->page( new HistoryQuery( array( 'value' ), 'phone' ), 1 )[0];
		$this->assertSame( 'RestoreVersion', $latest->type->value );
		$this->assertSame( 'Wrong number', $latest->reason );
	}

	/**
	 * When a value was deleted, its value entries should offer Bring back and its delete entry nothing, and the form should bring the value back.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_a_deleted_value_can_be_brought_back(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$stored = Plugin::store()->find( 'phone' );
		$this->assertNotNull( $stored );
		$deleted = Plugin::store()->delete( 'phone', $stored->version, static fn(): array => array(), Actor::current( Route::Admin ) );
		$this->assertTrue( $deleted->saved );
		Plugin::store()->forget();
		$entries = $this->historyReader()->page( new HistoryQuery( array( 'value' ), 'phone' ), 50 );

		// Act.
		$html = $this->open( array( 'tab' => 'history' ) );

		// Assert.
		$path = $this->xpath( $html );
		foreach ( $entries as $entry ) {
			$expected = 'value' === $entry->field && null !== $entry->newValue ? 1 : 0;
			$this->assertSame( $expected, $this->countAt( $path, '//tr[@data-entry="' . $entry->id . '"]//a[contains(@class,"rv-offer")]' ) );
		}
		$this->assertSame( 'Bring back', trim( (string) $this->textAt( $path, '//a[contains(@class,"rv-offer")]' ) ) );

		// Act again: post the form for the entry that held 555 0200.
		$target = $this->earlierValueEntry( 'phone', '555 0200' );
		$post   = $this->form(
			'bring-back',
			array(
				'rv_entry'   => (string) $target,
				'rv_version' => (string) $this->historyReader()->latestId( ItemKey::value( 'phone' ) ),
			)
		);
		try {
			$this->open( array( 'tab' => 'history' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'notice=broughtback', $e->getMessage() );
		}
		Plugin::store()->forget();
		$brought = Plugin::store()->find( 'phone' );
		$this->assertNotNull( $brought );
		$this->assertSame( '555 0200', $brought->value );
		$this->assertSame( 'Phone', $brought->label );
	}

	/**
	 * When someone else saved the value after the form was made, the restore should be refused with the message, and the form shown again with the reason as typed.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_a_refused_restore_shows_its_message(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry   = $this->earlierValueEntry( 'phone', '555 0100' );
		$version = (string) Plugin::store()->find( 'phone' )?->version;
		$this->changeValue( 'phone', '555 0300' );
		$reason = 'Tom &amp; Jo &#91;x&#93;';
		$post   = $this->form(
			'restore',
			array(
				'rv_entry'   => (string) $entry,
				'rv_version' => $version,
				'rv_reason'  => $reason,
			)
		);

		// Act.
		$html = $this->open( array( 'tab' => 'history' ), $post );

		// Assert.
		$path = $this->xpath( $html );
		$this->assertStringContainsString( 'Someone else saved this value after you opened it', (string) $this->textAt( $path, '//div[contains(@class,"notice-error")]' ) );
		$this->assertSame( '555 0300', $this->textAt( $path, '//td[contains(@class,"rv-current-value")]' ) );
		$this->assertSame( $reason, $this->attributeAt( $path, '//input[@name="rv_reason"]', 'value' ) );
		Plugin::store()->forget();
		$this->assertSame( '555 0300', Plugin::store()->find( 'phone' )?->value );
	}

	/**
	 * When an entry offers nothing, a posted restore for it should be refused with the nothing-to-restore message.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_a_restore_of_the_current_value_is_refused(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );
		$post  = $this->form(
			'restore',
			array(
				'rv_entry'   => (string) $entry,
				'rv_version' => (string) Plugin::store()->find( 'phone' )?->version,
			)
		);

		// Act.
		$html = $this->open( array( 'tab' => 'history' ), $post );

		// Assert.
		$this->assertStringContainsString( 'There is nothing to restore.', $html );
		Plugin::store()->forget();
		$this->assertSame( '555 0100', Plugin::store()->find( 'phone' )?->value );
	}

	/**
	 * When the token is wrong or missing, or the person lacks the permission, a posted restore or bring back should be stopped and change nothing.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 *
	 * @param string      $action The action.
	 * @param string|null $token  The token to send, null to send none, or `keep` to send the genuine one.
	 * @param bool        $allowed Whether the person has the permission.
	 */
	#[DataProvider( 'provide_refused_posts' )]
	public function test_a_post_without_a_token_or_permission_is_stopped( string $action, ?string $token, bool $allowed ): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );
		$post  = $this->form(
			$action,
			array(
				'rv_entry'   => (string) $entry,
				'rv_version' => (string) Plugin::store()->find( 'phone' )?->version,
			)
		);
		if ( null === $token ) {
			unset( $post['_wpnonce'] );
		} elseif ( 'keep' !== $token ) {
			$post['_wpnonce'] = $token;
		}
		if ( ! $allowed ) {
			$this->asRole( 'editor' );
		}

		// Act & Assert.
		try {
			$this->open( array( 'tab' => 'history' ), $post );
			$this->fail( 'The request was not stopped.' );
		} catch ( DieException ) {
			Plugin::store()->forget();
			$this->assertSame( '555 0200', Plugin::store()->find( 'phone' )?->value );
		}
	}

	/**
	 * Gives posts that must be stopped.
	 *
	 * @return array<string,array{string,?string,bool}>
	 */
	public static function provide_refused_posts(): array {
		return array(
			'restore, no token'         => array( 'restore', null, true ),
			'restore, wrong token'      => array( 'restore', 'abcdef1234', true ),
			'restore, no permission'    => array( 'restore', 'keep', false ),
			'bring back, no token'      => array( 'bring-back', null, true ),
			'bring back, wrong token'   => array( 'bring-back', 'abcdef1234', true ),
			'bring back, no permission' => array( 'bring-back', 'keep', false ),
		);
	}

	/**
	 * When a person without the permission reaches the tab itself, it should stop a posted restore without help from the page.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_the_tab_checks_the_permission_itself(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$entry = $this->earlierValueEntry( 'phone', '555 0100' );
		$post  = $this->form(
			'restore',
			array(
				'rv_entry'   => (string) $entry,
				'rv_version' => (string) Plugin::store()->find( 'phone' )?->version,
			)
		);
		$this->asRole( 'editor' );
		$_POST    = wp_slash( $post );
		$_REQUEST = $_POST;
		$tab      = Plugin::page()->tabs()[1];
		$this->assertInstanceOf( HistoryTab::class, $tab );

		// Act & Assert.
		$this->expectException( DieException::class );
		$tab->handle();
	}

	// endregion handle

	// region ValuesTab render

	/**
	 * When the value's own screen is opened, it should list the value's history with the same buttons.
	 *
	 * Method under test: {@see \ReusableValues\Admin\ValuesTab::render()}
	 */
	public function test_the_edit_screen_has_its_own_history_with_the_button(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->changeValue( 'phone', '555 0200' );
		$this->createValue( 'email', Type::ShortText, 'a@example.test', 'Email' );

		// Act.
		$html = $this->open( array( 'edit' => 'phone' ) );

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 1, $this->countAt( $path, '//table[contains(@class,"rv-value-history")]//a[contains(@class,"rv-offer")]' ) );
		$this->assertStringNotContainsString( 'a@example.test', (string) $this->textAt( $path, '//table[contains(@class,"rv-value-history")]' ) );
	}

	// endregion ValuesTab render

	/**
	 * The site's time zone before the test, to put back.
	 *
	 * @var string
	 */
	private string $zone = '';

	/**
	 * Changes a short-text value through the store, as the signed-in manager.
	 *
	 * @param string $name  The name.
	 * @param string $value The new value.
	 */
	private function changeValue( string $name, string $value ): void {
		Plugin::store()->forget();
		$stored = Plugin::store()->find( $name );
		$this->assertNotNull( $stored );
		$outcome = Plugin::store()->update(
			new Draft( $name, Type::ShortText, $value, Limits::fromArray( Type::ShortText, array() ), $stored->label, $stored->description ),
			$stored->version,
			Actor::current( Route::Admin )
		);
		$this->assertTrue( $outcome->saved );
		Plugin::store()->forget();
	}

	/**
	 * Gives the ID of the `value` entry of a value that holds a text.
	 *
	 * @param string $name  The value's name.
	 * @param string $value The text.
	 */
	private function earlierValueEntry( string $name, string $value ): int {
		foreach ( $this->historyReader()->page( new HistoryQuery( array( 'value' ), $name ), 100 ) as $entry ) {
			if ( 'value' === $entry->field && $value === $entry->newValue ) {
				return $entry->id;
			}
		}
		$this->fail( 'No entry holds ' . $value . '.' );
	}
}

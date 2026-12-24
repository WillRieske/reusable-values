<?php
/**
 * Tests for this plugin's own values as a source.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Source;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\ChangeLog;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Source\ValueSource;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

/**
 * Checks what the value source lists, reads and shows.
 */
final class ValueSourceTest extends IntegrationTestCase {

	/**
	 * The store.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The source under test.
	 *
	 * @var ValueSource
	 */
	private ValueSource $source;

	/**
	 * Builds a store with three values: a phone number, a price range and a name.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$db           = new Db( $wpdb );
		$this->store  = new ValueStore( $db, new History( $db, new ChangeLog() ), new Schema( $db ), new Validator( new WpHtmlCleaner() ) );
		$this->source = new ValueSource( $this->store, static fn( string $name ): string => 'https://example.test/edit/' . $name );
		$this->create( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->create( 'price-range', Type::NumberRange, array( '8', '10' ), 'Price range' );
		$this->create( 'amount', Type::WholeNumber, '5', 'Amount' );
	}

	// region listing

	/**
	 * When the store holds three values, ids and title should name the source.
	 *
	 * Method under test: {@see ValueSource::ids()}
	 */
	public function test_it_owns_the_value_history_source(): void {
		// Arrange & Act & Assert.
		$this->assertSame( array( 'value' ), $this->source->ids() );
		$this->assertSame( 'Reusable Values', $this->source->title() );
	}

	/**
	 * When items are listed, they should come in name order, numbered by their place.
	 *
	 * Method under test: {@see ValueSource::items()}
	 */
	public function test_items_come_in_name_order(): void {
		// Arrange & Act.
		$items = $this->source->items( 0, 10 );

		// Assert.
		$this->assertSame( array( 'value:amount', 'value:phone', 'value:price-range' ), array_map( static fn( $item ): string => (string) $item->key, $items ) );
		$this->assertSame( array( 'Amount', 'Phone', 'Price range' ), array_map( static fn( $item ): string => $item->label, $items ) );
		$this->assertSame( array( 1, 2, 3 ), array_map( static fn( $item ): int => $item->id, $items ) );
	}

	/**
	 * When items are listed after an ID with a limit, only the next ones should come.
	 *
	 * Method under test: {@see ValueSource::items()}
	 */
	public function test_items_can_be_paged_by_id(): void {
		// Arrange & Act.
		$page = $this->source->items( 1, 1 );
		$rest = $this->source->items( 2, 10 );

		// Assert.
		$this->assertSame( array( 'value:phone' ), array_map( static fn( $item ): string => (string) $item->key, $page ) );
		$this->assertSame( array( 'value:price-range' ), array_map( static fn( $item ): string => (string) $item->key, $rest ) );
		$this->assertSame( array(), $this->source->items( 3, 10 ) );
	}

	/**
	 * When items are listed with a search, items should keep the values whose name or label holds the text, ignoring case, and a number should match only the place in the list.
	 *
	 * Method under test: {@see ValueSource::items()}
	 *
	 * @param string       $search   The search text.
	 * @param list<string> $expected The names found, in order.
	 */
	#[DataProvider( 'provide_searches' )]
	public function test_items_can_be_searched( string $search, array $expected ): void {
		// Arrange.
		$this->create( 'sale', Type::ShortText, '1', '50% off the Special line' );

		// Act.
		$items = $this->source->items( 0, 10, $search );

		// Assert.
		$this->assertSame( $expected, array_map( static fn( $item ): string => $item->key->item, $items ) );
	}

	/**
	 * Gives searches and the names they find. The values are amount, phone, price-range and sale, in that order.
	 *
	 * @return array<string, array{string, list<string>}>
	 */
	public static function provide_searches(): array {
		return array(
			'part of a name'           => array( 'RANG', array( 'price-range' ) ),
			'part of a label only'     => array( 'special', array( 'sale' ) ),
			'a label with a space'     => array( 'price r', array( 'price-range' ) ),
			'a name and a label'       => array( 'pho', array( 'phone' ) ),
			'text around the search'   => array( '  phone  ', array( 'phone' ) ),
			'every match, in order'    => array( 'p', array( 'phone', 'price-range', 'sale' ) ),
			'a percent sign'           => array( '%', array( 'sale' ) ),
			'text with a percent sign' => array( '0% o', array( 'sale' ) ),
			'a number is a place'      => array( '2', array( 'phone' ) ),
			'a place that is missing'  => array( '9', array() ),
			'nothing matches'          => array( 'zebra', array() ),
			'a blank search'           => array( '   ', array( 'amount', 'phone', 'price-range', 'sale' ) ),
		);
	}

	/**
	 * When items are listed with a search and after an ID, items should count places in the whole list, and the limit should apply to the matches.
	 *
	 * Method under test: {@see ValueSource::items()}
	 */
	public function test_a_search_pages_by_place_and_limits_the_matches(): void {
		// Arrange.
		$this->create( 'sale', Type::ShortText, '1', 'Sale' );

		// Act.
		$first = $this->source->items( 0, 1, 'p' );
		$next  = $this->source->items( $first[0]->id, 1, 'p' );

		// Assert.
		$this->assertSame( array( 'phone', 'price-range' ), array( $first[0]->key->item, $next[0]->key->item ) );
		$this->assertSame( array( 2, 3 ), array( $first[0]->id, $next[0]->id ) );
	}

	/**
	 * When one item is asked for, item should give it, or null for a missing value or another source.
	 *
	 * Method under test: {@see ValueSource::item()}
	 */
	public function test_item_finds_one_value(): void {
		// Arrange & Act.
		$found = $this->source->item( ItemKey::value( 'phone' ) );

		// Assert.
		$this->assertNotNull( $found );
		$this->assertSame( 'Phone', $found->label );
		$this->assertSame( 2, $found->id );
		$this->assertNull( $this->source->item( ItemKey::value( 'nothing' ) ) );
		$this->assertNull( $this->source->item( new ItemKey( 'product', '2' ) ) );
	}

	/**
	 * When the titles of values are asked for, titles should give the labels of the values that exist, and leave out missing values and other sources.
	 *
	 * Method under test: {@see ValueSource::titles()}
	 */
	public function test_titles_give_the_labels_of_existing_values(): void {
		// Arrange.
		$keys = array( ItemKey::value( 'phone' ), ItemKey::value( 'nothing' ), new ItemKey( 'product', 'phone' ) );

		// Act.
		$titles = $this->source->titles( $keys );

		// Assert.
		$this->assertSame( array( 'value:phone' => 'Phone' ), $titles );
	}

	// endregion listing

	// region read

	/**
	 * When values are read, read should give their five fields, and leave out missing ones and other sources.
	 *
	 * Method under test: {@see ValueSource::read()}
	 */
	public function test_read_gives_the_five_fields(): void {
		// Arrange.
		$keys = array( ItemKey::value( 'phone' ), ItemKey::value( 'nothing' ), new ItemKey( 'product', '1' ) );

		// Act.
		$read = $this->source->read( $keys );

		// Assert.
		$this->assertSame( array( 'value:phone' ), array_keys( $read ) );
		$this->assertSame( array( 'type', 'limits', 'label', 'description', 'value' ), array_keys( $read['value:phone'] ) );
		$this->assertSame( '555 0100', $read['value:phone']['value'] );
	}

	// endregion read

	// region display

	/**
	 * When a range's value is shown, display should give the text people read.
	 *
	 * Method under test: {@see ValueSource::display()}
	 */
	public function test_display_shows_a_range_as_people_read_it(): void {
		// Arrange & Act.
		$shown = $this->source->display( ItemKey::value( 'price-range' ), 'value', '[8,10]' );

		// Assert.
		$this->assertSame( '8–10', $shown );
	}

	/**
	 * When a field other than the value, or the value of a name with no history at all, is shown, display should give the text as it is.
	 *
	 * Method under test: {@see ValueSource::display()}
	 */
	public function test_display_leaves_other_text_alone(): void {
		// Arrange & Act & Assert.
		$this->assertSame( '[8,10]', $this->source->display( ItemKey::value( 'price-range' ), 'label', '[8,10]' ) );
		$this->assertSame( '[8,10]', $this->source->display( ItemKey::value( 'gone' ), 'value', '[8,10]' ) );
	}

	/**
	 * When the value of a deleted value is shown, display should use the type the history says it had last.
	 *
	 * Method under test: {@see ValueSource::display()}
	 */
	public function test_display_uses_the_last_type_of_a_deleted_value(): void {
		// Arrange.
		$this->create( 'notice', Type::FormattedText, '<p>Open <strong>daily</strong></p>', 'Notice' );
		$this->delete( 'price-range' );
		$this->delete( 'notice' );

		// Act.
		$range  = $this->source->display( ItemKey::value( 'price-range' ), 'value', '[8,10]' );
		$notice = $this->source->display( ItemKey::value( 'notice' ), 'value', '<p>Open <strong>daily</strong></p>' );

		// Assert.
		$this->assertSame( '8–10', $range );
		$this->assertSame( 'Open daily', $notice );
	}

	/**
	 * When many rows of deleted values are shown, display should read the values and the history for their types once, and not again for each row.
	 *
	 * Method under test: {@see ValueSource::display()}
	 */
	public function test_display_reads_the_types_once_for_many_rows(): void {
		// Arrange.
		global $wpdb;
		$this->delete( 'price-range' );
		$this->delete( 'amount' );
		$this->store->forget();
		$before = $wpdb->num_queries;

		// Act.
		for ( $row = 0; $row < 20; ++$row ) {
			$this->source->display( ItemKey::value( 0 === $row % 2 ? 'price-range' : 'amount' ), 'value', 0 === $row % 2 ? '[8,10]' : '5' );
		}
		$queries = $wpdb->num_queries - $before;

		// Assert.
		$this->assertLessThanOrEqual( 2, $queries );
	}

	/**
	 * When field labels are asked for, fieldLabel should give a name for each of the five and the field itself for any other.
	 *
	 * Method under test: {@see ValueSource::fieldLabel()}
	 */
	public function test_field_labels(): void {
		// Arrange & Act & Assert.
		$this->assertSame( 'Value', $this->source->fieldLabel( 'value' ) );
		$this->assertSame( 'Limits', $this->source->fieldLabel( 'limits' ) );
		$this->assertSame( 'other', $this->source->fieldLabel( 'other' ) );
	}

	// endregion display

	// region links and permission

	/**
	 * When an address is asked for, editUrl should call the function it was given.
	 *
	 * Method under test: {@see ValueSource::editUrl()}
	 */
	public function test_edit_url_calls_the_given_function(): void {
		// Arrange & Act & Assert.
		$this->assertSame( 'https://example.test/edit/phone', $this->source->editUrl( ItemKey::value( 'phone' ) ) );
	}

	/**
	 * When a manager looks, isVisible should be true, and false for a visitor.
	 *
	 * Method under test: {@see ValueSource::isVisible()}
	 */
	public function test_only_managers_see_the_values(): void {
		// Arrange & Act & Assert.
		$this->assertFalse( $this->source->isVisible() );
		$this->asManager();
		$this->assertTrue( $this->source->isVisible() );
	}

	// endregion links and permission

	/**
	 * Deletes a value as the system.
	 *
	 * @param string $name The name.
	 */
	private function delete( string $name ): void {
		global $wpdb;
		$version = ( new History( new Db( $wpdb ), new ChangeLog() ) )->latestId( ItemKey::value( $name ) );
		$outcome = $this->store->delete( $name, $version, static fn(): array => array(), Actor::system( Route::Cli ) );
		$this->assertTrue( $outcome->saved );
	}

	/**
	 * Creates a value.
	 *
	 * @param string          $name  The name.
	 * @param Type            $type  The type.
	 * @param string|string[] $value The value.
	 * @param string          $label The label.
	 */
	private function create( string $name, Type $type, string|array $value, string $label ): void {
		$outcome = $this->store->create( new Draft( $name, $type, $value, Limits::fromArray( $type, array() ), $label, 'Description.' ), Actor::system( Route::Cli ) );
		$this->assertTrue( $outcome->saved );
	}
}

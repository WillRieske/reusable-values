<?php
/**
 * Tests for this plugin's own values as a source.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Source;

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
	 * When a field other than the value, or the value of an unknown name, is shown, display should give the text as it is.
	 *
	 * Method under test: {@see ValueSource::display()}
	 */
	public function test_display_leaves_other_text_alone(): void {
		// Arrange & Act & Assert.
		$this->assertSame( '[8,10]', $this->source->display( ItemKey::value( 'price-range' ), 'label', '[8,10]' ) );
		$this->assertSame( '[8,10]', $this->source->display( ItemKey::value( 'gone' ), 'value', '[8,10]' ) );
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

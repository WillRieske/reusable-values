<?php
/**
 * Tests for finding changes made to the values table behind the plugin's back.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Store;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Fields;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\Schema;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

/**
 * Checks that direct changes are recorded once, with the user unknown, and that the plugin's own work never counts.
 */
final class OutsideChangeTest extends IntegrationTestCase {

	/**
	 * The database.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * The history.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * The store under test.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The person who makes the changes.
	 *
	 * @var Actor
	 */
	private Actor $actor;

	/**
	 * Builds the objects and makes sure the tables exist.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$this->db      = new Db( $wpdb );
		$this->history = new History( $this->db, new ChangeLog() );
		$this->store   = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );
		$this->actor   = new Actor( 7, 'Pat Example', Route::Admin );
	}

	// region recordOutsideChanges

	/**
	 * When one field is changed directly, recordOutsideChanges should record one entry with the user unknown, and nothing the second time.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 *
	 * @param string $field The field changed.
	 * @param string $to    Its new text.
	 */
	#[DataProvider( 'directChanges' )]
	public function test_a_direct_change_is_recorded_once( string $field, string $to ): void {
		// Arrange.
		global $wpdb;
		$this->create( 'phone' );
		$before = $this->entriesOf( 'phone' );
		$old    = $this->store->find( 'phone' );
		$wpdb->update( $this->db->table( 'values' ), array( $field => $to ), array( 'name' => 'phone' ) );

		// Act.
		$first  = $this->store->recordOutsideChanges( $this->actor );
		$second = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$this->assertCount( 1, $first );
		$this->assertSame( array(), $second );
		$entries = $this->entriesOf( 'phone' );
		$this->assertCount( count( $before ) + 1, $entries );
		$entry = $entries[ count( $before ) ];
		$this->assertSame( array( ChangeType::OutsideChange, $field, null, '' ), array( $entry->type, $entry->field, $entry->userId, $entry->userName ) );
		$this->assertSame( array( $old?->fields()[ $field ], $to ), array( $entry->oldValue, $entry->newValue ) );
		$stored = $this->store->find( 'phone' );
		$this->assertSame( $entry->id, $stored?->version );
		$this->assertSame( 0, $stored->modifiedBy );
		$this->assertSame( $entry->id, $first[0]->id );
	}

	/**
	 * When a row is inserted directly, recordOutsideChanges should record five entries from none.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_a_row_inserted_directly_gives_five_entries_from_none(): void {
		// Arrange.
		global $wpdb;
		$wpdb->insert(
			$this->db->table( 'values' ),
			array(
				'name'        => 'direct',
				'type'        => 'short-text',
				'value'       => 'hello',
				'limits'      => '{"max_length":200}',
				'label'       => 'Direct',
				'description' => 'Made by hand.',
				'version'     => 0,
				'created_at'  => '2020-01-01 00:00:00',
				'modified_at' => '2020-01-01 00:00:00',
			)
		);

		// Act.
		$changes = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$entries = $this->entriesOf( 'direct' );
		$this->assertCount( 5, $changes );
		$this->assertSame( Fields::ALL, array_map( static fn( HistoryEntry $e ): string => $e->field, $entries ) );
		foreach ( $entries as $entry ) {
			$this->assertSame( array( ChangeType::OutsideChange, null, null ), array( $entry->type, $entry->oldValue, $entry->userId ) );
		}
		$this->assertSame( $entries[4]->id, $this->store->find( 'direct' )?->version );
		$this->assertSame( array(), $this->store->recordOutsideChanges( $this->actor ) );
	}

	/**
	 * When a row is deleted directly, recordOutsideChanges should record five entries to none.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_a_row_deleted_directly_gives_five_entries_to_none(): void {
		// Arrange.
		global $wpdb;
		$this->create( 'phone' );
		$wpdb->delete( $this->db->table( 'values' ), array( 'name' => 'phone' ) );

		// Act.
		$changes = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$this->assertCount( 5, $changes );
		$entries = array_slice( $this->entriesOf( 'phone' ), 5 );
		$this->assertSame( Fields::ALL, array_map( static fn( HistoryEntry $e ): string => $e->field, $entries ) );
		foreach ( $entries as $entry ) {
			$this->assertSame( array( ChangeType::OutsideChange, null, null ), array( $entry->type, $entry->newValue, $entry->userId ) );
		}
		$this->assertSame( array(), $this->store->recordOutsideChanges( $this->actor ) );
		$this->assertSame( array(), $this->history->existingValueNames() );
	}

	/**
	 * When limits are rewritten in another spelling with the same meaning, recordOutsideChanges should record nothing.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_limits_with_the_same_meaning_are_not_a_change(): void {
		// Arrange.
		global $wpdb;
		$this->store->create(
			new Draft(
				'people',
				Type::WholeNumber,
				'5',
				Limits::fromArray(
					Type::WholeNumber,
					array(
						'min' => 0,
						'max' => 100,
					)
				),
				'People',
				'How many.'
			),
			$this->actor
		);
		$wpdb->update( $this->db->table( 'values' ), array( 'limits' => '{"max":"100","min":"0"}' ), array( 'name' => 'people' ) );

		// Act.
		$changes = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$this->assertSame( array(), $changes );
		$this->assertCount( 5, $this->entriesOf( 'people' ) );
	}

	/**
	 * When the plugin's own operations run, a check after each should record nothing.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_the_plugins_own_work_is_never_an_outside_change(): void {
		// Arrange.
		$steps   = array();
		$version = static fn( ValueStore $store ): int => $store->find( 'phone' )->version ?? 0;

		// Act.
		$this->create( 'phone' );
		$steps[] = $this->store->recordOutsideChanges( $this->actor );
		$this->store->update( $this->draft( 'phone', '777', 'Telephone' ), $version( $this->store ), $this->actor );
		$steps[] = $this->store->recordOutsideChanges( $this->actor );
		$this->store->restoreVersion( 'phone', $this->entriesOf( 'phone' )[4]->id, $version( $this->store ), $this->actor );
		$steps[] = $this->store->recordOutsideChanges( $this->actor );
		$this->store->delete( 'phone', $version( $this->store ), static fn(): array => array(), $this->actor );
		$steps[] = $this->store->recordOutsideChanges( $this->actor );
		$deleted = $this->entriesOf( 'phone' );
		$before  = array_values( array_filter( $deleted, static fn( HistoryEntry $e ): bool => 'value' === $e->field && ChangeType::Delete !== $e->type ) );
		$this->store->restoreVersion( 'phone', $before[ count( $before ) - 1 ]->id, $deleted[ count( $deleted ) - 1 ]->id, $this->actor );
		$steps[] = $this->store->recordOutsideChanges( $this->actor );
		$this->store->convertAll( static fn( StoredValue $row ): array => array( 'label' => $row->label . '!' ), $this->actor );
		$steps[] = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$this->assertSame( array( array(), array(), array(), array(), array(), array() ), $steps );
		$this->assertNotNull( $this->store->find( 'phone' ) );
		$types = array_unique( array_map( static fn( HistoryEntry $e ): string => $e->type->value, $this->entriesOf( 'phone' ) ) );
		$this->assertSame( array( 'Create', 'Edit', 'RestoreVersion', 'Delete', 'Upgrade' ), array_values( $types ) );
	}

	/**
	 * When a row has a name of digits only, recordOutsideChanges and convertAll should treat the name as text and not fail.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_a_name_of_digits_is_handled_as_text(): void {
		// Arrange.
		global $wpdb;
		$this->create( 'phone' );
		$wpdb->insert(
			$this->db->table( 'values' ),
			array(
				'name'        => '2024',
				'type'        => 'short-text',
				'value'       => '2024',
				'limits'      => '{}',
				'label'       => 'Year',
				'description' => 'A year.',
				'version'     => 0,
				'created_at'  => '2000-01-01 00:00:00',
				'modified_at' => '2000-01-01 00:00:00',
			)
		);
		$wpdb->update( $this->db->table( 'values' ), array( 'value' => 'changed' ), array( 'name' => 'phone' ) );

		// Act.
		$changes = $this->store->recordOutsideChanges( $this->actor );
		$this->store->convertAll( static fn(): array => array(), $this->actor );

		// Assert.
		$this->assertCount( 6, $changes );
		$this->assertCount( 5, $this->entriesOf( '2024' ) );
		$this->assertSame( array(), $this->store->recordOutsideChanges( $this->actor ) );
	}

	// endregion recordOutsideChanges

	// region update

	/**
	 * When a value is changed directly after a form was opened, update should fail with changed_since and keep the entry.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_a_direct_change_after_a_form_opened_blocks_the_save_but_stays_recorded(): void {
		// Arrange.
		global $wpdb;
		$this->create( 'phone' );
		$opened = $this->store->find( 'phone' )->version ?? 0;
		$wpdb->update( $this->db->table( 'values' ), array( 'value' => 'sneaky' ), array( 'name' => 'phone' ) );

		// Act.
		$outcome = $this->store->update( $this->draft( 'phone', '999', 'Phone' ), $opened, $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'changed_since', $outcome->errors['form'] ?? null );
		$this->assertSame( 'sneaky', $outcome->current?->value );
		$entries = $this->entriesOf( 'phone' );
		$this->assertCount( 6, $entries );
		$this->assertSame( array( ChangeType::OutsideChange, 'value', 'sneaky' ), array( $entries[5]->type, $entries[5]->field, $entries[5]->newValue ) );
		$this->assertSame( $entries[5]->id, $outcome->current->version );
	}

	// endregion update

	/**
	 * Gives each field with a text it can be changed to directly.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function directChanges(): array {
		return array(
			'value'       => array( 'value', 'changed' ),
			'type'        => array( 'type', 'email' ),
			'limits'      => array( 'limits', '{"max_length":300}' ),
			'label'       => array( 'label', 'Changed label' ),
			'description' => array( 'description', 'Changed description.' ),
		);
	}

	/**
	 * Creates a short text value.
	 *
	 * @param string $name The name.
	 */
	private function create( string $name ): void {
		$outcome = $this->store->create( $this->draft( $name, '555', 'Phone' ), $this->actor );
		$this->assertTrue( $outcome->saved );
	}

	/**
	 * Builds a short text draft.
	 *
	 * @param string $name  The name.
	 * @param string $value The value.
	 * @param string $label The label.
	 */
	private function draft( string $name, string $value, string $label ): Draft {
		return new Draft( $name, Type::ShortText, $value, Limits::fromArray( Type::ShortText, array() ), $label, 'A phone number.' );
	}

	/**
	 * Gives every entry of a value, oldest first.
	 *
	 * @param string $name The value.
	 * @return list<HistoryEntry>
	 */
	private function entriesOf( string $name ): array {
		return array_reverse( $this->history->page( new HistoryQuery( array( 'value' ), $name ), 500 ) );
	}
}

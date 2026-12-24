<?php
/**
 * Tests for the value store.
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
use ReusableValues\Core\ShortcodeText;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validation;
use ReusableValues\Core\Validator;
use ReusableValues\Registry\Registration;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\Outcome;
use ReusableValues\Store\Schema;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

/**
 * Checks every write of the store: what it records, what it refuses, and that a failure leaves nothing behind.
 */
final class ValueStoreTest extends IntegrationTestCase {

	/**
	 * The database.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * The history the store writes to.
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

	/**
	 * Removes the triggers a test may have left and puts the tables back.
	 */
	protected function tearDown(): void {
		$this->dropTriggers();
		$this->installTables();
		parent::tearDown();
	}

	// region create

	/**
	 * When a valid value is created, create should write five Create entries from none, in write order, and set the version.
	 *
	 * Method under test: {@see ValueStore::create()}
	 */
	public function test_create_writes_five_entries_from_none(): void {
		// Arrange.
		$draft = $this->draft( 'phone', '555-0100', Type::ShortText, null, 'Phone', 'The phone number.' );

		// Act.
		$outcome = $this->store->create( $draft, $this->actor, 'first' );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertTrue( $outcome->changed );
		$entries = $this->entriesOf( 'phone' );
		$this->assertSame( Fields::ALL, array_map( static fn( HistoryEntry $e ): string => $e->field, $entries ) );
		foreach ( $entries as $entry ) {
			$this->assertSame( ChangeType::Create, $entry->type );
			$this->assertNull( $entry->oldValue );
			$this->assertSame( 'first', $entry->reason );
		}
		$this->assertSame( array( 'short-text', '{"max_length":200}', 'Phone', 'The phone number.', '555-0100' ), array_map( static fn( HistoryEntry $e ): ?string => $e->newValue, $entries ) );
		$stored = $this->store->find( 'phone' );
		$this->assertInstanceOf( StoredValue::class, $stored );
		$this->assertSame( $entries[4]->id, $stored->version );
		$this->assertCount( 5, $outcome->changes );
		$this->assertSame( $stored->version, $outcome->current?->version );
	}

	/**
	 * When the value is created, create should set the created and modified time and user.
	 *
	 * Method under test: {@see ValueStore::create()}
	 */
	public function test_create_sets_times_and_users(): void {
		// Arrange.
		$now = time();

		// Act.
		$this->store->create( $this->draft(), $this->actor );

		// Assert.
		$stored = $this->store->find( 'phone' );
		$this->assertInstanceOf( StoredValue::class, $stored );
		$this->assertSame( 7, $stored->createdBy );
		$this->assertSame( 7, $stored->modifiedBy );
		$this->assertEqualsWithDelta( $now, strtotime( $stored->createdAt . ' UTC' ), 5 );
		$this->assertEqualsWithDelta( $now, strtotime( $stored->modifiedAt . ' UTC' ), 5 );
	}

	/**
	 * When a field is invalid, create should refuse it under that field's key, and write nothing.
	 *
	 * Method under test: {@see ValueStore::create()}
	 *
	 * @param Draft  $draft The draft with one bad field.
	 * @param string $key   The key the refusal is under.
	 * @param string $code  The refusal code.
	 */
	#[DataProvider( 'invalidDrafts' )]
	public function test_create_refuses_invalid_fields( Draft $draft, string $key, string $code ): void {
		// Arrange & Act.
		$outcome = $this->store->create( $draft, $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( $code, $this->codeOf( $outcome, $key ) );
		$this->assertSame( 0, $this->rowCount( 'history' ) );
		$this->assertSame( 0, $this->rowCount( 'values' ) );
	}

	/**
	 * When the name is taken, create should refuse it and show the stored value.
	 *
	 * Method under test: {@see ValueStore::create()}
	 */
	public function test_create_refuses_a_taken_name(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );

		// Act.
		$outcome = $this->store->create( $this->draft( 'phone', '999' ), $this->actor );

		// Assert.
		$this->assertSame( 'name_taken', $this->codeOf( $outcome, 'name' ) );
		$this->assertSame( '555', $outcome->current?->value );
		$this->assertCount( 5, $this->entriesOf( 'phone' ) );
	}

	/**
	 * When a deleted name comes back with another type, create should refuse it; with the same type, accept it.
	 *
	 * Method under test: {@see ValueStore::create()}
	 */
	public function test_create_checks_the_type_of_a_deleted_name(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		$this->store->delete( 'phone', $this->versionOf( 'phone' ), static fn(): array => array(), $this->actor );

		// Act.
		$other = $this->store->create( $this->draft( 'phone', '5', Type::WholeNumber ), $this->actor );
		$same  = $this->store->create( $this->draft( 'phone', '666' ), $this->actor );

		// Assert.
		$this->assertFalse( $other->saved );
		$this->assertSame( 'type_differs_from_deleted', $this->codeOf( $other, 'type' ) );
		$this->assertTrue( $same->saved );
		$this->assertSame( '666', $this->store->find( 'phone' )?->value );
	}

	/**
	 * When a formatted text contains itself or closes a loop through others, create should refuse it with the loop.
	 *
	 * Method under test: {@see ValueStore::create()}
	 */
	public function test_create_refuses_a_loop(): void {
		// Arrange.
		$this->store->create( $this->formatted( 'b', 'See [reusable_value name="c"]' ), $this->actor );
		$this->store->create( $this->formatted( 'c', 'See [reusable_value name="a"]' ), $this->actor );

		// Act.
		$self   = $this->store->create( $this->formatted( 'd', '[reusable_value name="d"]' ), $this->actor );
		$closed = $this->store->create( $this->formatted( 'a', 'See [reusable_value name="b"]' ), $this->actor );

		// Assert.
		$this->assertSame( 'loop', $this->codeOf( $self, 'value' ) );
		$this->assertSame( array( 'd', 'd' ), $self->loop );
		$this->assertSame( 'loop', $this->codeOf( $closed, 'value' ) );
		$this->assertSame( array( 'a', 'b', 'c', 'a' ), $closed->loop );
		$this->assertNull( $this->store->find( 'a' ) );
		$this->assertNull( $this->store->find( 'd' ) );
	}

	// endregion create

	// region update

	/**
	 * When only the label changes, update should record one Edit entry and move the version.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_records_only_what_changed(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		$before = $this->versionOf( 'phone' );

		// Act.
		$outcome = $this->store->update( $this->draft( 'phone', '555', Type::ShortText, null, 'Telephone' ), $before, $this->actor, 'rename' );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertTrue( $outcome->changed );
		$entries = $this->entriesOf( 'phone' );
		$this->assertCount( 6, $entries );
		$last = $entries[5];
		$this->assertSame( array( 'label', 'Phone', 'Telephone', ChangeType::Edit, 'rename' ), array( $last->field, $last->oldValue, $last->newValue, $last->type, $last->reason ) );
		$this->assertSame( $last->id, $this->versionOf( 'phone' ) );
		$this->assertSame( 'Telephone', $this->store->find( 'phone' )?->label );
	}

	/**
	 * When nothing differs, update should save nothing, record nothing and keep the version.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_with_no_change_records_nothing(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		$before = $this->store->find( 'phone' );

		// Act.
		$outcome = $this->store->update( $this->draft( 'phone', '  555 ' ), $this->versionOf( 'phone' ), new Actor( 8, 'Sam', Route::Admin ) );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertFalse( $outcome->changed );
		$this->assertSame( array(), $outcome->changes );
		$this->assertCount( 5, $this->entriesOf( 'phone' ) );
		$this->assertEquals( $before, $this->store->find( 'phone' ) );
	}

	/**
	 * When the form's version is old, update should refuse and hand back the newer value.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_refuses_a_wrong_version(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		$old = $this->versionOf( 'phone' );
		$this->store->update( $this->draft( 'phone', '777' ), $old, $this->actor );

		// Act.
		$outcome = $this->store->update( $this->draft( 'phone', '888' ), $old, $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'changed_since', $this->codeOf( $outcome, 'form' ) );
		$this->assertSame( '777', $outcome->current?->value );
		$this->assertSame( '777', $this->store->find( 'phone' )?->value );
	}

	/**
	 * When the value is gone or the type differs, update should refuse.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_refuses_a_missing_value_and_a_changed_type(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );

		// Act.
		$missing = $this->store->update( $this->draft( 'nothing' ), 1, $this->actor );
		$type    = $this->store->update( $this->draft( 'phone', '5', Type::WholeNumber ), $this->versionOf( 'phone' ), $this->actor );

		// Assert.
		$this->assertSame( 'gone', $this->codeOf( $missing, 'form' ) );
		$this->assertSame( 'type_fixed', $this->codeOf( $type, 'type' ) );
		$this->assertSame( 'short-text', $this->store->find( 'phone' )?->type );
	}

	/**
	 * When new limits exclude the unchanged value, update should refuse the limits.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_refuses_limits_that_exclude_the_value(): void {
		// Arrange.
		$this->store->create( $this->draft( 'people', '50', Type::WholeNumber, Limits::fromArray( Type::WholeNumber, array( 'max' => 100 ) ) ), $this->actor );

		// Act.
		$outcome = $this->store->update( $this->draft( 'people', '50', Type::WholeNumber, Limits::fromArray( Type::WholeNumber, array( 'max' => 10 ) ) ), $this->versionOf( 'people' ), $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'limits_exclude_value', $this->codeOf( $outcome, 'limits' ) );
		$this->assertSame( '{"max":100}', $this->store->find( 'people' )?->limits );
	}

	/**
	 * When value and limits change together, update should judge the value by the new limits.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_judges_a_new_value_by_the_new_limits(): void {
		// Arrange.
		$this->store->create( $this->draft( 'people', '5', Type::WholeNumber, Limits::fromArray( Type::WholeNumber, array( 'max' => 10 ) ) ), $this->actor );
		$limits = Limits::fromArray( Type::WholeNumber, array( 'max' => 100 ) );

		// Act.
		$refused = $this->store->update( $this->draft( 'people', '500', Type::WholeNumber, $limits ), $this->versionOf( 'people' ), $this->actor );
		$saved   = $this->store->update( $this->draft( 'people', '50', Type::WholeNumber, $limits ), $this->versionOf( 'people' ), $this->actor );

		// Assert.
		$this->assertSame( 'number_max', $this->codeOf( $refused, 'value' ) );
		$this->assertTrue( $saved->saved );
		$this->assertSame( array( '50', '{"max":100}' ), array( $this->store->find( 'people' )?->value, $this->store->find( 'people' )?->limits ) );
	}

	/**
	 * When the value is required, update should ignore the draft's limits, label and description, and write only the value.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_of_a_required_value_writes_only_the_value(): void {
		// Arrange.
		$code = Limits::fromArray( Type::WholeNumber, array( 'max' => 100 ) );
		$this->store->create( $this->draft( 'seats', '5', Type::WholeNumber, $code, 'Seats', 'How many seats.' ), $this->actor );
		$this->store->setRequired( array( 'seats' => new Registration( 'seats', Type::WholeNumber, '5', $code, 'Seats', 'How many seats.' ) ) );
		$loose = Limits::fromArray( Type::WholeNumber, array( 'max' => 1000 ) );

		// Act.
		$refused = $this->store->update( $this->draft( 'seats', '500', Type::WholeNumber, $loose, 'Changed', 'Changed.' ), $this->versionOf( 'seats' ), $this->actor );
		$saved   = $this->store->update( $this->draft( 'seats', '50', Type::WholeNumber, $loose, 'Changed', 'Changed.' ), $this->versionOf( 'seats' ), $this->actor );

		// Assert.
		$this->assertFalse( $refused->saved );
		$this->assertSame( 'number_max', $this->codeOf( $refused, 'value' ) );
		$this->assertTrue( $saved->saved );
		$stored = $this->store->find( 'seats' );
		$this->assertSame( array( '50', 'Seats', 'How many seats.', '{"max":100}' ), array( $stored?->value, $stored?->label, $stored?->description, $stored?->limits ) );
		$this->assertCount( 6, $this->entriesOf( 'seats' ) );
	}

	/**
	 * When the value changes, update should set the modified time and user and keep the created ones.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_sets_the_modified_time_and_user(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		global $wpdb;
		$wpdb->update( $this->db->table( 'values' ), array( 'modified_at' => '2000-01-01 00:00:00' ), array( 'name' => 'phone' ) );
		$now = time();

		// Act.
		$this->store->update( $this->draft( 'phone', '600' ), $this->versionOf( 'phone' ), new Actor( 8, 'Sam', Route::Admin ) );

		// Assert.
		$stored = $this->store->find( 'phone' );
		$this->assertSame( array( 7, 8 ), array( $stored?->createdBy, $stored?->modifiedBy ) );
		$this->assertEqualsWithDelta( $now, strtotime( ( $stored->modifiedAt ?? '' ) . ' UTC' ), 5 );
	}

	/**
	 * When a formatted text would close a loop, update should refuse it with the loop, after the version check.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_refuses_a_loop(): void {
		// Arrange.
		$this->store->create( $this->formatted( 'a', 'plain' ), $this->actor );
		$this->store->create( $this->formatted( 'b', 'See [reusable_value name="a"]' ), $this->actor );
		$version = $this->versionOf( 'a' );

		// Act.
		$loop  = $this->store->update( $this->formatted( 'a', 'See [reusable_value name="b"]' ), $version, $this->actor );
		$stale = $this->store->update( $this->formatted( 'a', 'See [reusable_value name="b"]' ), 1, $this->actor );

		// Assert.
		$this->assertSame( 'loop', $this->codeOf( $loop, 'value' ) );
		$this->assertSame( array( 'a', 'b', 'a' ), $loop->loop );
		$this->assertSame( 'changed_since', $this->codeOf( $stale, 'form' ) );
		$this->assertSame( array(), $stale->loop );
		$this->assertSame( 'plain', $this->store->find( 'a' )?->value );
	}

	/**
	 * When a formatted text contains itself or closes a loop through two others, update should refuse it with the loop.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_update_refuses_a_self_containing_text_and_a_loop_through_two_others(): void {
		// Arrange.
		$this->store->create( $this->formatted( 'b', 'See [reusable_value name="c"]' ), $this->actor );
		$this->store->create( $this->formatted( 'c', 'See [reusable_value name="a"]' ), $this->actor );
		$this->store->create( $this->formatted( 'a', 'plain' ), $this->actor );
		$version = $this->versionOf( 'a' );

		// Act.
		$self   = $this->store->update( $this->formatted( 'a', '[reusable_value name="a"]' ), $version, $this->actor );
		$closed = $this->store->update( $this->formatted( 'a', 'See [reusable_value name="b"]' ), $version, $this->actor );

		// Assert.
		$this->assertSame( 'loop', $this->codeOf( $self, 'value' ) );
		$this->assertSame( array( 'a', 'a' ), $self->loop );
		$this->assertSame( 'loop', $this->codeOf( $closed, 'value' ) );
		$this->assertSame( array( 'a', 'b', 'c', 'a' ), $closed->loop );
		$this->assertSame( 'plain', $this->store->find( 'a' )?->value );
	}

	// endregion update

	// region delete

	/**
	 * When a value is deleted, delete should write five Delete entries to none and remove the row.
	 *
	 * Method under test: {@see ValueStore::delete()}
	 */
	public function test_delete_writes_five_entries_to_none(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );

		// Act.
		$outcome = $this->store->delete( 'phone', $this->versionOf( 'phone' ), static fn(): array => array(), $this->actor, 'gone' );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertNull( $this->store->find( 'phone' ) );
		$entries = array_slice( $this->entriesOf( 'phone' ), 5 );
		$this->assertSame( Fields::ALL, array_map( static fn( HistoryEntry $e ): string => $e->field, $entries ) );
		foreach ( $entries as $entry ) {
			$this->assertSame( array( ChangeType::Delete, null, 'gone' ), array( $entry->type, $entry->newValue, $entry->reason ) );
		}
		$this->assertNull( $outcome->current );
	}

	/**
	 * When the value is required, used or changed since the form, delete should refuse.
	 *
	 * Method under test: {@see ValueStore::delete()}
	 */
	public function test_delete_refuses_required_used_and_stale(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone' ), $this->actor );
		$this->store->create( $this->draft( 'fax' ), $this->actor );
		$this->store->setRequired( array( 'phone' => new Registration( 'phone', Type::ShortText, '555', Limits::fromArray( Type::ShortText, array() ), 'Phone', 'A phone number.' ) ) );
		$version = $this->versionOf( 'fax' );

		// Act.
		$required = $this->store->delete( 'phone', $this->versionOf( 'phone' ), static fn(): array => array(), $this->actor );
		$used     = $this->store->delete( 'fax', $version, static fn(): array => array( 'About us' ), $this->actor );
		$stale    = $this->store->delete( 'fax', $version - 1, static fn(): array => array( 'About us' ), $this->actor );
		$missing  = $this->store->delete( 'nothing', 1, static fn(): array => array(), $this->actor );

		// Assert.
		$this->assertSame( 'required', $this->codeOf( $required, 'form' ) );
		$this->assertSame( 'in_use', $this->codeOf( $used, 'form' ) );
		$this->assertSame( 'changed_since', $this->codeOf( $stale, 'form' ) );
		$this->assertSame( 'gone', $this->codeOf( $missing, 'form' ) );
		$this->assertNotNull( $this->store->find( 'phone' ) );
		$this->assertNotNull( $this->store->find( 'fax' ) );
		$this->assertCount( 10, $this->history->page( new HistoryQuery(), 100 ) );
	}

	/**
	 * When another process starts using the value after all() was read, delete should see it with a fresh search.
	 *
	 * Method under test: {@see ValueStore::delete()}
	 */
	public function test_delete_sees_a_use_saved_after_all_was_read(): void {
		// Arrange.
		$this->store->create( $this->draft( 'b' ), $this->actor );
		$this->store->all();
		$output = $this->runWp( 'save-value.php', array( 'create', 'a', 'formatted-text', 'See [reusable_value name="b"]' ) );
		$this->assertStringContainsString( "result saved\n", $output );
		$store   = $this->store;
		$used_in = static function () use ( $store ): array {
			$names = array();
			foreach ( $store->all() as $value ) {
				if ( in_array( 'b', ShortcodeText::names( $value->value ), true ) ) {
					$names[] = $value->name;
				}
			}
			return $names;
		};

		// Act.
		$outcome = $this->store->delete( 'b', $this->versionOf( 'b' ), $used_in, $this->actor );

		// Assert.
		$this->assertSame( 'in_use', $this->codeOf( $outcome, 'form' ) );
		$this->assertNotNull( $this->store->find( 'b' ) );
	}

	// endregion delete

	// region restoreVersion

	/**
	 * When the value exists, restoreVersion should restore only the value and keep the later entries.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_restores_only_the_value(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone', 'one' ), $this->actor );
		$first = $this->entryId( 'phone', 'value', 0 );
		$this->store->update( $this->draft( 'phone', 'two', Type::ShortText, null, 'Telephone' ), $this->versionOf( 'phone' ), $this->actor );
		$count = count( $this->entriesOf( 'phone' ) );
		global $wpdb;
		$wpdb->update( $this->db->table( 'values' ), array( 'modified_at' => '2000-01-01 00:00:00' ), array( 'name' => 'phone' ) );
		$now = time();

		// Act.
		$outcome = $this->store->restoreVersion( 'phone', $first, $this->versionOf( 'phone' ), new Actor( 8, 'Sam', Route::Admin ), 'oops' );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$stored = $this->store->find( 'phone' );
		$this->assertSame( array( 'one', 'Telephone', 8 ), array( $stored?->value, $stored?->label, $stored?->modifiedBy ) );
		$this->assertEqualsWithDelta( $now, strtotime( ( $stored->modifiedAt ?? '' ) . ' UTC' ), 5 );
		$entries = $this->entriesOf( 'phone' );
		$this->assertCount( $count + 1, $entries );
		$last = $entries[ $count ];
		$this->assertSame( array( 'value', 'two', 'one', ChangeType::RestoreVersion, 'oops' ), array( $last->field, $last->oldValue, $last->newValue, $last->type, $last->reason ) );
		$this->assertSame( $last->id, $stored?->version );
	}

	/**
	 * When the value was deleted, restoreVersion should bring it back with all five fields from that time.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_brings_back_a_deleted_value(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone', 'one', Type::ShortText, null, 'Phone', 'Old words.' ), $this->actor );
		$first = $this->entryId( 'phone', 'value', 0 );
		$this->store->update( $this->draft( 'phone', 'two', Type::ShortText, null, 'Telephone', 'New words.' ), $this->versionOf( 'phone' ), $this->actor );
		$this->store->delete( 'phone', $this->versionOf( 'phone' ), static fn(): array => array(), $this->actor );

		// Act.
		$outcome = $this->store->restoreVersion( 'phone', $first, $this->history->latestId( ItemKey::value( 'phone' ) ), $this->actor );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$stored = $this->store->find( 'phone' );
		$this->assertInstanceOf( StoredValue::class, $stored );
		$this->assertSame( array( 'short-text', '{"max_length":200}', 'Phone', 'Old words.', 'one' ), array_values( $stored->fields() ) );
		$this->assertCount( 5, $outcome->changes );
		$this->assertSame( ChangeType::RestoreVersion, $outcome->changes[0]->type );
		$this->assertSame( $outcome->changes[4]->id, $stored->version );
	}

	/**
	 * When the old value is outside the current limits, restoreVersion should refuse it.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_refuses_a_value_outside_the_limits(): void {
		// Arrange.
		$this->store->create( $this->draft( 'people', '50', Type::WholeNumber, Limits::fromArray( Type::WholeNumber, array( 'max' => 100 ) ) ), $this->actor );
		$first = $this->entryId( 'people', 'value', 0 );
		$this->store->update( $this->draft( 'people', '5', Type::WholeNumber, Limits::fromArray( Type::WholeNumber, array( 'max' => 10 ) ) ), $this->versionOf( 'people' ), $this->actor );

		// Act.
		$outcome = $this->store->restoreVersion( 'people', $first, $this->versionOf( 'people' ), $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'number_max', $this->codeOf( $outcome, 'value' ) );
		$this->assertSame( '5', $this->store->find( 'people' )?->value );
	}

	/**
	 * When the type was changed directly, restoreVersion should put the type and limits back too.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_puts_back_a_type_changed_directly(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft( 'phone', '12' ), $this->actor );
		$first = $this->entryId( 'phone', 'value', 0 );
		$this->store->update( $this->draft( 'phone', '13' ), $this->versionOf( 'phone' ), $this->actor );
		$wpdb->update(
			$this->db->table( 'values' ),
			array(
				'type'   => 'whole-number',
				'limits' => '{}',
			),
			array( 'name' => 'phone' )
		);

		// Act. The first try finds the direct change, which the form could not have known.
		$stale   = $this->store->restoreVersion( 'phone', $first, $this->versionOf( 'phone' ), $this->actor );
		$outcome = $this->store->restoreVersion( 'phone', $first, (int) $stale->current?->version, $this->actor );

		// Assert.
		$this->assertSame( 'changed_since', $this->codeOf( $stale, 'form' ) );
		$this->assertTrue( $outcome->saved );
		$stored = $this->store->find( 'phone' );
		$this->assertSame( array( 'short-text', '{"max_length":200}', '12' ), array( $stored?->type, $stored?->limits, $stored?->value ) );
	}

	/**
	 * When a form was opened before a deletion, the save should be refused after the value is brought back.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_changes_the_version_of_a_value_that_comes_back(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		$opened = $this->versionOf( 'phone' );
		$first  = $this->entryId( 'phone', 'value', 0 );
		$this->store->delete( 'phone', $opened, static fn(): array => array(), $this->actor );
		$this->store->restoreVersion( 'phone', $first, $this->history->latestId( ItemKey::value( 'phone' ) ), $this->actor );

		// Act.
		$outcome = $this->store->update( $this->draft( 'phone', '999' ), $opened, $this->actor );

		// Assert.
		$this->assertSame( 'changed_since', $this->codeOf( $outcome, 'form' ) );
		$this->assertSame( '555', $this->store->find( 'phone' )?->value );
	}

	/**
	 * When the value is required, restoreVersion should check the value against the registration's limits.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_of_a_required_value_uses_the_registration_limits(): void {
		// Arrange.
		$wide = Limits::fromArray( Type::WholeNumber, array( 'max' => 1000 ) );
		$code = Limits::fromArray( Type::WholeNumber, array( 'max' => 100 ) );
		$this->store->create( $this->draft( 'seats', '500', Type::WholeNumber, $wide, 'Seats', 'How many seats.' ), $this->actor );
		$big = $this->entryId( 'seats', 'value', 0 );
		$this->store->update( $this->draft( 'seats', '5', Type::WholeNumber, $wide, 'Seats', 'How many seats.' ), $this->versionOf( 'seats' ), $this->actor );
		$this->store->setRequired( array( 'seats' => new Registration( 'seats', Type::WholeNumber, '5', $code, 'Seats', 'How many seats.' ) ) );

		// Act.
		$outcome = $this->store->restoreVersion( 'seats', $big, $this->versionOf( 'seats' ), $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'number_max', $this->codeOf( $outcome, 'value' ) );
		$this->assertSame( '5', $this->store->find( 'seats' )?->value );
	}

	/**
	 * When an old text contained a shortcode that would now close a loop, restoreVersion should refuse it with the loop.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_refuses_a_loop(): void {
		// Arrange.
		$this->store->create( $this->formatted( 'a', 'See [reusable_value name="b"]' ), $this->actor );
		$old = $this->entryId( 'a', 'value', 0 );
		$this->store->update( $this->formatted( 'a', 'plain' ), $this->versionOf( 'a' ), $this->actor );
		$this->store->create( $this->formatted( 'b', 'See [reusable_value name="a"]' ), $this->actor );

		// Act.
		$outcome = $this->store->restoreVersion( 'a', $old, $this->versionOf( 'a' ), $this->actor );

		// Assert.
		$this->assertSame( 'loop', $this->codeOf( $outcome, 'value' ) );
		$this->assertSame( array( 'a', 'b', 'a' ), $outcome->loop );
		$this->assertSame( 'plain', $this->store->find( 'a' )?->value );
	}

	/**
	 * When an old text contained itself or a loop through two others, restoreVersion should refuse it with the loop.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_refuses_a_self_containing_text_and_a_loop_through_two_others(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->formatted( 'a', 'See [reusable_value name="b"]' ), $this->actor );
		$through_others = $this->entryId( 'a', 'value', 0 );
		$this->store->update( $this->formatted( 'a', 'plain' ), $this->versionOf( 'a' ), $this->actor );
		$this->store->create( $this->formatted( 'b', 'See [reusable_value name="c"]' ), $this->actor );
		$this->store->create( $this->formatted( 'c', 'See [reusable_value name="a"]' ), $this->actor );
		$wpdb->update( $this->db->table( 'values' ), array( 'value' => '[reusable_value name="a"]' ), array( 'name' => 'a' ) );
		$this->store->recordOutsideChanges( $this->actor );
		$self = $this->entryId( 'a', 'value', 2 );
		$this->store->update( $this->formatted( 'a', 'plain again' ), $this->versionOf( 'a' ), $this->actor );

		// Act.
		$self_outcome   = $this->store->restoreVersion( 'a', $self, $this->versionOf( 'a' ), $this->actor );
		$closed_outcome = $this->store->restoreVersion( 'a', $through_others, $this->versionOf( 'a' ), $this->actor );

		// Assert.
		$this->assertSame( 'loop', $this->codeOf( $self_outcome, 'value' ) );
		$this->assertSame( array( 'a', 'a' ), $self_outcome->loop );
		$this->assertSame( 'loop', $this->codeOf( $closed_outcome, 'value' ) );
		$this->assertSame( array( 'a', 'b', 'c', 'a' ), $closed_outcome->loop );
		$this->assertSame( 'plain again', $this->store->find( 'a' )?->value );
	}

	/**
	 * When the entry belongs to another value or to no state, restoreVersion should refuse with nothing_to_restore.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_refuses_an_entry_that_is_not_a_state_of_the_value(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone' ), $this->actor );
		$this->store->create( $this->draft( 'fax' ), $this->actor );
		$type = $this->entryId( 'phone', 'type', 0 );
		$fax  = $this->entryId( 'fax', 'value', 0 );

		// Act.
		$other   = $this->store->restoreVersion( 'phone', $fax, $this->versionOf( 'phone' ), $this->actor );
		$partial = $this->store->restoreVersion( 'phone', $type, $this->versionOf( 'phone' ), $this->actor );
		$unknown = $this->store->restoreVersion( 'phone', 999999, $this->versionOf( 'phone' ), $this->actor );

		// Assert.
		foreach ( array( $other, $partial, $unknown ) as $outcome ) {
			$this->assertSame( 'nothing_to_restore', $this->codeOf( $outcome, 'form' ) );
		}
	}

	// endregion restoreVersion

	// region restoreChanges

	/**
	 * When the value is required and its type was changed directly, restoreChanges should list the type and limits that restoreVersion then writes.
	 *
	 * Method under test: {@see ValueStore::restoreChanges()}
	 */
	public function test_restore_changes_of_a_required_value_lists_what_restore_version_writes(): void {
		// Arrange.
		global $wpdb;
		$limits = Limits::fromArray( Type::ShortText, array() );
		$this->store->create( $this->draft( 'phone', '12' ), $this->actor );
		$first = $this->entryId( 'phone', 'value', 0 );
		$this->store->update( $this->draft( 'phone', '13' ), $this->versionOf( 'phone' ), $this->actor );
		$this->store->setRequired( array( 'phone' => new Registration( 'phone', Type::ShortText, '1', $limits, 'Phone', 'A phone number.' ) ) );
		$wpdb->update(
			$this->db->table( 'values' ),
			array(
				'type'   => 'whole-number',
				'limits' => '{}',
			),
			array( 'name' => 'phone' )
		);

		// Act.
		$listed = array_column( $this->store->restoreChanges( 'phone', $first ), 'field' );
		// The first try finds the direct change, which the form could not have known.
		$stale   = $this->store->restoreVersion( 'phone', $first, $this->versionOf( 'phone' ), $this->actor );
		$count   = count( $this->entriesOf( 'phone' ) );
		$outcome = $this->store->restoreVersion( 'phone', $first, (int) $stale->current?->version, $this->actor );
		$written = array_column( array_slice( $this->entriesOf( 'phone' ), $count ), 'field' );

		// Assert.
		$this->assertSame( array( 'type', 'limits', 'value' ), $listed );
		$this->assertTrue( $outcome->saved );
		$this->assertSame( $listed, $written );
	}

	/**
	 * When the value is required and was deleted, restoreChanges should list all five fields that restoreVersion then writes.
	 *
	 * Method under test: {@see ValueStore::restoreChanges()}
	 */
	public function test_restore_changes_of_a_deleted_required_value_lists_all_five_fields(): void {
		// Arrange.
		$limits = Limits::fromArray( Type::ShortText, array() );
		$this->store->create( $this->draft( 'phone', '12' ), $this->actor );
		$first = $this->entryId( 'phone', 'value', 0 );
		$this->store->delete( 'phone', $this->versionOf( 'phone' ), static fn(): array => array(), $this->actor );
		$this->store->setRequired( array( 'phone' => new Registration( 'phone', Type::ShortText, '1', $limits, 'Phone', 'A phone number.' ) ) );
		$count = count( $this->entriesOf( 'phone' ) );

		// Act.
		$listed  = array_column( $this->store->restoreChanges( 'phone', $first ), 'field' );
		$outcome = $this->store->restoreVersion( 'phone', $first, $this->history->latestId( ItemKey::value( 'phone' ) ), $this->actor );
		$written = array_column( array_slice( $this->entriesOf( 'phone' ), $count ), 'field' );

		// Assert.
		$this->assertSame( Fields::ALL, $listed );
		$this->assertTrue( $outcome->saved );
		$this->assertSame( $listed, $written );
	}

	// endregion restoreChanges

	// region failed reads

	/**
	 * When reading the values table fails, all and find should fail once for the request, log it once and not ask the database again.
	 *
	 * Method under test: {@see ValueStore::all()}, {@see ValueStore::find()}
	 */
	public function test_a_failed_read_is_remembered_for_the_request(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone' ), $this->actor );
		$this->store->forget();
		$reads  = 0;
		$table  = $this->db->table( 'values' );
		$refuse = static function ( mixed $query ) use ( &$reads, $table ): mixed {
			if ( is_string( $query ) && 1 === preg_match( '/^\s*SELECT .* FROM `' . preg_quote( $table, '/' ) . '`/s', $query ) ) {
				++$reads;
				return 'SELECT * FROM rv_no_such_table';
			}
			return $query;
		};
		add_filter( 'query', $refuse );

		// Act.
		$events = array();
		try {
			$results = $this->loggedEvents(
				fn(): array => array(
					$this->store->all(),
					$this->store->all(),
					$this->store->find( 'phone' ),
					$this->store->find( 'fax' ),
				),
				$events
			);
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Assert.
		$this->assertSame( array( array(), array(), null, null ), $results );
		$this->assertSame( 1, $reads );
		$this->assertCount( 1, $events );
		$this->assertSame( 'read_failed', $events[0]['event'] );
	}

	/**
	 * When a read failed earlier in the request, forget should let the next read ask the database again.
	 *
	 * Method under test: {@see ValueStore::forget()}
	 */
	public function test_forget_lets_the_next_read_try_again(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone' ), $this->actor );
		$this->store->forget();
		$table  = $this->db->table( 'values' );
		$refuse = static fn( mixed $query ): mixed => is_string( $query ) && str_contains( $query, '`' . $table . '`' ) && str_starts_with( ltrim( $query ), 'SELECT' ) ? 'SELECT * FROM rv_no_such_table' : $query;
		add_filter( 'query', $refuse );
		$events = array();
		try {
			$this->loggedEvents( fn(): array => $this->store->all(), $events );
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Act.
		$this->store->forget();
		$all = $this->store->all();

		// Assert.
		$this->assertSame( array( 'phone' ), array_map( 'strval', array_keys( $all ) ) );
	}

	// endregion failed reads

	// region atomicity

	/**
	 * When the history or the values table fails in the middle of a write, nothing should be left behind.
	 *
	 * Method under test: {@see ValueStore::create()}, {@see ValueStore::update()}, {@see ValueStore::delete()}, {@see ValueStore::restoreVersion()}, {@see ValueStore::register()}
	 *
	 * @param string $operation create, update, delete, restoreVersion or register.
	 * @param string $failing   history (fails only the value entry) or values (fails every write to the values table).
	 */
	#[DataProvider( 'failures' )]
	public function test_a_failed_write_leaves_nothing_behind( string $operation, string $failing ): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft( 'other' ), $this->actor );
		if ( ! in_array( $operation, array( 'create', 'register' ), true ) ) {
			$this->store->create( $this->draft( 'phone', 'one' ), $this->actor );
		}
		$earlier = 0;
		if ( 'restoreVersion' === $operation ) {
			$earlier = $this->entryId( 'phone', 'value', 0 );
			$this->store->update( $this->draft( 'phone', 'two' ), $this->versionOf( 'phone' ), $this->actor );
		}
		$version = in_array( $operation, array( 'create', 'register' ), true ) ? 0 : $this->versionOf( 'phone' );
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name', $this->db->table( 'values' ) ), ARRAY_A );
		$entries = $this->rowCount( 'history' );
		$this->createTriggers( $failing );

		// Act.
		try {
			$outcome = match ( $operation ) {
				'create'         => $this->store->create( $this->draft( 'phone', 'one' ), $this->actor ),
				'update'         => $this->store->update( $this->draft( 'phone', 'two', Type::ShortText, null, 'Changed' ), $version, $this->actor ),
				'restoreVersion' => $this->store->restoreVersion( 'phone', $earlier, $version, $this->actor ),
				'register'       => $this->store->register( new Registration( 'phone', Type::ShortText, '555', Limits::fromArray( Type::ShortText, array() ), 'Phone', 'A phone number.' ), $this->actor ),
				default          => $this->store->delete( 'phone', $version, static fn(): array => array(), $this->actor ),
			};
		} finally {
			$this->dropTriggers();
		}

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'not_saved', $this->codeOf( $outcome, 'form' ) );
		$this->assertSame( $entries, $this->rowCount( 'history' ) );
		$this->assertSame( $rows, $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name', $this->db->table( 'values' ) ), ARRAY_A ) );
	}

	/**
	 * When the values table fails after a direct change was recorded, recordOutsideChanges should leave no entry and no change to the row.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_a_failed_outside_change_record_leaves_nothing_behind(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft( 'phone', 'one' ), $this->actor );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s', $this->db->table( 'values' ), 'sneaky', 'phone' ) );
		$this->store->forget();
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name', $this->db->table( 'values' ) ), ARRAY_A );
		$entries = $this->rowCount( 'history' );
		$this->createTriggers( 'values' );

		// Act.
		try {
			$changes = $this->store->recordOutsideChanges( Actor::unknown( Route::Code ) );
		} finally {
			$this->dropTriggers();
		}

		// Assert.
		$this->assertSame( array(), $changes );
		$this->assertSame( $entries, $this->rowCount( 'history' ) );
		$this->assertSame( $rows, $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name', $this->db->table( 'values' ) ), ARRAY_A ) );
		$this->assertSame( array(), $this->history->page( new HistoryQuery( types: array( ChangeType::OutsideChange ) ), 10 ) );
	}

	/**
	 * When a value has been written by each kind of write, find should give a version that is its newest history entry's ID.
	 *
	 * Method under test: {@see ValueStore::find()}
	 */
	public function test_the_stored_version_is_the_newest_entry_id_after_every_kind_of_write(): void {
		// Arrange.
		$key      = ItemKey::value( 'phone' );
		$checks   = array();
		$remember = function ( string $step ) use ( &$checks, $key ): void {
			$this->store->forget();
			$checks[ $step ] = array( $this->store->find( 'phone' )?->version, $this->history->latestId( $key ) );
		};

		// Act.
		$this->store->create( $this->draft( 'phone', 'one' ), $this->actor );
		$remember( 'create' );
		$first = $this->entryId( 'phone', 'value', 0 );
		$this->store->update( $this->draft( 'phone', 'two', Type::ShortText, null, 'Changed' ), $this->versionOf( 'phone' ), $this->actor );
		$remember( 'update' );
		$this->store->restoreVersion( 'phone', $first, $this->versionOf( 'phone' ), $this->actor );
		$remember( 'restoreVersion' );
		$this->store->register( new Registration( 'phone', Type::ShortText, '555', Limits::fromArray( Type::ShortText, array() ), 'Phone changed again', 'A phone number.' ), $this->actor );
		$remember( 'register' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s', $this->db->table( 'values' ), 'sneaky', 'phone' ) );
		$this->store->recordOutsideChanges( Actor::unknown( Route::Code ) );
		$remember( 'outside change' );

		// Assert.
		foreach ( $checks as $step => $pair ) {
			$this->assertGreaterThan( 0, $pair[1], $step );
			$this->assertSame( $pair[1], $pair[0], "After {$step}, the version is not the newest entry's ID." );
		}
		$this->assertCount( 5, $checks );
	}

	/**
	 * When the tables are not ready, every write should be refused with not_saved and all() should be empty.
	 *
	 * Method under test: {@see ValueStore::all()}
	 */
	public function test_nothing_works_while_the_tables_are_missing(): void {
		// Arrange.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->db->table( 'items' ) ) );

		// Act.
		$store   = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );
		$outcome = $store->create( $this->draft(), $this->actor );

		// Assert.
		$this->assertSame( array(), $store->all() );
		$this->assertSame( 'not_saved', $this->codeOf( $outcome, 'form' ) );
	}

	/**
	 * When the history table is missing, update, delete and restoreVersion should be refused with not_saved and not throw.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_every_write_is_refused_while_the_history_table_is_missing(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft(), $this->actor );
		$entry   = $this->entryId( 'phone', 'value', 0 );
		$version = $this->versionOf( 'phone' );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->db->table( 'history' ) ) );
		$store = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );

		// Act.
		$outcomes = array(
			$store->update( $this->draft( 'phone', '600' ), $version, $this->actor ),
			$store->delete( 'phone', $version, static fn(): array => array(), $this->actor ),
			$store->restoreVersion( 'phone', $entry, $version, $this->actor ),
		);

		// Assert.
		foreach ( $outcomes as $outcome ) {
			$this->assertFalse( $outcome->saved );
			$this->assertSame( 'not_saved', $this->codeOf( $outcome, 'form' ) );
		}
	}

	/**
	 * When a history read fails while the tables look ready, restoreVersion should be refused with not_saved and not throw.
	 *
	 * Method under test: {@see ValueStore::restoreVersion()}
	 */
	public function test_restore_version_is_refused_when_the_history_cannot_be_read(): void {
		// Arrange.
		$this->store->create( $this->draft(), $this->actor );
		$entry   = $this->entryId( 'phone', 'value', 0 );
		$version = $this->versionOf( 'phone' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->db->table( 'history' ) ) ); // The store has already remembered that the tables are ready.

		// Act.
		$outcome = $this->store->restoreVersion( 'phone', $entry, $version, $this->actor );

		// Assert.
		$this->assertSame( 'not_saved', $this->codeOf( $outcome, 'form' ) );
	}

	// endregion atomicity

	// region all

	/**
	 * When values exist, all should give them keyed and sorted by name, and forget should drop the copy.
	 *
	 * Method under test: {@see ValueStore::all()}
	 */
	public function test_all_is_sorted_by_name_and_forget_drops_the_copy(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft( 'zeta' ), $this->actor );
		$this->store->create( $this->draft( 'alpha' ), $this->actor );

		// Act.
		$first = $this->store->all();
		$wpdb->update( $this->db->table( 'values' ), array( 'label' => 'Direct' ), array( 'name' => 'alpha' ) );
		$cached = $this->store->all();
		$this->store->forget();
		$fresh = $this->store->all();

		// Assert.
		$this->assertSame( array( 'alpha', 'zeta' ), array_keys( $first ) );
		$this->assertSame( 'Phone', $cached['alpha']->label );
		$this->assertSame( 'Direct', $fresh['alpha']->label );
	}

	// endregion all

	// region convertAll

	/**
	 * When a conversion changes fields, convertAll should write Upgrade entries and leave nothing for the outside check.
	 *
	 * Method under test: {@see ValueStore::convertAll()}
	 */
	public function test_convert_all_writes_upgrade_entries(): void {
		// Arrange.
		$this->store->create( $this->draft( 'phone' ), $this->actor );
		$this->store->create( $this->draft( 'fax' ), $this->actor );
		$before = $this->rowCount( 'history' );

		// Act.
		$this->store->convertAll(
			static fn( StoredValue $value ): array => array( 'label' => 'New ' . $value->label ),
			Actor::system( Route::Code )
		);
		$found = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$this->assertSame( $before + 2, $this->rowCount( 'history' ) );
		$this->assertSame( array(), $found );
		$this->assertSame( 'New Phone', $this->store->find( 'fax' )?->label );
		$last = $this->entriesOf( 'fax' )[5];
		$this->assertSame( array( ChangeType::Upgrade, 'label', 'Phone', 'New Phone' ), array( $last->type, $last->field, $last->oldValue, $last->newValue ) );
		$this->assertSame( $last->id, $this->versionOf( 'fax' ) );
	}

	// endregion convertAll

	// region recordOutsideChanges

	/**
	 * When the write fails, recordOutsideChanges should give an empty list, and when it works, the changes it recorded.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_record_outside_changes_returns_what_it_recorded(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft(), $this->actor );
		$wpdb->update( $this->db->table( 'values' ), array( 'label' => 'Direct' ), array( 'name' => 'phone' ) );
		$this->createTriggers( 'every-history' );

		// Act.
		try {
			$failed = $this->store->recordOutsideChanges( $this->actor );
		} finally {
			$this->dropTriggers();
		}
		$recorded = $this->store->recordOutsideChanges( $this->actor );

		// Assert.
		$this->assertSame( array(), $failed );
		$this->assertCount( 1, $recorded );
		$this->assertSame( array( 'label', 'Phone', 'Direct', ChangeType::OutsideChange ), array( $recorded[0]->field, $recorded[0]->old, $recorded[0]->new, $recorded[0]->type ) );
	}

	/**
	 * When a row has the right fields but an old version, the next save should not be refused.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_a_wrong_version_column_does_not_block_a_save(): void {
		// Arrange.
		global $wpdb;
		$this->store->create( $this->draft(), $this->actor );
		$latest = $this->history->latestId( ItemKey::value( 'phone' ) );
		$wpdb->update( $this->db->table( 'values' ), array( 'version' => 1 ), array( 'name' => 'phone' ) );

		// Act.
		$found   = $this->store->recordOutsideChanges( $this->actor );
		$fixed   = $this->versionOf( 'phone' );
		$outcome = $this->store->update( $this->draft( 'phone', '600' ), $latest, $this->actor );

		// Assert.
		$this->assertSame( array(), $found );
		$this->assertSame( $latest, $fixed );
		$this->assertTrue( $outcome->saved );
		$this->assertCount( 6, $this->entriesOf( 'phone' ) );
	}

	// endregion recordOutsideChanges

	/**
	 * Gives drafts that each have one bad field.
	 *
	 * @return array<string,array{Draft,string,string}>
	 */
	public static function invalidDrafts(): array {
		$whole = Limits::fromArray( Type::WholeNumber, array( 'max' => 10 ) );
		return array(
			'name with a space'                => array( new Draft( 'Bad Name', Type::ShortText, 'x', Limits::fromArray( Type::ShortText, array() ), 'L', 'D' ), 'name', 'name_invalid' ),
			'name too long'                    => array( new Draft( str_repeat( 'a', 65 ), Type::ShortText, 'x', Limits::fromArray( Type::ShortText, array() ), 'L', 'D' ), 'name', 'name_invalid' ),
			'blank label'                      => array( new Draft( 'a', Type::ShortText, 'x', Limits::fromArray( Type::ShortText, array() ), "  \u{a0} ", 'D' ), 'label', 'label_blank' ),
			'long label'                       => array( new Draft( 'a', Type::ShortText, 'x', Limits::fromArray( Type::ShortText, array() ), str_repeat( 'l', 201 ), 'D' ), 'label', 'label_too_long' ),
			'blank description'                => array( new Draft( 'a', Type::ShortText, 'x', Limits::fromArray( Type::ShortText, array() ), 'L', '' ), 'description', 'description_blank' ),
			'long description'                 => array( new Draft( 'a', Type::ShortText, 'x', Limits::fromArray( Type::ShortText, array() ), 'L', str_repeat( 'd', 1001 ) ), 'description', 'description_too_long' ),
			'limits of another type'           => array( new Draft( 'a', Type::WholeNumber, '5', Limits::fromArray( Type::ShortText, array() ), 'L', 'D' ), 'limits', 'limits_invalid' ),
			'blank value'                      => array( new Draft( 'a', Type::ShortText, '  ', Limits::fromArray( Type::ShortText, array() ), 'L', 'D' ), 'value', 'blank' ),
			'value outside limits'             => array( new Draft( 'a', Type::WholeNumber, '11', $whole, 'L', 'D' ), 'value', 'number_max' ),
			'text that is not a number'        => array( new Draft( 'a', Type::WholeNumber, 'abc', $whole, 'L', 'D' ), 'value', 'number_max' ),
			'range in the wrong order'         => array( new Draft( 'a', Type::NumberRange, array( '9', '3' ), Limits::fromArray( Type::NumberRange, array() ), 'L', 'D' ), 'value', 'range_order' ),
			'formatted text with removed tags' => array( new Draft( 'a', Type::FormattedText, '<div>x</div>', Limits::fromArray( Type::FormattedText, array() ), 'L', 'D' ), 'value', 'html_removed' ),
		);
	}

	/**
	 * Gives each operation with each way the database can fail.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function failures(): array {
		$out = array();
		foreach ( array( 'create', 'update', 'delete', 'restoreVersion', 'register' ) as $operation ) {
			foreach ( array( 'history', 'values' ) as $failing ) {
				$out[ "$operation with $failing failing" ] = array( $operation, $failing );
			}
		}
		return $out;
	}

	/**
	 * Builds a draft. A range takes its two texts as an array.
	 *
	 * @param string              $name        The name.
	 * @param string|list<string> $value The value as typed.
	 * @param Type                $type        The type.
	 * @param Limits|null         $limits      The limits; none means the type's defaults.
	 * @param string              $label       The label.
	 * @param string              $description The description.
	 */
	private function draft( string $name = 'phone', string|array $value = '555', Type $type = Type::ShortText, ?Limits $limits = null, string $label = 'Phone', string $description = 'A phone number.' ): Draft {
		return new Draft( $name, $type, $value, $limits ?? Limits::fromArray( $type, array() ), $label, $description );
	}

	/**
	 * Builds a draft of formatted text, which may contain shortcodes.
	 *
	 * @param string $name  The name.
	 * @param string $value The text.
	 */
	private function formatted( string $name, string $value ): Draft {
		return $this->draft( $name, $value, Type::FormattedText );
	}

	/**
	 * Gives the code of a refusal, whether it is a plain code or a validation.
	 *
	 * @param Outcome $outcome The outcome.
	 * @param string  $key     The error key.
	 */
	private function codeOf( Outcome $outcome, string $key ): ?string {
		$error = $outcome->errors[ $key ] ?? null;
		return $error instanceof Validation ? $error->error : $error;
	}

	/**
	 * Gives the stored version of a value, or 0.
	 *
	 * @param string $name The value.
	 */
	private function versionOf( string $name ): int {
		return $this->store->find( $name )->version ?? 0;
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

	/**
	 * Gives the ID of the nth entry of a field of a value, counting from the oldest.
	 *
	 * @param string $name  The value.
	 * @param string $field The field.
	 * @param int    $nth   Which one, from 0.
	 */
	private function entryId( string $name, string $field, int $nth ): int {
		$ids = array();
		foreach ( $this->entriesOf( $name ) as $entry ) {
			if ( $field === $entry->field ) {
				$ids[] = $entry->id;
			}
		}
		return $ids[ $nth ];
	}

	/**
	 * Counts the rows of one of the plugin's tables.
	 *
	 * @param string $which values or history.
	 */
	private function rowCount( string $which ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->db->table( $which ) ) );
	}

	/**
	 * Makes the database fail.
	 *
	 * @param string $failing `history` fails an insert of a value entry, `every-history` fails every insert into the history, and `values` fails every write to the values table.
	 */
	private function createTriggers( string $failing ): void {
		global $wpdb;
		$fail = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Failing on purpose'";
		if ( 'values' === $failing ) {
			foreach ( array( 'INSERT', 'UPDATE', 'DELETE' ) as $event ) {
				$wpdb->query( $wpdb->prepare( "CREATE TRIGGER %i BEFORE {$event} ON %i FOR EACH ROW {$fail}", 'rv_fail_values_' . strtolower( $event ), $this->db->table( 'values' ) ) );
			}
			return;
		}
		$body = 'history' === $failing ? "BEGIN IF NEW.field = 'value' THEN {$fail}; END IF; END" : $fail;
		$wpdb->query( $wpdb->prepare( "CREATE TRIGGER %i BEFORE INSERT ON %i FOR EACH ROW {$body}", 'rv_fail_history', $this->db->table( 'history' ) ) );
	}

	/**
	 * Removes the triggers that make the database fail.
	 */
	private function dropTriggers(): void {
		global $wpdb;
		foreach ( array( 'rv_fail_history', 'rv_fail_values_insert', 'rv_fail_values_update', 'rv_fail_values_delete' ) as $trigger ) {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER IF EXISTS %i', $trigger ) );
		}
	}
}

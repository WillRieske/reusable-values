<?php
/**
 * Tests for the permanent history.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Store;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Change;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\RestoreGroup;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Checks what is written, what is read back, and that it is announced only after it is saved.
 */
final class HistoryTest extends IntegrationTestCase {

	/**
	 * The database.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * The change log the history reports to.
	 *
	 * @var ChangeLog
	 */
	private ChangeLog $log;

	/**
	 * The history under test.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * Builds the objects and makes sure the tables exist.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$this->db      = new Db( $wpdb );
		$this->log     = new ChangeLog();
		$this->history = new History( $this->db, $this->log );
	}

	// region append

	/**
	 * When fields change, append should write one entry per field with the user, route, reason and a UTC time.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_append_writes_one_entry_per_field(): void {
		// Arrange.
		$key   = ItemKey::value( 'phone' );
		$actor = new Actor( 7, 'Pat Example', Route::Admin );
		$now   = time();

		// Act. The site is set far from UTC, so local time used by mistake would show.
		$zone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/New_York' );
		try {
			$changes = $this->save(
				$key,
				array(
					'type'  => array( null, 'text' ),
					'value' => array( null, '555' ),
				),
				ChangeType::Create,
				$actor,
				'first save'
			);
		} finally {
			update_option( 'timezone_string', $zone );
		}
		$entries = $this->history->page( new HistoryQuery(), 10 );

		// Assert.
		$this->assertCount( 2, $changes );
		$this->assertCount( 2, $entries );
		$this->assertSame( 'value', $entries[0]->field, 'The newest entry is the last field written.' );
		$this->assertSame( 'type', $entries[1]->field );
		$entry = $entries[0];
		$this->assertSame( array( 'value', 'phone', null, '555' ), array( $entry->source, $entry->item, $entry->oldValue, $entry->newValue ) );
		$this->assertSame( ChangeType::Create, $entry->type );
		$this->assertSame( 7, $entry->userId );
		$this->assertSame( 'Pat Example', $entry->userName );
		$this->assertSame( Route::Admin, $entry->route );
		$this->assertSame( 'first save', $entry->reason );
		$this->assertNull( $entry->restoreId );
		$this->assertEqualsWithDelta( $now, strtotime( $entry->createdAt . ' UTC' ), 5 );
		$this->assertSame( $entries[0]->id, $changes[1]->id );
		$this->assertSame( array( 'value', 'phone' ), array( $changes[1]->item->source, $changes[1]->item->item ) );
	}

	/**
	 * When a value goes from none to blank and back, append should keep none and blank apart.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_none_and_blank_stay_different(): void {
		// Arrange.
		$key   = ItemKey::value( 'phone' );
		$actor = Actor::system( Route::Code );

		// Act.
		$this->save( $key, array( 'value' => array( null, '' ) ), ChangeType::Create, $actor );
		$this->save( $key, array( 'value' => array( '', null ) ), ChangeType::Delete, $actor );
		$entries = $this->history->page( new HistoryQuery(), 10 );

		// Assert.
		$this->assertNull( $entries[0]->newValue );
		$this->assertSame( '', $entries[0]->oldValue );
		$this->assertNull( $entries[1]->oldValue );
		$this->assertSame( '', $entries[1]->newValue );
	}

	/**
	 * When the actor is the system or unknown, append should store 0 or none as the user.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_system_and_unknown_users_are_kept_apart(): void {
		// Arrange.
		$key = ItemKey::value( 'phone' );

		// Act.
		$this->save( $key, array( 'value' => array( null, '1' ) ), ChangeType::Register, Actor::system( Route::Code ) );
		$this->save( $key, array( 'value' => array( '1', '2' ) ), ChangeType::OutsideChange, Actor::unknown( Route::Code ) );
		$entries = $this->history->page( new HistoryQuery(), 10 );

		// Assert.
		$this->assertNull( $entries[0]->userId );
		$this->assertSame( '', $entries[0]->userName );
		$this->assertSame( 0, $entries[1]->userId );
		$this->assertSame( 'System', $entries[1]->userName );
	}

	/**
	 * When entries are written in one RestoreGroup, append should give them all the ID of the first entry and the file name.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_a_restore_group_shares_the_first_entry_id(): void {
		// Arrange.
		$group = new RestoreGroup( 'backup.json' );
		$actor = Actor::system( Route::Cli );

		// Act.
		$this->save(
			ItemKey::value( 'a' ),
			array(
				'type'  => array( null, 'text' ),
				'value' => array( null, '1' ),
			),
			ChangeType::RestoreBackup,
			$actor,
			'',
			$group
		);
		$this->save( ItemKey::value( 'b' ), array( 'value' => array( null, '2' ) ), ChangeType::RestoreBackup, $actor, '', $group );
		$this->save( ItemKey::value( 'c' ), array( 'value' => array( null, '3' ) ), ChangeType::Create, $actor );
		$grouped = $this->history->page( new HistoryQuery( restoreId: $group->number ), 10 );
		$all     = $this->history->page( new HistoryQuery(), 10 );

		// Assert.
		$this->assertNotNull( $group->number );
		$this->assertCount( 3, $grouped );
		$this->assertSame( $group->number, $all[3]->id, 'The number is the ID of the first entry.' );
		foreach ( $grouped as $entry ) {
			$this->assertSame( $group->number, $entry->restoreId );
			$this->assertSame( 'backup.json', $entry->restoreFile );
		}
		$this->assertNull( $all[0]->restoreId );
		$this->assertNull( $all[0]->restoreFile );
	}

	/**
	 * When append is called outside a locked transaction, it should throw a LogicException and write nothing.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_append_outside_a_lock_is_refused(): void {
		// Arrange.
		$key = ItemKey::value( 'phone' );

		// Act.
		try {
			$this->history->append( $key, array( 'value' => array( null, '555' ) ), ChangeType::Create, Actor::system( Route::Code ) );
			$thrown = null;
		} catch ( \LogicException $e ) {
			$thrown = $e;
		}

		// Assert.
		$this->assertInstanceOf( \LogicException::class, $thrown );
		$this->assertSame( array(), $this->history->page( new HistoryQuery(), 10 ) );
	}

	/**
	 * When the display-only Unknown change type is given, append should throw a LogicException and write nothing.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_append_refuses_the_unknown_change_type(): void {
		// Arrange.
		$key   = ItemKey::value( 'phone' );
		$actor = Actor::system( Route::Code );

		// Act.
		$thrown = null;
		try {
			$this->db->locked(
				array( $key ),
				fn(): array => $this->history->append( $key, array( 'value' => array( null, '555' ) ), ChangeType::Unknown, $actor )
			);
		} catch ( \LogicException $e ) {
			$thrown = $e;
		}

		// Assert.
		$this->assertInstanceOf( \LogicException::class, $thrown );
		$this->assertSame( array(), $this->history->page( new HistoryQuery(), 10 ) );
	}

	/**
	 * When an actor's route is the display-only Unknown route, append should throw a LogicException and write nothing.
	 *
	 * Method under test: {@see History::append()}
	 */
	public function test_append_refuses_the_unknown_route(): void {
		// Arrange.
		$key   = ItemKey::value( 'phone' );
		$actor = Actor::system( Route::Unknown );

		// Act.
		$thrown = null;
		try {
			$this->db->locked(
				array( $key ),
				fn(): array => $this->history->append( $key, array( 'value' => array( null, '555' ) ), ChangeType::Create, $actor )
			);
		} catch ( \LogicException $e ) {
			$thrown = $e;
		}

		// Assert.
		$this->assertInstanceOf( \LogicException::class, $thrown );
		$this->assertSame( array(), $this->history->page( new HistoryQuery(), 10 ) );
	}

	// endregion append

	// region unknown codes

	/**
	 * When a stored row has a change type and a route that this version does not know, the reads should give it as Unknown and not throw.
	 *
	 * Method under test: {@see History::page()}, {@see History::entry()}, {@see History::latestEntryOf()}
	 */
	public function test_a_row_with_unknown_codes_is_read_as_unknown(): void {
		// Arrange.
		global $wpdb;
		$wpdb->insert(
			$this->db->table( 'history' ),
			array(
				'source'      => 'value',
				'item'        => 'phone',
				'field'       => 'value',
				'old_value'   => null,
				'new_value'   => '555',
				'change_type' => 'FromANewerVersion',
				'user_id'     => 3,
				'user_name'   => 'Pat Example',
				'created_at'  => '2026-06-01 12:00:00',
				'reason'      => '',
				'route'       => 'telepathy',
			)
		);
		$id = (int) $wpdb->insert_id;

		// Act.
		$page   = $this->history->page( new HistoryQuery(), 10 );
		$entry  = $this->history->entry( $id );
		$latest = $this->history->latestEntryOf( array( ItemKey::value( 'phone' ) ) );

		// Assert.
		$this->assertCount( 1, $page );
		$this->assertSame( ChangeType::Unknown, $page[0]->type );
		$this->assertSame( Route::Unknown, $page[0]->route );
		$this->assertSame( '555', $page[0]->newValue );
		$this->assertSame( ChangeType::Unknown, $entry?->type );
		$this->assertSame( Route::Unknown, $latest['value:phone']->route );
	}

	// endregion unknown codes

	// region latest, stateAt, latestId

	/**
	 * When an item has several entries per field, latest should give each field's newest new value, and stateAt the state after an entry.
	 *
	 * Method under test: {@see History::latest()}
	 */
	public function test_latest_and_state_at(): void {
		// Arrange.
		$key   = ItemKey::value( 'phone' );
		$actor = Actor::system( Route::Code );
		$first = $this->save(
			$key,
			array(
				'type'  => array( null, 'text' ),
				'value' => array( null, 'one' ),
			),
			ChangeType::Create,
			$actor
		);
		$this->save( $key, array( 'value' => array( 'one', 'two' ) ), ChangeType::Edit, $actor );
		$third = $this->save( $key, array( 'value' => array( 'two', null ) ), ChangeType::Edit, $actor );

		// Act.
		$latest   = $this->history->latest( $key );
		$at_first = $this->history->stateAt( $key, $first[1]->id );
		$at_last  = $this->history->stateAt( $key, $third[0]->id );

		// Assert.
		$this->assertSame(
			array(
				'type'  => 'text',
				'value' => null,
			),
			$latest
		);
		$this->assertSame(
			array(
				'type'  => 'text',
				'value' => 'one',
			),
			$at_first
		);
		$this->assertSame( $latest, $at_last );
		$this->assertSame( $third[0]->id, $this->history->latestId( $key ) );
	}

	/**
	 * When an item has no history, latest and stateAt should be empty and latestId should be 0.
	 *
	 * Method under test: {@see History::latest()}
	 */
	public function test_an_item_without_history_is_empty(): void {
		// Arrange.
		$key = ItemKey::value( 'nothing' );

		// Act & Assert.
		$this->assertSame( array(), $this->history->latest( $key ) );
		$this->assertSame( array(), $this->history->stateAt( $key, 1000 ) );
		$this->assertSame( 0, $this->history->latestId( $key ) );
	}

	/**
	 * When entries exist for two sources, latestIdOfSource should give the newest ID of one source, or 0.
	 *
	 * Method under test: {@see History::latestIdOfSource()}
	 */
	public function test_latest_id_of_a_source(): void {
		// Arrange.
		$actor   = Actor::system( Route::Code );
		$value   = $this->save( ItemKey::value( 'a' ), array( 'value' => array( null, '1' ) ), ChangeType::Create, $actor );
		$product = $this->save( new ItemKey( 'product', '5' ), array( 'regular_price' => array( null, '9' ) ), ChangeType::WooCommerce, $actor );

		// Act & Assert.
		$this->assertSame( $value[0]->id, $this->history->latestIdOfSource( 'value' ) );
		$this->assertSame( $product[0]->id, $this->history->latestIdOfSource( 'product' ) );
		$this->assertSame( 0, $this->history->latestIdOfSource( 'coupon' ) );
	}

	// endregion latest, stateAt, latestId

	// region latestOf

	/**
	 * When 300 items are asked for, latestOf should give each item's state in a constant number of queries.
	 *
	 * Method under test: {@see History::latestOf()}
	 */
	public function test_latest_of_many_items_uses_few_queries(): void {
		// Arrange.
		global $wpdb;
		$keys   = array();
		$actor  = Actor::system( Route::Code );
		$keys[] = new ItemKey( 'value', 'missing' );
		$this->db->locked(
			array( ItemKey::allValues() ),
			function () use ( &$keys, $actor ): bool {
				for ( $i = 0; $i < 299; $i++ ) {
					$key    = ItemKey::value( 'v' . $i );
					$keys[] = $key;
					$this->history->append( $key, array( 'value' => array( null, 'x' . $i ) ), ChangeType::Create, $actor );
				}
				$this->history->append( $keys[5], array( 'value' => array( 'x4', 'newer' ) ), ChangeType::Edit, $actor );
				return true;
			}
		);
		$before = $wpdb->num_queries;

		// Act.
		$states  = $this->history->latestOf( $keys );
		$queries = $wpdb->num_queries - $before;

		// Assert.
		$this->assertCount( 300, $states );
		$this->assertSame( array(), $states['value:missing'] );
		$this->assertSame( array( 'value' => 'x0' ), $states['value:v0'] );
		$this->assertSame( array( 'value' => 'newer' ), $states['value:v4'] );
		$this->assertLessThanOrEqual( 2, $queries );
	}

	// endregion latestOf

	// region latestEntryOf

	/**
	 * When items have several entries, latestEntryOf should give each item's newest entry in one query, and nothing for an item without history.
	 *
	 * Method under test: {@see History::latestEntryOf()}
	 */
	public function test_latest_entry_of_gives_each_items_newest_entry(): void {
		// Arrange.
		global $wpdb;
		$one = ItemKey::value( 'one' );
		$two = ItemKey::value( 'two' );
		$this->save( $one, array( 'value' => array( null, '1' ) ), ChangeType::Create, new Actor( 3, 'Pat Example', Route::Admin ) );
		$this->save( $two, array( 'value' => array( null, '2' ) ), ChangeType::Create, Actor::system( Route::Code ) );
		$newest = $this->save( $one, array( 'value' => array( '1', '11' ) ), ChangeType::Edit, new Actor( 4, 'Sam Example', Route::Admin ) );
		$before = $wpdb->num_queries;

		// Act.
		$entries = $this->history->latestEntryOf( array( $one, $two, ItemKey::value( 'missing' ) ) );
		$queries = $wpdb->num_queries - $before;

		// Assert.
		$this->assertSame( array( 'value:one', 'value:two' ), array_keys( $entries ) );
		$this->assertSame( $newest[0]->id, $entries['value:one']->id );
		$this->assertSame( 'Sam Example', $entries['value:one']->userName );
		$this->assertSame( 'System', $entries['value:two']->userName );
		$this->assertLessThanOrEqual( 1, $queries );
	}

	/**
	 * When no item is given, latestEntryOf should give an empty list without a query.
	 *
	 * Method under test: {@see History::latestEntryOf()}
	 */
	public function test_latest_entry_of_nothing_is_empty(): void {
		// Arrange & Act & Assert.
		$this->assertSame( array(), $this->history->latestEntryOf( array() ) );
	}

	// endregion latestEntryOf

	// region lastType

	/**
	 * When a value is live, deleted or unknown, lastType should give its type, its type before deletion, or null.
	 *
	 * Method under test: {@see History::lastType()}
	 */
	public function test_last_type(): void {
		// Arrange.
		$actor = Actor::system( Route::Code );
		$live  = ItemKey::value( 'live' );
		$gone  = ItemKey::value( 'gone' );
		$this->save( $live, array( 'type' => array( null, 'text' ) ), ChangeType::Create, $actor );
		$this->save( $live, array( 'type' => array( 'text', 'whole-number' ) ), ChangeType::Edit, $actor );
		$this->save( $gone, array( 'type' => array( null, 'price' ) ), ChangeType::Create, $actor );
		$this->save( $gone, array( 'type' => array( 'price', null ) ), ChangeType::Delete, $actor );

		// Act & Assert.
		$this->assertSame( 'whole-number', $this->history->lastType( $live ) );
		$this->assertSame( 'price', $this->history->lastType( $gone ) );
		$this->assertNull( $this->history->lastType( ItemKey::value( 'unknown' ) ) );
	}

	// endregion lastType

	// region lastTypes

	/**
	 * When values are live, deleted or of another source, lastTypes should give each value's last type, and nothing for a product.
	 *
	 * Method under test: {@see History::lastTypes()}
	 */
	public function test_last_types(): void {
		// Arrange.
		$actor = Actor::system( Route::Code );
		$live  = ItemKey::value( 'live' );
		$gone  = ItemKey::value( 'gone' );
		$this->save( $live, array( 'type' => array( null, 'text' ) ), ChangeType::Create, $actor );
		$this->save( $live, array( 'type' => array( 'text', 'whole-number' ) ), ChangeType::Edit, $actor );
		$this->save( $gone, array( 'type' => array( null, 'price' ) ), ChangeType::Create, $actor );
		$this->save( $gone, array( 'type' => array( 'price', null ) ), ChangeType::Delete, $actor );
		$this->save( new ItemKey( 'product', 'live' ), array( 'type' => array( null, 'simple' ) ), ChangeType::Create, $actor );

		// Act.
		$types = $this->history->lastTypes();

		// Assert.
		$this->assertSame(
			array(
				'live' => 'whole-number',
				'gone' => 'price',
			),
			$types
		);
	}

	// endregion lastTypes

	// region existingValueNames

	/**
	 * When values were created and one was deleted, existingValueNames should list only the ones that still exist.
	 *
	 * Method under test: {@see History::existingValueNames()}
	 */
	public function test_existing_value_names(): void {
		// Arrange.
		$actor = Actor::system( Route::Code );
		$this->save( ItemKey::value( 'b' ), array( 'type' => array( null, 'text' ) ), ChangeType::Create, $actor );
		$this->save( ItemKey::value( 'a' ), array( 'type' => array( null, 'text' ) ), ChangeType::Create, $actor );
		$this->save( ItemKey::value( 'gone' ), array( 'type' => array( null, 'text' ) ), ChangeType::Create, $actor );
		$this->save( ItemKey::value( 'gone' ), array( 'type' => array( 'text', null ) ), ChangeType::Delete, $actor );
		$this->save( new ItemKey( 'product', '9' ), array( 'type' => array( null, 'x' ) ), ChangeType::WooCommerce, $actor );

		// Act & Assert.
		$this->assertSame( array( 'a', 'b' ), $this->history->existingValueNames() );
	}

	// endregion existingValueNames

	// region entry and page

	/**
	 * When an entry ID is given, entry should give that entry, or null for an unknown ID.
	 *
	 * Method under test: {@see History::entry()}
	 */
	public function test_entry_by_id(): void {
		// Arrange.
		$changes = $this->save( ItemKey::value( 'a' ), array( 'value' => array( null, '1' ) ), ChangeType::Create, Actor::system( Route::Code ) );

		// Act.
		$found   = $this->history->entry( $changes[0]->id );
		$missing = $this->history->entry( $changes[0]->id + 1000 );

		// Assert.
		$this->assertNotNull( $found );
		$this->assertSame( '1', $found->newValue );
		$this->assertNull( $missing );
	}

	/**
	 * When a filter is set, page should give only the entries that match it, newest first.
	 *
	 * Method under test: {@see History::page()}
	 *
	 * @param array<string, mixed> $filter   The HistoryQuery arguments.
	 * @param list<string>         $expected The entries expected, as "source:item", newest first.
	 */
	#[DataProvider( 'provide_filters' )]
	public function test_page_filters( array $filter, array $expected ): void {
		// Arrange.
		$this->seed_four_entries();

		// Act.
		$entries = $this->history->page( new HistoryQuery( ...$filter ), 10 );

		// Assert.
		$this->assertSame( $expected, array_map( static fn( $entry ): string => $entry->source . ':' . $entry->item, $entries ) );
	}

	/**
	 * Gives the filters and the entries each one should find in the four seeded entries.
	 *
	 * The entries, oldest first: value:a (Create, user 1, January), product:7 (WooCommerce, user 2, February),
	 * value:b (Edit, user 1, March), coupon:9 (WooCommerceCatchUp, unknown user, April).
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
	 */
	public static function provide_filters(): array {
		return array(
			'no filter'       => array( array(), array( 'coupon:9', 'value:b', 'product:7', 'value:a' ) ),
			'one source'      => array( array( 'sources' => array( 'value' ) ), array( 'value:b', 'value:a' ) ),
			'two sources'     => array( array( 'sources' => array( 'product', 'coupon' ) ), array( 'coupon:9', 'product:7' ) ),
			'one item'        => array( array( 'item' => 'b' ), array( 'value:b' ) ),
			'one type'        => array( array( 'types' => array( ChangeType::Edit ) ), array( 'value:b' ) ),
			'two types'       => array( array( 'types' => array( ChangeType::Create, ChangeType::WooCommerce ) ), array( 'product:7', 'value:a' ) ),
			'one user'        => array( array( 'userId' => 1 ), array( 'value:b', 'value:a' ) ),
			'the system user' => array( array( 'userId' => 0 ), array() ),
			'from a date'     => array( array( 'fromUtc' => '2026-02-15 00:00:00' ), array( 'coupon:9', 'value:b' ) ),
			'up to a date'    => array( array( 'toUtc' => '2026-02-15 00:00:00' ), array( 'product:7', 'value:a' ) ),
			'between dates'   => array(
				array(
					'fromUtc' => '2026-02-01 00:00:00',
					'toUtc'   => '2026-03-15 00:00:00',
				),
				array( 'value:b', 'product:7' ),
			),
			'source and user' => array(
				array(
					'sources' => array( 'value' ),
					'userId'  => 2,
				),
				array(),
			),
			'a restore ID'    => array( array( 'restoreId' => 999999 ), array() ),
		);
	}

	/**
	 * When more entries exist than the limit, page should give them in pages by ID, with no gaps or repeats.
	 *
	 * Method under test: {@see History::page()}
	 */
	public function test_page_pages_by_id(): void {
		// Arrange.
		$this->seed_four_entries();

		// Act.
		$first  = $this->history->page( new HistoryQuery(), 3 );
		$second = $this->history->page( new HistoryQuery(), 3, $first[2]->id );

		// Assert.
		$this->assertCount( 3, $first );
		$this->assertCount( 1, $second );
		$this->assertSame( 'a', $second[0]->item );
		$this->assertLessThan( $first[2]->id, $second[0]->id );
	}

	// endregion entry and page

	// region announce

	/**
	 * When changes are saved, they should be announced once, after the save, with their details.
	 *
	 * Method under test: {@see ChangeLog::announce()}
	 */
	public function test_saved_changes_are_announced_once(): void {
		// Arrange.
		$heard = array();
		$hook  = static function ( array $changes ) use ( &$heard ): void {
			$heard[] = $changes;
		};
		add_action( 'reusable_values_changed', $hook );

		// Act.
		try {
			$this->save( ItemKey::value( 'a' ), array( 'value' => array( 'old', 'new' ) ), ChangeType::Edit, Actor::system( Route::Code ) );
			$before = $heard;
			$this->log->announce();
			$this->log->announce();
		} finally {
			remove_action( 'reusable_values_changed', $hook );
		}

		// Assert.
		$this->assertSame( array(), $before, 'Nothing is announced before the end of the request.' );
		$this->assertSame(
			array(
				array(
					array(
						'source'      => 'value',
						'item'        => 'a',
						'field'       => 'value',
						'old'         => 'old',
						'new'         => 'new',
						'change_type' => 'Edit',
					),
				),
			),
			$heard
		);
	}

	/**
	 * When the transaction fails, nothing should be announced.
	 *
	 * Method under test: {@see ChangeLog::announce()}
	 */
	public function test_a_failed_save_announces_nothing(): void {
		// Arrange.
		$heard = 0;
		$hook  = static function () use ( &$heard ): void {
			++$heard;
		};
		add_action( 'reusable_values_changed', $hook );

		// Act.
		try {
			$this->db->locked(
				array( ItemKey::value( 'a' ) ),
				function (): bool {
					$this->history->append( ItemKey::value( 'a' ), array( 'value' => array( null, '1' ) ), ChangeType::Create, Actor::system( Route::Code ) );
					throw new \ReusableValues\Store\DbError( 'No.' );
				}
			);
			$this->log->announce();
		} finally {
			remove_action( 'reusable_values_changed', $hook );
		}

		// Assert.
		$this->assertSame( 0, $heard );
	}

	// endregion announce

	// region Actor

	/**
	 * When a person is logged in, current should give their ID and display name, and when nobody is, the system.
	 *
	 * Method under test: {@see Actor::current()}
	 */
	public function test_the_current_actor(): void {
		// Arrange.
		$id   = $this->asManager();
		$name = wp_get_current_user()->display_name;

		// Act.
		$person = Actor::current( Route::Admin );
		$this->asVisitor();
		$nobody = Actor::current( Route::Rest );

		// Assert.
		$this->assertSame( array( $id, $name, Route::Admin ), array( $person->userId, $person->userName, $person->route ) );
		$this->assertSame( array( 0, 'System', Route::Rest ), array( $nobody->userId, $nobody->userName, $nobody->route ) );
	}

	// endregion Actor

	/**
	 * Saves changes inside a locked transaction, as the real code does.
	 *
	 * @param ItemKey                                   $key     The item.
	 * @param array<string, array{0:?string,1:?string}> $changed The changed fields.
	 * @param ChangeType                                $type    The change type.
	 * @param Actor                                     $actor   Who made it.
	 * @param string                                    $reason  The reason.
	 * @param RestoreGroup|null                         $group   The restore group, if any.
	 * @return list<Change>
	 */
	private function save( ItemKey $key, array $changed, ChangeType $type, Actor $actor, string $reason = '', ?RestoreGroup $group = null ): array {
		$changes = $this->db->locked(
			array( $key ),
			fn(): array => $this->history->append( $key, $changed, $type, $actor, $reason, $group )
		);
		$this->assertIsArray( $changes );

		return $changes;
	}

	/**
	 * Writes four entries and dates them: January to April 2026.
	 */
	private function seed_four_entries(): void {
		global $wpdb;
		$rows = array(
			array( ItemKey::value( 'a' ), ChangeType::Create, new Actor( 1, 'One', Route::Admin ), '2026-01-10 12:00:00' ),
			array( new ItemKey( 'product', '7' ), ChangeType::WooCommerce, new Actor( 2, 'Two', Route::Admin ), '2026-02-10 12:00:00' ),
			array( ItemKey::value( 'b' ), ChangeType::Edit, new Actor( 1, 'One', Route::Admin ), '2026-03-10 12:00:00' ),
			array( new ItemKey( 'coupon', '9' ), ChangeType::WooCommerceCatchUp, Actor::unknown( Route::Scheduled ), '2026-04-10 12:00:00' ),
		);
		foreach ( $rows as $row ) {
			$changes = $this->save( $row[0], array( 'value' => array( null, '1' ) ), $row[1], $row[2] );
			$wpdb->update( $this->db->table( 'history' ), array( 'created_at' => $row[3] ), array( 'id' => $changes[0]->id ) );
		}
	}
}

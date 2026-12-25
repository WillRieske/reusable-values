<?php
/**
 * Base class for the tests of the store and the classes that sit on it: the objects a real write needs, built the same way.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Store;

use ReusableValues\ChangeLog;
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
 * Builds a database object, a change log, the history, a store and an actor before each test, on tables that exist.
 */
abstract class StoreTestCase extends IntegrationTestCase {

	/**
	 * The database wrapper.
	 *
	 * @var Db
	 */
	protected Db $db;

	/**
	 * The change log the history reports to.
	 *
	 * @var ChangeLog
	 */
	protected ChangeLog $log;

	/**
	 * The history.
	 *
	 * @var History
	 */
	protected History $history;

	/**
	 * The store, with the real HTML cleaner.
	 *
	 * @var ValueStore
	 */
	protected ValueStore $store;

	/**
	 * The person who makes the changes: user 7, on the admin page.
	 *
	 * @var Actor
	 */
	protected Actor $actor;

	/**
	 * Makes sure the tables exist and builds the objects.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$this->db      = new Db( $wpdb );
		$this->log     = new ChangeLog();
		$this->history = new History( $this->db, $this->log );
		$this->store   = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );
		$this->actor   = new Actor( 7, 'Pat Example', Route::Admin );
	}

	/**
	 * Builds a draft. With no arguments it is a short text value named `phone`.
	 *
	 * @param string              $name        The name.
	 * @param string|list<string> $value       The value as typed.
	 * @param Type                $type        The type.
	 * @param Limits|null         $limits      The limits; none means the type's defaults.
	 * @param string              $label       The label.
	 * @param string              $description The description.
	 */
	protected function draft( string $name = 'phone', string|array $value = '555', Type $type = Type::ShortText, ?Limits $limits = null, string $label = 'Phone', string $description = 'A phone number.' ): Draft {
		return new Draft( $name, $type, $value, $limits ?? Limits::fromArray( $type, array() ), $label, $description );
	}

	/**
	 * Creates a value through this test's store, as this test's actor, and checks that it was saved.
	 *
	 * @param string              $name  The name.
	 * @param Type                $type  The type.
	 * @param string|list<string> $value The value as typed.
	 * @param string              $label The label.
	 * @return StoredValue The value as stored.
	 */
	protected function create( string $name, Type $type = Type::ShortText, string|array $value = '555', string $label = 'Phone' ): StoredValue {
		return $this->createValue( $name, $type, $value, $label, array(), 'A phone number.', $this->store, $this->actor );
	}

	/**
	 * Gives every entry of a value, oldest first.
	 *
	 * @param string $name The value.
	 * @return list<HistoryEntry>
	 */
	protected function entriesOf( string $name ): array {
		return array_reverse( $this->history->page( new HistoryQuery( array( 'value' ), $name ), 500 ) );
	}
}

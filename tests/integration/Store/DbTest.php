<?php
/**
 * Tests for the locked transactions.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Store;

use LogicException;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use ReusableValues\Store\Db;
use ReusableValues\Store\DbError;
use ReusableValues\Store\ItemKey;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Checks that a change and its locks live and die together, alone and across processes.
 */
final class DbTest extends IntegrationTestCase {

	/**
	 * The database under test.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * Makes sure the tables exist and builds the database object.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->db = new Db( $wpdb );
		$this->installTables();
	}

	/**
	 * Ends a transaction a test left open and puts the tables back.
	 */
	protected function tearDown(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		$this->installTables();
		parent::tearDown();
	}

	// region locked

	/**
	 * When the work succeeds, locked should commit its writes and return the work's result.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_locked_commits_and_returns_the_result(): void {
		// Arrange.
		$db = $this->db;

		// Act.
		$result = $db->locked(
			array( ItemKey::value( 'a' ) ),
			function () use ( $db ): string {
				$db->insert( 'history', $this->entry( 'saved' ) );
				return 'result';
			}
		);

		// Assert.
		$this->assertSame( 'result', $result );
		$this->assertSame( 1, $this->count_entries( 'saved' ) );
		$this->assertFalse( $db->isBusy() );
	}

	/**
	 * When the work throws a DbError, locked should roll back every write and return null.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_a_database_error_rolls_everything_back(): void {
		// Arrange.
		$db     = $this->db;
		$ran_on = array();
		$db->onCommit(
			static function () use ( &$ran_on ): void {
				$ran_on[] = 'outside';
			}
		);

		// Act.
		$events = array();
		$result = $this->loggedEvents(
			fn(): mixed => $db->locked(
				array( ItemKey::value( 'a' ) ),
				function () use ( $db, &$ran_on ): bool {
					$db->insert( 'history', $this->entry( 'unsaved' ) );
					$db->onCommit(
						static function () use ( &$ran_on ): void {
							$ran_on[] = 'inside';
						}
					);
					throw new DbError( 'Something failed.' );
				}
			),
			$events
		);

		// Assert.
		$this->assertNull( $result ); // @phpstan-ignore method.alreadyNarrowedType (The work always throws, so PHPStan knows the result; the test proves it at run time.)
		$this->assertSame(
			array(
				array(
					'event'   => 'write_failed',
					'items'   => array( 'value:a' ),
					'message' => 'Something failed.',
				),
			),
			$events
		);
		$this->assertSame( 0, $this->count_entries( 'unsaved' ) );
		$this->assertSame( array( 'outside' ), $ran_on, 'A callback queued inside a failed transaction must be dropped.' );
	}

	/**
	 * When the work throws any other exception, locked should roll back and throw it again.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_another_exception_rolls_back_and_is_thrown_again(): void {
		// Arrange.
		$db = $this->db;

		// Act.
		$thrown = null;
		try {
			$db->locked(
				array( ItemKey::value( 'a' ) ),
				function () use ( $db ): never {
					$db->insert( 'history', $this->entry( 'unsaved' ) );
					throw new RuntimeException( 'Not a database error.' );
				}
			);
		} catch ( RuntimeException $e ) {
			$thrown = $e;
		}

		// Assert.
		$this->assertNotNull( $thrown );
		$this->assertSame( 'Not a database error.', $thrown->getMessage() );
		$this->assertSame( 0, $this->count_entries( 'unsaved' ) );
		$this->assertFalse( $db->isBusy() );
	}

	/**
	 * When the work is committed, onCommit callbacks should run after the commit and only once.
	 *
	 * Method under test: {@see Db::onCommit()}
	 */
	public function test_on_commit_runs_after_the_commit(): void {
		// Arrange.
		$db       = $this->db;
		$seen     = array();
		$ran_once = 0;

		// Act.
		$db->locked(
			array( ItemKey::value( 'a' ) ),
			function () use ( $db, &$seen, &$ran_once ): bool {
				$db->insert( 'history', $this->entry( 'saved' ) );
				$db->onCommit(
					function () use ( &$seen, &$ran_once ): void {
						$seen[] = $this->count_entries( 'saved' );
						++$ran_once;
					}
				);
				$seen[] = 'before';
				return true;
			}
		);
		$db->locked( array( ItemKey::value( 'a' ) ), static fn(): bool => true );

		// Assert.
		$this->assertSame( array( 'before', 1 ), $seen );
		$this->assertSame( 1, $ran_once );
	}

	/**
	 * When locked is called inside locked, it should throw a LogicException and the outer work's writes should be rolled back.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_locked_inside_locked_throws_and_rolls_back(): void {
		// Arrange.
		$db = $this->db;

		// Act.
		$thrown = null;
		try {
			$db->locked(
				array( ItemKey::value( 'a' ) ),
				function () use ( $db ): bool {
					$db->insert( 'history', $this->entry( 'outer' ) );
					$db->locked( array( ItemKey::value( 'b' ) ), static fn(): bool => true );
					return true;
				}
			);
		} catch ( LogicException $e ) {
			$thrown = $e;
		}

		// Assert.
		$this->assertInstanceOf( LogicException::class, $thrown );
		$this->assertSame( 0, $this->count_entries( 'outer' ) );
		$this->assertFalse( $db->isBusy() );
	}

	/**
	 * When another piece of code has a transaction open, locked should return null without running the work and leave that transaction open.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_locked_returns_null_while_another_transaction_is_open(): void {
		// Arrange.
		global $wpdb;
		$db  = $this->db;
		$ran = false;
		$wpdb->query( 'START TRANSACTION' );
		$db->insert( 'history', $this->entry( 'theirs' ) );

		// Act.
		$events     = array();
		$result     = $this->loggedEvents(
			static function () use ( $db, &$ran ): mixed {
				return $db->locked(
					array( ItemKey::value( 'a' ) ),
					static function () use ( &$ran ): bool {
						$ran = true;
						return true;
					}
				);
			},
			$events
		);
		$still_busy = $db->isBusy();
		$wpdb->query( 'ROLLBACK' );

		// Assert.
		$this->assertNull( $result );
		$this->assertSame(
			array(
				array(
					'event'   => 'lock_failed',
					'reason'  => 'transaction_open',
					'items'   => array( 'value:a' ),
					'message' => 'Another transaction is open on this connection.',
				),
			),
			$events
		);
		$this->assertFalse( $ran );
		$this->assertTrue( $still_busy );
		$this->assertSame( 0, $this->count_entries( 'theirs' ), 'Their transaction was committed by locked().' );
		$this->assertFalse( $db->isBusy() );
	}

	/**
	 * When the connection is replaced during the work, the next write should throw a DbError and locked should return null.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_a_replaced_connection_is_detected(): void {
		// Arrange.
		global $wpdb;
		$db            = $this->db;
		$state         = new \stdClass();
		$state->caught = false;

		// Act.
		$result = $db->locked(
			array( ItemKey::value( 'a' ) ),
			function () use ( $db, $state ): bool {
				$db->insert( 'history', $this->entry( 'before-kill' ) );
				$id    = (int) $db->single( 'SELECT CONNECTION_ID()' );
				$other = new mysqli( (string) getenv( 'WORDPRESS_DB_HOST' ), (string) getenv( 'WORDPRESS_DB_USER' ), (string) getenv( 'WORDPRESS_DB_PASSWORD' ), (string) getenv( 'WORDPRESS_DB_NAME' ) );
				$other->query( 'KILL ' . $id );
				$other->close();
				try {
					$db->insert( 'history', $this->entry( 'after-kill' ) );
				} catch ( DbError $e ) {
					$state->caught = true;
					throw $e;
				}
				return true;
			}
		);

		// Assert.
		$this->assertTrue( $state->caught, 'The write after the kill was not refused.' );
		$this->assertNull( $result );
		$this->assertSame( 0, $this->count_entries( 'before-kill' ), 'A write made before the kill must not survive.' );
		$this->assertFalse( $db->isBusy() );
	}

	/**
	 * When the items table is missing, locked should return null and never run the work.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_locked_returns_null_without_the_items_table(): void {
		// Arrange.
		$db  = $this->db;
		$ran = false;
		$db->run( 'DROP TABLE %i', $db->table( 'items' ) );

		// Act.
		$result = $db->locked(
			array( ItemKey::value( 'a' ) ),
			static function () use ( &$ran ): bool {
				$ran = true;
				return true;
			}
		);

		// Assert.
		$this->assertNull( $result );
		$this->assertFalse( $ran );
	}

	/**
	 * When the items are given out of order, locked should lock them in order, each once.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_items_are_locked_in_a_fixed_order(): void {
		// Arrange.
		$seen   = array();
		$filter = static function ( $query ) use ( &$seen ) {
			if ( 1 === preg_match( "/item = '([^']+)' FOR UPDATE/", (string) $query, $found ) ) {
				$seen[] = $found[1];
			}
			return $query;
		};
		add_filter( 'query', $filter );

		// Act.
		try {
			$this->db->locked(
				array( new ItemKey( 'product', 'b' ), new ItemKey( 'product', 'a' ), new ItemKey( 'product', 'b' ) ),
				static fn(): bool => true
			);
		} finally {
			remove_filter( 'query', $filter );
		}

		// Assert.
		$this->assertSame( array( 'a', 'b' ), $seen );
	}

	// endregion locked

	// region locked in several processes

	/**
	 * When another process holds an item, locked should give up after the wait it was given and leave the session setting alone.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_a_held_lock_is_waited_for_only_so_long(): void {
		// Arrange.
		$db     = $this->db;
		$before = $db->single( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$holder = $this->startWp( 'hold-lock.php', array( 'product:1', '4' ) );
		$this->waitForLine( $holder, 'locked' );
		$started = microtime( true );
		$ran     = false;

		// Act.
		$events  = array();
		$result  = $this->loggedEvents(
			static function () use ( $db, &$ran ): mixed {
				return $db->locked(
					array( new ItemKey( 'product', '1' ) ),
					static function () use ( &$ran ): bool {
						$ran = true;
						return true;
					},
					1
				);
			},
			$events
		);
		$elapsed = microtime( true ) - $started;
		$this->finishWp( $holder );

		// Assert.
		$this->assertNull( $result );
		$this->assertCount( 1, $events );
		$this->assertSame( 'lock_failed', $events[0]['event'] );
		$this->assertSame( array( 'product:1' ), $events[0]['items'] );
		$this->assertFalse( $ran );
		$this->assertLessThan( 1.8, $elapsed );
		$this->assertSame( $before, $db->single( 'SELECT @@SESSION.innodb_lock_wait_timeout' ) );
	}

	/**
	 * When the process that holds an item is killed, locked should get the item at once.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_a_killed_holder_frees_the_lock(): void {
		// Arrange.
		$holder = $this->startWp( 'hold-lock.php', array( 'product:1', '30' ) );
		$this->waitForLine( $holder, 'locked' );
		$this->killWp( $holder );
		$started = microtime( true );

		// Act.
		$result  = $this->db->locked( array( new ItemKey( 'product', '1' ) ), static fn(): bool => true, 5 );
		$elapsed = microtime( true ) - $started;

		// Assert.
		$this->assertTrue( $result );
		$this->assertLessThan( 3.0, $elapsed );
	}

	/**
	 * When two processes lock the same two items in opposite orders, neither should ever fail.
	 *
	 * Method under test: {@see Db::locked()}
	 */
	public function test_opposite_orders_never_deadlock(): void {
		// Arrange.
		$rounds = 10;
		$base   = sys_get_temp_dir() . '/rv-round-' . wp_generate_password( 10, false ) . '-';
		$start  = $base . 'start';
		$env    = array(
			'START_FILE' => $start,
			'ROUND_FILE' => $base,
		);
		$one    = $this->startWp( 'lock-order.php', array( 'product:a', 'product:b', (string) $rounds ), $env );
		$two    = $this->startWp( 'lock-order.php', array( 'product:b', 'product:a', (string) $rounds ), $env );
		$this->waitForLine( $one, 'ready' );
		$this->waitForLine( $two, 'ready' );
		$this->release( $start );

		// Act.
		for ( $round = 0; $round < $rounds; $round++ ) {
			$this->release( $base . $round );
			$this->waitForLine( $one, 'round ' . $round . ' ok' );
			$this->waitForLine( $two, 'round ' . $round . ' ok' );
		}
		$output_one = $this->finishWp( $one );
		$output_two = $this->finishWp( $two );

		// Assert.
		$this->assertStringNotContainsString( 'failed', $output_one . $output_two );
		$this->assertStringEndsWith( "done\n", $output_one );
		$this->assertStringEndsWith( "done\n", $output_two );
	}

	// endregion locked in several processes

	// region isBusy

	/**
	 * When another piece of code starts a transaction, isBusy should be true until it ends.
	 *
	 * Method under test: {@see Db::isBusy()}
	 *
	 * @param string $start The statement that opens it.
	 * @param string $end   The statement that closes it.
	 */
	#[DataProvider( 'provide_transaction_statements' )]
	public function test_is_busy_follows_the_other_transaction( string $start, string $end ): void {
		// Arrange.
		global $wpdb;
		$db     = $this->db;
		$before = $db->isBusy();

		// Act.
		$wpdb->query( $start );
		$during = $db->isBusy();
		$wpdb->query( $end );
		$after = $db->isBusy();

		// Assert.
		$this->assertFalse( $before );
		$this->assertTrue( $during );
		$this->assertFalse( $after );
	}

	/**
	 * Gives the statements that open and close a transaction.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provide_transaction_statements(): array {
		return array(
			'start transaction'  => array( 'START TRANSACTION', 'COMMIT' ),
			'begin'              => array( 'BEGIN', 'ROLLBACK' ),
			'autocommit off'     => array( 'SET autocommit = 0', 'SET autocommit = 1' ),
			'lower case, spaced' => array( '  start   transaction', 'commit' ),
		);
	}

	/**
	 * When autocommit is switched on while a transaction is open, isBusy should stay true until the transaction ends.
	 *
	 * Method under test: {@see Db::isBusy()}
	 */
	public function test_switching_autocommit_on_does_not_end_an_open_transaction(): void {
		// Arrange.
		global $wpdb;
		$db = $this->db;

		// Act.
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( 'SET autocommit = 1' );
		$after_set = $db->isBusy();
		$wpdb->query( 'COMMIT' );
		$after_commit = $db->isBusy();

		// Assert.
		$this->assertTrue( $after_set );
		$this->assertFalse( $after_commit );
	}

	/**
	 * When a transaction rolls back to a savepoint, isBusy should stay true until it commits.
	 *
	 * Method under test: {@see Db::isBusy()}
	 */
	public function test_rolling_back_to_a_savepoint_does_not_end_the_transaction(): void {
		// Arrange.
		global $wpdb;
		$db = $this->db;

		// Act.
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( 'SAVEPOINT a' );
		$wpdb->query( 'ROLLBACK TO a' );
		$after_rollback_to = $db->isBusy();
		$wpdb->query( 'COMMIT' );
		$after_commit = $db->isBusy();

		// Assert.
		$this->assertTrue( $after_rollback_to );
		$this->assertFalse( $after_commit );
	}

	/**
	 * When autocommit is off, a COMMIT should leave isBusy true, because the next statement opens a transaction.
	 *
	 * Method under test: {@see Db::isBusy()}
	 */
	public function test_a_commit_with_autocommit_off_stays_busy(): void {
		// Arrange.
		global $wpdb;
		$db = $this->db;

		// Act.
		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'COMMIT' );
		$after_commit = $db->isBusy();
		$wpdb->query( 'SET autocommit = 1' );
		$after_on = $db->isBusy();

		// Assert.
		$this->assertTrue( $after_commit );
		$this->assertFalse( $after_on );
	}

	// endregion isBusy

	// region table

	/**
	 * When a short name is given, table should return the prefixed table name, and refuse an unknown one.
	 *
	 * Method under test: {@see Db::table()}
	 */
	public function test_table_names_carry_the_prefix(): void {
		// Arrange.
		global $wpdb;

		// Act & Assert.
		$this->assertSame( $wpdb->prefix . 'reusable_values', $this->db->table( 'values' ) );
		$this->assertSame( $wpdb->prefix . 'reusable_values_history', $this->db->table( 'history' ) );
		$this->assertSame( $wpdb->prefix . 'reusable_values_items', $this->db->table( 'items' ) );
		$this->assertSame( $wpdb->posts, $this->db->table( 'posts' ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->db->table( 'other' );
	}

	/**
	 * When asked to insert into, update or delete from WordPress's posts table, the write methods should refuse.
	 *
	 * Method under test: {@see Db::insert()}
	 *
	 * @param string $method `insert`, `update` or `delete`.
	 */
	#[DataProvider( 'provide_write_methods' )]
	public function test_the_write_methods_refuse_the_posts_table( string $method ): void {
		// Arrange.
		$arguments = array(
			'insert' => array( 'posts', array( 'post_title' => 'x' ) ),
			'update' => array( 'posts', array( 'post_title' => 'x' ), array( 'ID' => 0 ) ),
			'delete' => array( 'posts', array( 'ID' => 0 ) ),
		)[ $method ];

		// Act & Assert.
		$this->expectException( \InvalidArgumentException::class );
		$this->db->$method( ...$arguments );
	}

	/**
	 * Gives the three methods that write.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_write_methods(): array {
		return array(
			'insert' => array( 'insert' ),
			'update' => array( 'update' ),
			'delete' => array( 'delete' ),
		);
	}

	// endregion table

	// region insert, update, delete, rows, single

	/**
	 * When text is too long for its column, insert should refuse it instead of cutting it.
	 *
	 * Method under test: {@see Db::insert()}
	 */
	public function test_insert_refuses_text_that_does_not_fit(): void {
		// Arrange.
		$row         = $this->entry( 'long' );
		$row['item'] = str_repeat( 'x', 65 );

		// Act & Assert.
		$this->expectException( DbError::class );
		$this->db->insert( 'history', $row );
	}

	/**
	 * When rows are inserted, updated, read and deleted, each of the six methods should do its part and keep none and blank apart.
	 *
	 * Method under test: {@see Db::rows()}
	 */
	public function test_the_six_methods_work_together(): void {
		// Arrange.
		$db               = $this->db;
		$row              = $this->entry( 'one' );
		$row['old_value'] = null;
		$row['new_value'] = '';

		// Act.
		$id = $db->insert( 'history', $row );
		$db->update( 'history', array( 'reason' => 'changed' ), array( 'id' => $id ) );
		$rows   = $db->rows( 'SELECT old_value, new_value, reason FROM %i WHERE id = %d', $db->table( 'history' ), $id );
		$single = $db->single( 'SELECT reason FROM %i WHERE id = %d', $db->table( 'history' ), $id );
		$none   = $db->single( 'SELECT reason FROM %i WHERE id = %d', $db->table( 'history' ), $id + 1000 );
		$db->delete( 'history', array( 'id' => $id ) );

		// Assert.
		$this->assertGreaterThan( 0, $id );
		$this->assertSame(
			array(
				array(
					'old_value' => null,
					'new_value' => '',
					'reason'    => 'changed',
				),
			),
			$rows
		);
		$this->assertSame( 'changed', $single );
		$this->assertNull( $none );
		$this->assertSame( 0, $this->count_entries( 'one' ) );
	}

	/**
	 * When a statement is invalid, run, rows and single should throw a DbError.
	 *
	 * Method under test: {@see Db::run()}
	 */
	public function test_a_failed_statement_throws(): void {
		// Arrange.
		$db     = $this->db;
		$thrown = 0;

		// Act.
		foreach ( array( 'run', 'rows', 'single' ) as $method ) {
			try {
				$db->$method( 'SELECT * FROM %i', $db->table( 'values' ) . '_missing' );
			} catch ( DbError ) {
				++$thrown;
			}
		}

		// Assert.
		$this->assertSame( 3, $thrown );
	}

	/**
	 * When WordPress's query returns false without an error message, as it does for a lost connection, rows and single should throw.
	 *
	 * Method under test: {@see Db::rows()}
	 */
	public function test_a_false_result_without_an_error_message_throws(): void {
		// Arrange. An empty query makes wpdb::query() return false and leave last_error empty.
		$db     = $this->db;
		$thrown = 0;
		$empty  = static fn(): string => '';
		add_filter( 'query', $empty, PHP_INT_MAX );

		// Act.
		try {
			foreach ( array( 'run', 'rows', 'single' ) as $method ) {
				try {
					$db->$method( 'SELECT 1' );
				} catch ( DbError ) {
					++$thrown;
				}
			}
		} finally {
			remove_filter( 'query', $empty, PHP_INT_MAX );
		}

		// Assert.
		$this->assertSame( 3, $thrown );
	}

	// endregion insert, update, delete, rows, single

	/**
	 * Gives a history row with the required columns filled in.
	 *
	 * @param string $item The item name, which the tests count by.
	 * @return array<string, string|int|null>
	 */
	private function entry( string $item ): array {
		return array(
			'source'      => 'value',
			'item'        => $item,
			'field'       => 'value',
			'old_value'   => null,
			'new_value'   => 'x',
			'change_type' => 'Edit',
			'user_name'   => 'Tester',
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'reason'      => '',
			'route'       => 'code',
		);
	}

	/**
	 * Counts the history rows of one item name.
	 *
	 * @param string $item The item name.
	 */
	private function count_entries( string $item ): int {
		return (int) $this->db->single( 'SELECT COUNT(*) FROM %i WHERE item = %s', $this->db->table( 'history' ), $item );
	}
}

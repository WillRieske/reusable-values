<?php
/**
 * The plugin's only gateway to the database.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Log;

// The exception messages go to the log and to developers, never to a page.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Runs queries and writes, and runs work inside one transaction that holds a lock on each item it touches.
 */
final class Db {

	/**
	 * Whether {@see self::locked()} is running its work or taking its locks.
	 *
	 * @var bool
	 */
	private bool $ownsTransaction = false;

	/**
	 * Whether other code has a transaction open on this connection.
	 *
	 * @var bool
	 */
	private bool $otherTransaction = false;

	/**
	 * Whether other code switched autocommit off on this connection.
	 *
	 * @var bool
	 */
	private bool $autocommitOff = false;

	/**
	 * The connection number noted after the transaction started, or null outside one.
	 *
	 * @var int|null
	 */
	private ?int $threadId = null;

	/**
	 * What to run after the commit.
	 *
	 * @var list<callable>
	 */
	private array $afterCommit = array();

	/**
	 * Creates the gateway and starts watching which transactions other code opens.
	 *
	 * @param \wpdb $wpdb WordPress's database object.
	 */
	public function __construct( private readonly \wpdb $wpdb ) {
		add_filter( 'query', array( $this, 'watch' ) );
	}

	/**
	 * Notes the statements that open or close a transaction. It is a filter on every query, so it changes nothing.
	 *
	 * Statements this class sends while it owns a transaction are ignored.
	 *
	 * @param mixed $query The SQL about to run.
	 * @return mixed The same SQL.
	 */
	public function watch( mixed $query ): mixed {
		if ( $this->ownsTransaction || ! is_string( $query ) ) {
			return $query;
		}
		$start = substr( ltrim( $query ), 0, 40 );
		if ( 1 === preg_match( '/^(?:START\s+TRANSACTION|BEGIN)\b/i', $start ) ) {
			$this->otherTransaction = true;
		} elseif ( 1 === preg_match( '/^(?:COMMIT|ROLLBACK(?!\s+(?:WORK\s+)?TO\b))\b/i', $start ) ) {
			$this->otherTransaction = false;
		} elseif ( 1 === preg_match( '/^SET\s+(?:SESSION\s+)?(?:@@(?:SESSION\.)?)?autocommit\s*=\s*(0|1|ON|OFF|TRUE|FALSE)\b/i', $start, $found ) ) {
			$wasOff              = $this->autocommitOff;
			$this->autocommitOff = in_array( strtoupper( $found[1] ), array( '0', 'OFF', 'FALSE' ), true );
			if ( $wasOff && ! $this->autocommitOff ) {
				$this->otherTransaction = false; // Switching autocommit from off to on commits. With it already on, an open transaction stays open.
			}
		}
		return $query;
	}

	/**
	 * Gives a table's full name.
	 *
	 * @param string $which `values`, `history`, `items`, or `posts` (WordPress's own table, for the code that must join it).
	 * @throws \InvalidArgumentException For any other name.
	 */
	public function table( string $which ): string {
		return match ( $which ) {
			'posts'   => $this->wpdb->posts,
			'values'  => $this->wpdb->prefix . 'reusable_values',
			'history' => $this->wpdb->prefix . 'reusable_values_history',
			'items'   => $this->wpdb->prefix . 'reusable_values_items',
			default   => throw new \InvalidArgumentException( 'Unknown table: ' . $which ),
		};
	}

	/**
	 * Gives the full name of a table this plugin may write to; WordPress's own `posts` table is only for reading.
	 *
	 * @param string $which `values`, `history` or `items`.
	 * @throws \InvalidArgumentException For `posts` or any unknown name.
	 */
	private function writableTable( string $which ): string {
		if ( 'posts' === $which ) {
			throw new \InvalidArgumentException( 'The posts table is read-only here.' );
		}
		return $this->table( $which );
	}

	/**
	 * Locks the items in a fixed order, runs the work in one transaction and commits.
	 *
	 * Returns null when a lock or a write failed: nothing was saved, and the reason was logged. It also
	 * returns null at once while other code has a transaction open, because starting ours would commit theirs;
	 * that case is logged as lock_failed with the reason transaction_open.
	 *
	 * @template T
	 * @param list<ItemKey> $items       The items to lock.
	 * @param callable():T  $work        The work to do while they are locked.
	 * @param int           $waitSeconds How long to wait for each lock.
	 * @return T|null
	 * @throws \LogicException When called inside its own work.
	 * @throws DbError Inside the work, which turns it into a null result.
	 * @throws \Throwable Whatever else the work throws, after rolling back.
	 */
	public function locked( array $items, callable $work, int $waitSeconds = 10 ): mixed {
		if ( $this->ownsTransaction ) {
			throw new \LogicException( 'Db::locked() was called inside itself.' );
		}
		$items = $this->inLockOrder( $items );
		if ( $this->isBusy() ) {
			$this->logFailure( true, $items, 'Another transaction is open on this connection.', 'transaction_open' );
			return null;
		}
		$was                   = null;
		$locking               = true;
		$result                = null;
		$this->afterCommit     = array();
		$this->threadId        = null;
		$this->ownsTransaction = true;
		$errors                = $this->wpdb->suppress_errors( true );
		try {
			$was = (int) $this->single( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
			$this->run( 'SET SESSION innodb_lock_wait_timeout = ' . max( 1, $waitSeconds ) );
			foreach ( $items as $key ) {
				// Outside the transaction, so the row exists for everyone before it is locked.
				$this->run( 'INSERT IGNORE INTO %i (source, item) VALUES (%s, %s)', $this->table( 'items' ), $key->source, $key->item );
			}
			$this->run( 'START TRANSACTION' );
			$this->threadId = $this->connectionId();
			foreach ( $items as $key ) {
				$found = $this->single( 'SELECT item FROM %i WHERE source = %s AND item = %s FOR UPDATE', $this->table( 'items' ), $key->source, $key->item );
				if ( null === $found ) {
					throw new DbError( "No row to lock for {$key}." ); // Locking a missing row protects nothing.
				}
			}
			$this->assertSameConnection(); // WordPress reconnects silently, and a new connection has no locks.
			$locking = false;
			$result  = $work();
			$this->run( 'COMMIT' );
			$this->assertSameConnection();
		} catch ( DbError $e ) {
			$this->wpdb->query( 'ROLLBACK' );
			$this->logFailure( $locking, $items, $e->getMessage() );
			$this->afterCommit = array();
			return null;
		} catch ( \Throwable $e ) {
			$this->wpdb->query( 'ROLLBACK' );
			$this->afterCommit = array();
			throw $e;
		} finally {
			$this->ownsTransaction = false;
			$this->threadId        = null;
			if ( null !== $was ) {
				$this->wpdb->query( 'SET SESSION innodb_lock_wait_timeout = ' . $was ); // Shared with everything else on the page.
			}
			$this->wpdb->suppress_errors( $errors );
		}
		$then              = $this->afterCommit;
		$this->afterCommit = array();
		foreach ( $then as $callback ) {
			$callback();
		}
		return $result;
	}

	/**
	 * Logs why {@see self::locked()} saved nothing.
	 *
	 * @param bool          $locking Whether the failure came before the work ran, while taking locks.
	 * @param list<ItemKey> $items   The items.
	 * @param string        $message What went wrong.
	 * @param string|null   $reason  A short code for the reason, when the message is not the database's own.
	 */
	private function logFailure( bool $locking, array $items, string $message, ?string $reason = null ): void {
		$context = array( 'items' => array_map( 'strval', $items ) );
		if ( null !== $reason ) {
			$context = array( 'reason' => $reason ) + $context;
		}
		$context['message'] = $message;
		if ( $locking ) {
			Log::event( 'lock_failed', $context );
			return;
		}
		Log::event( 'write_failed', $context );
	}

	/**
	 * Queues a callback to run after the commit, and drops it if the transaction fails. Outside a transaction it runs at once.
	 *
	 * @param callable $then What to run.
	 */
	public function onCommit( callable $then ): void {
		if ( ! $this->ownsTransaction ) {
			$then();
			return;
		}
		$this->afterCommit[] = $then;
	}

	/**
	 * Tells whether {@see self::locked()} is running, so that the caller's writes belong to its transaction.
	 */
	public function isLocking(): bool {
		return $this->ownsTransaction;
	}

	/**
	 * Tells whether other code has a transaction open on this connection, or switched autocommit off.
	 */
	public function isBusy(): bool {
		return $this->otherTransaction || $this->autocommitOff;
	}

	/**
	 * Inserts a row. It refuses text that does not fit instead of cutting it.
	 *
	 * @param string               $which `values`, `history` or `items`. WordPress's `posts` table is read-only here.
	 * @param array<string, mixed> $row   Column names and values.
	 * @return int The new row's auto-increment ID, or 0 for a table without one.
	 * @throws \InvalidArgumentException For `posts` or any unknown name.
	 * @throws DbError When the insert fails.
	 */
	public function insert( string $which, array $row ): int {
		$this->assertSameConnection();
		$this->wpdb->last_error = '';
		$done                   = $this->quietly( fn() => $this->wpdb->insert( $this->writableTable( $which ), $row ) );
		$this->assertDone( $done, "insert into {$which}" );
		$this->assertSameConnection();
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Updates rows.
	 *
	 * @param string               $which `values`, `history` or `items`. WordPress's `posts` table is read-only here.
	 * @param array<string, mixed> $row   The columns to set.
	 * @param array<string, mixed> $where The columns the row must match.
	 * @throws \InvalidArgumentException For `posts` or any unknown name.
	 * @throws DbError When the update fails.
	 */
	public function update( string $which, array $row, array $where ): void {
		$this->assertSameConnection();
		$this->wpdb->last_error = '';
		$done                   = $this->quietly( fn() => $this->wpdb->update( $this->writableTable( $which ), $row, $where ) );
		$this->assertDone( $done, "update of {$which}" );
		$this->assertSameConnection();
	}

	/**
	 * Deletes rows.
	 *
	 * @param string               $which `values`, `history` or `items`. WordPress's `posts` table is read-only here.
	 * @param array<string, mixed> $where The columns the row must match.
	 * @throws \InvalidArgumentException For `posts` or any unknown name.
	 * @throws DbError When the delete fails.
	 */
	public function delete( string $which, array $where ): void {
		$this->assertSameConnection();
		$this->wpdb->last_error = '';
		$done                   = $this->quietly( fn() => $this->wpdb->delete( $this->writableTable( $which ), $where ) );
		$this->assertDone( $done, "delete from {$which}" );
		$this->assertSameConnection();
	}

	/**
	 * Runs one statement. It prepares it only when arguments are given; table names are `%i` placeholders.
	 *
	 * @param string $sql     The statement.
	 * @param mixed  ...$args Values for its placeholders.
	 * @throws DbError When it fails.
	 */
	public function run( string $sql, mixed ...$args ): void {
		$prepared               = $this->prepared( $sql, $args );
		$this->wpdb->last_error = '';
		$done                   = $this->quietly( fn() => $this->wpdb->query( $prepared ) );
		$this->assertDone( $done, 'statement' );
		$this->assertSameConnection();
	}

	/**
	 * Runs a query and gives its rows.
	 *
	 * @param string $sql     The query.
	 * @param mixed  ...$args Values for its placeholders.
	 * @return list<array<string,?string>>
	 * @throws DbError When it fails.
	 */
	public function rows( string $sql, mixed ...$args ): array {
		$prepared               = $this->prepared( $sql, $args );
		$this->wpdb->last_error = '';
		// query(), not get_results(): get_results() hides a false result, which is how a lost connection shows itself.
		$done = $this->quietly( fn() => $this->wpdb->query( $prepared ) );
		$this->assertDone( $done, 'query' );
		$this->assertSameConnection();
		$rows = array();
		foreach ( (array) $this->wpdb->last_result as $row ) {
			$row    = get_object_vars( (object) $row );
			$rows[] = array_map( static fn( $value ): ?string => null === $value ? null : (string) $value, $row );
		}
		return $rows;
	}

	/**
	 * Runs a query and gives the first column of its first row.
	 *
	 * @param string $sql     The query.
	 * @param mixed  ...$args Values for its placeholders.
	 * @return string|null The text, or null when there is no row or the value is none.
	 * @throws DbError When it fails.
	 */
	public function single( string $sql, mixed ...$args ): ?string {
		$prepared               = $this->prepared( $sql, $args );
		$this->wpdb->last_error = '';
		$done                   = $this->quietly( fn() => $this->wpdb->query( $prepared ) ); // Not get_var(), which hides a false result.
		$this->assertDone( $done, 'query' );
		$this->assertSameConnection();
		$first = $this->wpdb->last_result[0] ?? null;
		if ( ! is_object( $first ) ) {
			return null;
		}
		$values = array_values( get_object_vars( $first ) );
		return ( ! isset( $values[0] ) ) ? null : (string) $values[0];
	}

	/**
	 * Runs a call to WordPress's database object without letting it print or log its own error message.
	 *
	 * The error stays in `last_error`, and the caller turns it into a {@see DbError} that is logged once.
	 *
	 * @template R
	 * @param callable():R $call The call.
	 * @return R
	 */
	private function quietly( callable $call ): mixed {
		$errors = $this->wpdb->suppress_errors( true );
		try {
			return $call();
		} finally {
			$this->wpdb->suppress_errors( $errors );
		}
	}

	/**
	 * Prepares a statement when it has arguments.
	 *
	 * @param string       $sql  The statement.
	 * @param array<mixed> $args Its values.
	 * @throws DbError When WordPress refuses to prepare it.
	 */
	private function prepared( string $sql, array $args ): string {
		if ( array() === $args ) {
			return $sql;
		}
		$prepared = $this->wpdb->prepare( $sql, ...$args ); // @phpstan-ignore argument.type (The SQL is built by this plugin's own code, with placeholders for every value.)
		if ( ! is_string( $prepared ) ) {
			throw new DbError( 'A statement could not be prepared.' );
		}
		return $prepared;
	}

	/**
	 * Throws unless a write worked.
	 *
	 * @param int|bool $done What WordPress returned.
	 * @param string   $what Which write, for the message.
	 * @throws DbError When it failed.
	 */
	private function assertDone( int|bool $done, string $what ): void {
		if ( false === $done || $this->hasFailed() ) {
			throw new DbError( $this->failure( $what ) );
		}
	}

	/**
	 * Tells whether the last call left an error message behind.
	 */
	private function hasFailed(): bool {
		return '' !== $this->wpdb->last_error;
	}

	/**
	 * Words a failure with the database's own message, if there is one.
	 *
	 * @param string $what What failed.
	 */
	private function failure( string $what ): string {
		return '' !== $this->wpdb->last_error ? "The {$what} failed: {$this->wpdb->last_error}" : "The {$what} failed or did not fit.";
	}

	/**
	 * Gives the items without repeats, sorted by their "source:item" text.
	 *
	 * @param list<ItemKey> $items The items.
	 * @return list<ItemKey>
	 */
	private function inLockOrder( array $items ): array {
		$by_text = array();
		foreach ( $items as $key ) {
			$by_text[ (string) $key ] = $key;
		}
		uksort( $by_text, 'strcmp' );
		return array_values( $by_text );
	}

	/**
	 * Gives the number of the database connection in use.
	 */
	private function connectionId(): int {
		$link = $this->wpdb->dbh;
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- The plugin asks the connection itself, because WordPress may have replaced it.
		return $link instanceof \mysqli ? mysqli_thread_id( $link ) : 0;
	}

	/**
	 * Throws when the connection is not the one the transaction started on.
	 *
	 * WordPress reconnects silently and runs the query again, and a new connection has no transaction and no locks.
	 *
	 * @throws DbError When the connection was replaced.
	 */
	private function assertSameConnection(): void {
		if ( $this->ownsTransaction && null !== $this->threadId && $this->connectionId() !== $this->threadId ) {
			throw new DbError( 'The database connection was replaced during the transaction.' );
		}
	}
}

<?php
/**
 * Tests for the recorder with several requests at the same moment, and with locks that others hold.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Core\ChangeType;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\WooCommerce\Recorder;

// The tests read the session's lock wait time directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Starts separate processes, some of which hold an item's lock for a while.
 */
#[Group( 'woocommerce' )]
final class RecorderConcurrencyTest extends WooCommerceTestCase {

	/**
	 * How long, in seconds, a lock is held that must outlast the whole request, even on a very busy computer. The test ends the holder itself, so this costs no time.
	 */
	private const OUTLASTS_REQUEST = 120.0;

	/**
	 * When eight requests save the same change at the same moment, the recorder should record it once.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_eight_requests_saving_the_same_change_record_it_once(): void {
		// Arrange.
		$user    = $this->asManager();
		$id      = $this->makeProduct();
		$start   = sys_get_temp_dir() . '/rv-woo-start-' . wp_generate_password( 8, false );
		$handles = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$handles[] = $this->startAction( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'START_FILE' => $start ) );
		}
		foreach ( $handles as $handle ) {
			$this->waitForLine( $handle, 'ready' );
		}

		// Act.
		$this->release( $start );
		foreach ( $handles as $handle ) {
			$this->finishAction( $handle );
		}

		// Assert.
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$types   = array_map( static fn( HistoryEntry $entry ): ChangeType => $entry->type, $entries );
		$this->assertSame( array( ChangeType::WooCommerceBaseline, ChangeType::WooCommerce ), $types );
		$this->assertSame( array( '10', '20' ), array( $entries[1]->oldValue, $entries[1]->newValue ) );
	}

	/**
	 * When the item's lock is held for 2.5 seconds, the save should finish its own work quickly and the recorder should record both prices after the request ends.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_a_lock_that_is_released_in_time_loses_nothing(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$result = $this->saveWhileLocked( $user, $id, 2.5 );

		// Assert.
		$this->assertLessThan( 2.0, (float) $result['acted_after'] );
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertCount( 2, $entries );
		$this->assertSame( array( null, '10' ), array( $entries[0]->oldValue, $entries[0]->newValue ) );
		$this->assertSame( array( '10', '20' ), array( $entries[1]->oldValue, $entries[1]->newValue ) );
		$this->assertSame( $this->defaultLockWait(), $result['lock_wait'] );
	}

	/**
	 * When the item's lock is held longer than the request takes, the save should finish quickly, the request should end within 5.5 seconds, the log should name the reason and the history should have no entry.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_a_lock_that_is_held_too_long_is_logged_and_the_request_still_ends(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$result = $this->saveWhileLocked( $user, $id, self::OUTLASTS_REQUEST );

		// Assert.
		$this->assertLessThan( 2.0, (float) $result['acted_after'] );
		$this->assertLessThan( 5.5, (float) $result['ended_after'] );
		$this->assertSame( array(), $this->entriesOf( 'product', $id ) );
		$lines = array_values(
			array_filter(
				$this->logged(),
				static fn( array $line ): bool => 'lock_failed' === ( $line['event'] ?? '' ) && array( 'product:' . $id ) === ( $line['items'] ?? null )
			)
		);
		$this->assertCount( 2, $lines, 'Db::locked() logs each refused attempt, with the item: the baseline at the start and the recording at the end.' );
		$this->assertNotContains( 'not_saved', array_column( $this->logged(), 'reason' ), 'The recorder adds no second line for the same item.' );
		$this->assertSame( $this->defaultLockWait(), $result['lock_wait'] );
	}

	/**
	 * When three items' locks are held longer than the request takes, finish should return after about three seconds, log how many items are left, and record nothing.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_three_locked_items_cost_three_seconds_in_all(): void {
		// Arrange.
		$user   = $this->asManager();
		$ids    = array( $this->makeProduct(), $this->makeProduct(), $this->makeProduct() );
		$start  = sys_get_temp_dir() . '/rv-woo-start-' . wp_generate_password( 8, false );
		$action = $this->startAction( 'many', 'none', $user, array_merge( array( '20' ), array_map( 'strval', $ids ) ), array( 'START_FILE' => $start ) );
		$this->waitForLine( $action, 'ready' );
		$holders = $this->holdLocks( $ids, self::OUTLASTS_REQUEST );

		// Act.
		$this->release( $start );
		$result = $this->finishAction( $action );
		foreach ( $holders as $holder ) {
			$this->killWp( $holder );
		}

		// Assert.
		$this->assertGreaterThan( 2.5, (float) $result['finish_took'] );
		$this->assertLessThan( 4.0, (float) $result['finish_took'] );
		$this->assertContains(
			array(
				'event'      => 'recorder_skipped',
				'reason'     => 'time_budget',
				'items_left' => 2,
			),
			$this->logged()
		);
		$this->assertSame( 0, $this->countRows( 'history' ) );
		$this->assertSame( $this->defaultLockWait(), $result['lock_wait'] );
	}

	/**
	 * When 40 unlocked items take more than three seconds to record, finish should record all of them and log no time budget line.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_unlocked_work_longer_than_the_budget_is_not_cut_short(): void {
		// Arrange.
		$user = $this->asManager();
		$ids  = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$ids[] = (string) $this->makeProduct();
		}

		// Act. Each history insert at the end takes 100 ms, so the recording takes far longer than three seconds.
		$result = $this->act( 'many', 'none', $user, array_merge( array( '20' ), $ids ), array( 'BREAK' => 'slow_history' ) );

		// Assert.
		$this->assertGreaterThan( 3.5, (float) $result['finish_took'] );
		foreach ( $this->logged() as $line ) {
			$this->assertNotSame( 'time_budget', $line['reason'] ?? null );
		}
		foreach ( $ids as $id ) {
			$entries = $this->fieldEntries( 'product', (int) $id, 'regular_price' );
			$this->assertCount( 2, $entries, "Product {$id} was recorded." );
			$this->assertSame( '20', $entries[1]->newValue );
		}
	}

	/**
	 * Starts a save that waits for the start signal, locks the item from another process, then lets the save go.
	 *
	 * @param int   $user    The user who saves.
	 * @param int   $id      The product.
	 * @param float $seconds How long the other process holds the lock.
	 * @return array<string,string> What the save printed.
	 */
	private function saveWhileLocked( int $user, int $id, float $seconds ): array {
		$start  = sys_get_temp_dir() . '/rv-woo-start-' . wp_generate_password( 8, false );
		$action = $this->startAction( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'START_FILE' => $start ) );
		$this->waitForLine( $action, 'ready' );
		$holders = $this->holdLocks( array( $id ), $seconds );

		$this->release( $start );
		$result = $this->finishAction( $action );
		foreach ( $holders as $holder ) {
			$this->killWp( $holder );
		}

		return $result;
	}

	/**
	 * Starts one process for each product, each holding its lock, and waits until all of them hold it.
	 *
	 * @param list<int> $ids     The products.
	 * @param float     $seconds How long each holds its lock.
	 * @return list<array{process: resource, pipes: array<int, resource>, state: \ReusableValues\Tests\Integration\ScriptState}>
	 */
	private function holdLocks( array $ids, float $seconds ): array {
		$holders = array();
		foreach ( $ids as $id ) {
			$holders[] = $this->startWp( 'hold-lock.php', array( 'product:' . $id, (string) $seconds ) );
		}
		foreach ( $holders as $holder ) {
			$this->waitForLine( $holder, 'locked' );
		}

		return $holders;
	}

	/**
	 * Gives the lock wait time a new session starts with, which the recorder must leave as it found it.
	 */
	private function defaultLockWait(): string {
		return (string) $this->db->single( 'SELECT @@GLOBAL.innodb_lock_wait_timeout' );
	}
}

<?php
/**
 * Tests for the catch-up check.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Core\ChangeType;
use ReusableValues\RouteDetector;
use ReusableValues\Store\Actor;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\ItemKey;
use ReusableValues\WooCommerce\CatchUp;
use ReusableValues\WooCommerce\CatchUpStep;
use ReusableValues\WooCommerce\Recorder;
use ReusableValues\WooCommerce\WooCommerceSource;

// The tests make posts and edit prices directly, which is what the check exists to find.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Runs the check against products, variations and coupons whose stored values the tests change without WooCommerce's save.
 */
#[Group( 'woocommerce' )]
final class CatchUpTest extends WooCommerceTestCase {

	/**
	 * The cursor that starts the gone phase.
	 */
	private const GONE_START = 'gone:coupon:0';

	/**
	 * The check under test.
	 *
	 * @var CatchUp
	 */
	private CatchUp $catchUp;

	/**
	 * How requests arrive in this process.
	 *
	 * @var RouteDetector
	 */
	private RouteDetector $detector;

	/**
	 * The IDs of the posts made by {@see self::makeBulk()}, removed before the other cleanup.
	 *
	 * @var list<int>
	 */
	private array $bulk = array();

	/**
	 * Builds the check, with a time limit no test reaches, so that a slow computer cannot change how many calls a run takes.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->detector = new RouteDetector();
		$this->catchUp  = new CatchUp( $this->db, $this->history, new WooCommerceSource( $this->db, $wpdb ), $this->detector, 3600.0 );
	}

	/**
	 * Removes the bulk posts with one query, so that WordPress does not record 450 deletions.
	 */
	protected function tearDown(): void {
		global $wpdb;
		if ( array() !== $this->bulk ) {
			$wpdb->query( 'DELETE FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode( ',', $this->bulk ) . ')' );
			$this->bulk = array();
		}
		parent::tearDown();
	}

	// region batch

	/**
	 * When the check runs for the first time, the method should record a baseline for every product, variation and coupon, as the system, and set the finished time.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_the_first_run_records_a_baseline_for_everything(): void {
		// Arrange.
		$product   = $this->makeProduct( '10' );
		$variable  = $this->makeVariable( '12' );
		$coupon    = $this->makeCoupon( '5' );
		$before    = time();
		$system    = Actor::system( $this->detector->route() );
		$everyItem = array(
			array( 'product', $product, 'regular_price', '10' ),
			array( 'product', $variable['parent'], 'status', 'publish' ),
			array( 'variation', $variable['variation'], 'regular_price', '12' ),
			array( 'coupon', $coupon, 'amount', '5' ),
		);

		$this->assertNull( $this->catchUp->finishedAt() );

		// Act.
		$steps = $this->runAll();

		// Assert.
		$this->assertFalse( $this->anyFailed( $steps ) );
		foreach ( $everyItem as list( $source, $id, $field, $value ) ) {
			$entries = $this->fieldEntries( $source, $id, $field );
			$this->assertCount( 1, $entries, "{$source}:{$id} {$field}" );
			$this->assertSame( ChangeType::WooCommerceBaseline, $entries[0]->type );
			$this->assertSame( $value, $entries[0]->newValue );
			$this->assertSame( array( 0, 'System', $system->route ), array( $entries[0]->userId, $entries[0]->userName, $entries[0]->route ) );
		}
		$this->assertGreaterThanOrEqual( $before, $this->catchUp->finishedAt() );
		$this->assertLessThanOrEqual( time(), $this->catchUp->finishedAt() );
	}

	/**
	 * When the check has never finished, finishedAt should give null.
	 *
	 * Method under test: {@see CatchUp::finishedAt()}
	 */
	public function test_the_finished_time_is_null_until_a_run_finishes(): void {
		// Arrange.
		$this->makeProduct();

		// Act.
		$time = $this->catchUp->finishedAt();

		// Assert.
		$this->assertNull( $time );
	}

	/**
	 * When the check runs a second time with nothing changed, the method should record nothing.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_second_run_records_nothing(): void {
		// Arrange.
		$this->makeProduct();
		$this->makeCoupon();
		$this->runAll();
		$rows = $this->countRows( 'history' );

		// Act.
		$steps = $this->runAll();

		// Assert.
		$this->assertSame( $rows, $this->countRows( 'history' ) );
		$this->assertSame( 0, array_sum( array_map( static fn( CatchUpStep $step ): int => $step->recorded, $steps ) ) );
	}

	/**
	 * When a price is edited in the database, the method should record it as a catch-up change with the user unknown.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_direct_price_edit_is_recorded_with_the_user_unknown(): void {
		// Arrange.
		$id = $this->makeProduct( '10' );
		$this->runAll();
		update_post_meta( $id, '_regular_price', '25' );

		// Act.
		$steps = $this->runAll();

		// Assert.
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertCount( 2, $entries );
		$this->assertSame( ChangeType::WooCommerceCatchUp, $entries[1]->type );
		$this->assertSame( array( '10', '25' ), array( $entries[1]->oldValue, $entries[1]->newValue ) );
		$this->assertNull( $entries[1]->userId );
		$this->assertSame( '', $entries[1]->userName );
		$this->assertSame( 1, array_sum( array_map( static fn( CatchUpStep $step ): int => $step->recorded, $steps ) ) );
	}

	/**
	 * When a change is found after an earlier check finished, the method should say in the entry's reason when that check finished.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_catch_up_entry_says_when_the_previous_check_finished(): void {
		// Arrange.
		$id = $this->makeProduct( '10' );
		$this->runAll();
		$finished = $this->catchUp->finishedAt();
		$this->assertNotNull( $finished );
		update_post_meta( $id, '_regular_price', '25' );

		// Act.
		$this->runAll();

		// Assert.
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertSame( 'Previous check finished ' . gmdate( 'Y-m-d H:i', $finished ) . ' UTC', $entries[1]->reason );
	}

	/**
	 * When no check has finished before, the method should leave the reason of what it records empty.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_catch_up_entry_has_no_reason_when_no_check_finished_before(): void {
		// Arrange.
		$id = $this->makeProduct( '10' );
		$this->runAll();
		delete_option( CatchUp::FINISHED_OPTION );
		update_post_meta( $id, '_regular_price', '25' );

		// Act.
		$this->runAll();

		// Assert.
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertSame( '', $entries[1]->reason );
	}

	/**
	 * When an item was saved less than five minutes ago, the method should leave it alone, and check it once the save is older.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_an_item_saved_a_moment_ago_is_left_alone_until_the_wait_is_over(): void {
		// Arrange.
		$id  = $this->makeProduct( '10' );
		$key = new ItemKey( 'product', (string) $id );
		$this->runAll();
		update_post_meta( $id, '_regular_price', '25' );
		$this->db->update(
			'items',
			array( 'saving_at' => time() - Recorder::SAVE_WAIT + 30 ),
			array(
				'source' => 'product',
				'item'   => (string) $id,
			)
		);

		// Act.
		$this->runAll();
		$left = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->db->update(
			'items',
			array( 'saving_at' => time() - Recorder::SAVE_WAIT - 1 ),
			array(
				'source' => 'product',
				'item'   => (string) $id,
			)
		);
		$this->runAll();
		$checked = $this->fieldEntries( 'product', $id, 'regular_price' );

		// Assert.
		$this->assertCount( 1, $left );
		$this->assertCount( 2, $checked );
		$this->assertSame( '25', $this->history->latest( $key )['regular_price'] );
	}

	/**
	 * When an item in the history is gone from the site, the method should record it as deleted, once.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_an_item_that_is_gone_is_recorded_as_deleted_once(): void {
		// Arrange.
		global $wpdb;
		$id     = $this->makeProduct( '10' );
		$coupon = $this->makeCoupon( '5' );
		$this->runAll();
		$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $coupon ) );

		// Act.
		$this->runAll();
		$rows = $this->countRows( 'history' );
		$this->runAll();

		// Assert.
		$status = $this->fieldEntries( 'product', $id, 'status' );
		$this->assertCount( 2, $status );
		$this->assertSame( ChangeType::WooCommerceCatchUp, $status[1]->type );
		$this->assertSame( array( 'publish', 'deleted' ), array( $status[1]->oldValue, $status[1]->newValue ) );
		$this->assertNull( $status[1]->userId );
		$this->assertSame( array( '10', null ), array( $this->fieldEntries( 'product', $id, 'regular_price' )[1]->oldValue, $this->fieldEntries( 'product', $id, 'regular_price' )[1]->newValue ) );
		$this->assertSame( 'deleted', $this->fieldEntries( 'coupon', $coupon, 'status' )[1]->newValue );
		$this->assertSame( $rows, $this->countRows( 'history' ), 'A second run recorded the deletion again.' );
	}

	/**
	 * When a run starts in the gone phase, the method should look only at items after the cursor.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_the_gone_phase_starts_after_its_cursor(): void {
		// Arrange.
		global $wpdb;
		$first  = $this->makeProduct( '10' );
		$second = $this->makeProduct( '11' );
		$this->runAll();
		$wpdb->delete( $wpdb->posts, array( 'ID' => $first ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $second ) );

		// Act.
		$step = $this->catchUp->batch( 'gone:product:' . $first );

		// Assert.
		$this->assertSame( '', $step->next );
		$this->assertSame( 1, $step->recorded );
		$this->assertCount( 1, $this->fieldEntries( 'product', $first, 'status' ) );
		$this->assertCount( 2, $this->fieldEntries( 'product', $second, 'status' ) );
	}

	/**
	 * When an item is an auto-draft, the method should skip it.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_an_auto_draft_is_skipped(): void {
		// Arrange.
		$id = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'auto-draft',
				'post_title'  => 'Auto Draft',
			)
		);
		$this->assertPositive( $id );
		$this->forgetHistory();

		// Act.
		$steps = $this->runAll();

		// Assert.
		$this->assertSame( 0, $this->countRows( 'history' ) );
		$this->assertSame( 0, $this->countRows( 'items' ) );
		$this->assertFalse( $this->anyFailed( $steps ) );
	}

	/**
	 * When a run stops halfway, the next run should start from the beginning and finish normally.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_run_that_stops_halfway_restarts_from_the_beginning(): void {
		// Arrange.
		$ids = $this->makeBulk( 250 );
		$one = $this->catchUp->batch( '' );
		$this->assertNull( $this->catchUp->finishedAt(), 'A run that stopped halfway set the finished time.' );
		update_post_meta( $ids[0], '_regular_price', '99' );

		// Act.
		$again = $this->catchUp->batch( '' );
		$rest  = $this->catchUp->batch( $again->next );

		// Assert.
		$this->assertNotSame( '', $one->next );
		$this->assertSame( 1, $again->recorded, 'The restart did not look at the first items again.' );
		$this->assertSame( 50, $rest->recorded );
		$this->assertSame( '', $rest->next );
		$this->assertNotNull( $this->catchUp->finishedAt() );
	}

	/**
	 * When 450 items exist, the method should take three calls, and a run with no differences should take no locks.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_450_items_take_three_calls_and_no_differences_take_no_locks(): void {
		// Arrange.
		$this->makeBulk( 450 );

		// Act.
		$steps = $this->runAll();
		$locks = $this->countLockQueries( fn() => $this->runAll() );

		// Assert.
		$this->assertSame( array( 200, 200, 50 ), array_map( static fn( CatchUpStep $step ): int => $step->recorded, $steps ) );
		$this->assertSame( 0, $locks );
		$this->assertSame( 450 * 6, $this->countRows( 'history' ) );
	}

	/**
	 * When the last call ends, the method should give an empty next, and an earlier call should not.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_next_is_empty_only_when_the_run_is_done(): void {
		// Arrange.
		$this->makeBulk( 201 );

		// Act.
		$first  = $this->catchUp->batch( '' );
		$second = $this->catchUp->batch( $first->next );

		// Assert.
		$this->assertStringStartsWith( 'live:', $first->next );
		$this->assertSame( '', $second->next );
	}

	/**
	 * When a database error stops the recording of an item, the method should report that the step failed.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_database_error_is_reported(): void {
		// Arrange.
		global $wpdb;
		$this->makeProduct();
		$break = static function ( $query ) use ( $wpdb ) {
			return 0 === strpos( ltrim( (string) $query ), 'INSERT INTO `' . $wpdb->prefix . 'reusable_values_history`' ) ? 'INSERT INTO `no_such_table_for_the_test` (a) VALUES (1)' : $query;
		};
		add_filter( 'query', $break );

		// Act.
		try {
			$step = $this->catchUp->batch( '' );
		} finally {
			remove_filter( 'query', $break );
		}

		// Assert.
		$this->assertTrue( $step->failed );
		$this->assertSame( 0, $step->recorded );
		$this->assertSame( '', $step->next, 'The only batch was done, even though it failed.' );
		$this->assertSame( 0, $this->countRows( 'history' ) );
		$this->assertNull( $this->catchUp->finishedAt() );
	}

	/**
	 * When another request holds an item's lock for longer than a second, the method should leave the item for the next check and not call that a failure.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_lock_timeout_is_not_a_failure(): void {
		// Arrange.
		$id     = $this->makeProduct();
		$holder = $this->startWp( 'hold-lock.php', array( 'product:' . $id, '4' ) );
		$this->waitForLine( $holder, 'locked' );

		// Act.
		$step = $this->catchUp->batch( '' );
		$this->finishWp( $holder );

		// Assert.
		$this->assertFalse( $step->failed );
		$this->assertSame( 0, $step->recorded );
		$this->assertSame( array(), $this->entriesOf( 'product', $id ) );
		$this->assertSame( 1, array_sum( array_map( static fn( CatchUpStep $next ): int => $next->recorded, $this->runAll() ) ), 'The item was not left for the next check.' );
		$this->assertNotSame( array(), $this->entriesOf( 'product', $id ) );
	}

	/**
	 * When more than 200 items were already recorded as deleted, the method should not list them again, and should finish in one call.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_items_already_recorded_as_deleted_are_not_listed_again(): void {
		// Arrange.
		$this->makeGoneItems( 201 );
		$this->runAll();
		$rows = $this->countRows( 'history' );

		// Act.
		$step = $this->catchUp->batch( self::GONE_START );

		// Assert.
		$this->assertSame( '', $step->next, 'The deleted items were listed again.' );
		$this->assertSame( 0, $step->recorded );
		$this->assertSame( $rows, $this->countRows( 'history' ) );
	}

	/**
	 * When 201 or more items are gone, across two sources, the method should hand on a cursor that misses and repeats none of them.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_the_gone_phase_hands_on_a_cursor_across_sources(): void {
		// Arrange.
		$gone = $this->makeGoneItems( 201 );

		// Act.
		$first  = $this->catchUp->batch( self::GONE_START );
		$second = $this->catchUp->batch( $first->next );

		// Assert.
		$this->assertSame( 'gone:product:' . $gone['products'][196], $first->next );
		$this->assertSame( 200, $first->recorded );
		$this->assertSame( '', $second->next );
		$this->assertSame( 4, $second->recorded );
		foreach ( $gone['products'] as $id ) {
			$this->assertCount( 2, $this->fieldEntries( 'product', $id, 'status' ), "Product {$id} was missed or repeated." );
		}
		foreach ( $gone['coupons'] as $id ) {
			$this->assertCount( 2, $this->fieldEntries( 'coupon', $id, 'status' ), "Coupon {$id} was missed or repeated." );
		}
		$this->assertNotNull( $this->catchUp->finishedAt() );
	}

	/**
	 * When the live phase has used up its time, the method should hand over to the gone phase with the cursor that starts it.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_call_that_is_out_of_time_hands_over_to_the_gone_phase(): void {
		// Arrange.
		global $wpdb;
		$id      = $this->makeProduct( '10' );
		$catchUp = new CatchUp( $this->db, $this->history, new WooCommerceSource( $this->db, $wpdb ), $this->detector, 0.0 );

		// Act.
		$first    = $catchUp->batch( '' );
		$finished = $catchUp->finishedAt();
		$second   = $catchUp->batch( $first->next );

		// Assert.
		$this->assertSame( self::GONE_START, $first->next );
		$this->assertSame( 1, $first->recorded );
		$this->assertNull( $finished, 'The run was not finished.' );
		$this->assertSame( '', $second->next );
		$this->assertNotNull( $catchUp->finishedAt() );
		$this->assertCount( 1, $this->fieldEntries( 'product', $id, 'status' ) );
	}

	/**
	 * When a bulk read fails, the method should report the failure, keep the cursor it was given, and not set the finished time.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 *
	 * @param string $cursor   The cursor given.
	 * @param string $expected The cursor the method should give back.
	 */
	#[DataProvider( 'cursorsAfterAFailedRead' )]
	public function test_a_failed_bulk_read_keeps_the_cursor( string $cursor, string $expected ): void {
		// Arrange.
		$this->makeProduct();
		$break = static function ( $query ) {
			return 0 === strpos( ltrim( (string) $query ), 'SELECT h.source AS source' ) ? 'SELECT * FROM `no_such_table_for_the_test`' : $query;
		};
		add_filter( 'query', $break );

		// Act.
		try {
			$step = $this->catchUp->batch( $cursor );
		} finally {
			remove_filter( 'query', $break );
		}

		// Assert.
		$this->assertTrue( $step->failed );
		$this->assertSame( $expected, $step->next, 'The cursor must not become empty, which would mean the run is done.' );
		$this->assertSame( 0, $step->recorded );
		$this->assertNull( $this->catchUp->finishedAt() );
	}

	/**
	 * Gives the cursors the check is called with and the cursors it should give back after a failed read.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function cursorsAfterAFailedRead(): array {
		return array(
			'the start'     => array( '', 'live:0' ),
			'a live cursor' => array( 'live:5', 'live:5' ),
		);
	}

	// endregion batch

	// region concurrency

	/**
	 * When eight runs find the same change at the same moment, the method should record it once.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_eight_simultaneous_runs_record_a_change_once(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct( '10' );
		$this->runAll();
		update_post_meta( $id, '_regular_price', '25' );
		$start   = sys_get_temp_dir() . '/rv-woo-start-' . wp_generate_password( 8, false );
		$handles = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$handles[] = $this->startAction( 'catch-up', 'none', $user, array(), array( 'START_FILE' => $start ) );
		}
		foreach ( $handles as $handle ) {
			$this->waitForLine( $handle, 'ready' );
		}

		// Act.
		$this->release( $start );
		$recorded = 0;
		foreach ( $handles as $handle ) {
			$result    = $this->finishAction( $handle );
			$recorded += (int) $result['recorded'];
			$this->assertSame( '0', $result['failed'] );
		}

		// Assert.
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertSame( 1, $recorded );
		$this->assertCount( 2, $entries );
		$this->assertSame( ChangeType::WooCommerceCatchUp, $entries[1]->type );
	}

	/**
	 * When a check runs between someone's save and the end of their request, the method should leave the item alone so that the save keeps the person's name.
	 *
	 * Method under test: {@see CatchUp::batch()}
	 */
	public function test_a_check_during_someones_save_leaves_their_name_alone(): void {
		// Arrange.
		$user   = $this->asManager();
		$id     = $this->makeProduct( '10' );
		$action = $this->startAction( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'PAUSE_BEFORE_FINISH' => '6' ) );
		$this->waitForLine( $action, 'ready' );
		$this->waitForOutput( $action, 'acted_after=' );

		// Act.
		$this->runAll();
		$during = $this->entriesOf( 'product', $id );
		$this->finishAction( $action );

		// Assert.
		$this->assertSame( '20', $this->storedMeta( $id, '_regular_price' ) );
		foreach ( $during as $entry ) {
			$this->assertNotSame( ChangeType::WooCommerceCatchUp, $entry->type );
		}
		$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertSame( array( ChangeType::WooCommerceBaseline, ChangeType::WooCommerce ), array_map( static fn( HistoryEntry $entry ): ChangeType => $entry->type, $entries ) );
		$this->assertSame( array( $user, $this->displayName( $user ) ), array( $entries[1]->userId, $entries[1]->userName ) );
	}

	// endregion concurrency

	/**
	 * Runs the check from the start to the end.
	 *
	 * @return list<CatchUpStep>
	 */
	private function runAll(): array {
		$steps  = array();
		$cursor = '';
		for ( $calls = 0; $calls < 20; $calls++ ) {
			$step    = $this->catchUp->batch( $cursor );
			$steps[] = $step;
			$cursor  = $step->next;
			if ( '' === $cursor || $step->failed ) {
				break;
			}
		}

		return $steps;
	}

	/**
	 * Tells whether any step failed.
	 *
	 * @param list<CatchUpStep> $steps The steps.
	 */
	private function anyFailed( array $steps ): bool {
		foreach ( $steps as $step ) {
			if ( $step->failed ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Makes products straight in the database, without WordPress or WooCommerce knowing.
	 *
	 * @param int $count How many.
	 * @return list<int> Their IDs, lowest first.
	 */
	private function makeBulk( int $count ): array {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_author'           => 0,
					'post_date'             => '2026-01-01 00:00:00',
					'post_date_gmt'         => '2026-01-01 00:00:00',
					'post_content'          => '',
					'post_title'            => 'Bulk ' . $i,
					'post_excerpt'          => '',
					'post_status'           => 'publish',
					'post_name'             => 'bulk-' . $i . '-' . wp_generate_password( 6, false ),
					'post_modified'         => '2026-01-01 00:00:00',
					'post_modified_gmt'     => '2026-01-01 00:00:00',
					'post_content_filtered' => '',
					'post_type'             => 'product',
					'to_ping'               => '',
					'pinged'                => '',
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}
		$this->bulk = array_merge( $this->bulk, $ids );

		return $ids;
	}

	/**
	 * Makes products and three coupons, records them, and removes them from the site, so that they are gone.
	 *
	 * @param int $products How many products.
	 * @return array{products: list<int>, coupons: list<int>} The IDs, lowest first.
	 */
	private function makeGoneItems( int $products ): array {
		global $wpdb;
		$coupons = array( $this->makeCoupon( '5' ), $this->makeCoupon( '6' ), $this->makeCoupon( '7' ) );
		$ids     = $this->makeBulk( $products );
		$this->runAll();
		$wpdb->query( 'DELETE FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode( ',', array_merge( $ids, $coupons ) ) . ')' );

		return array(
			'products' => $ids,
			'coupons'  => $coupons,
		);
	}

	/**
	 * Counts the queries with FOR UPDATE that a piece of work sent.
	 *
	 * @param callable $work The work.
	 */
	private function countLockQueries( callable $work ): int {
		$count = 0;
		$watch = static function ( $query ) use ( &$count ) {
			if ( false !== stripos( (string) $query, 'FOR UPDATE' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $watch );
		try {
			$work();
		} finally {
			remove_filter( 'query', $watch );
		}

		return $count;
	}

	/**
	 * Waits until a started action has printed a line that starts with some text.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: \ReusableValues\Tests\Integration\ScriptState} $handle The action.
	 * @param string                                                                                                      $start  The start of the line.
	 */
	private function waitForOutput( array $handle, string $start ): void {
		$deadline = microtime( true ) + 30;
		while ( microtime( true ) < $deadline ) {
			if ( str_contains( "\n" . $this->outputSoFar( $handle ), "\n" . $start ) ) {
				return;
			}
			usleep( 50000 );
		}
		$this->fail( "The action did not print '{$start}' in time." );
	}
}

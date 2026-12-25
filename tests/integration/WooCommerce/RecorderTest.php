<?php
/**
 * Tests for recording WooCommerce price and coupon changes as they are saved.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;
use ReusableValues\RouteDetector;
use ReusableValues\Store\Db;
use ReusableValues\Store\Schema;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\WooCommerce\Recorder;
use ReusableValues\WooCommerce\WooCommerceSource;

// The tests make WordPress posts and meta directly, and call private methods to reach states a request cannot.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.AlternativeFunctions

/**
 * Each test makes one change in a process of its own, because the recorder writes when a request ends.
 */
#[Group( 'woocommerce' )]
final class RecorderTest extends WooCommerceTestCase {

	// region first change

	/**
	 * When an item with no history is saved for the first time, the recorder should write what it held before as a baseline by the system, then the change by the person.
	 *
	 * Method under test: {@see Recorder::register()}
	 *
	 * @param string $action The woo-action action.
	 * @param string $route  The route the script simulates.
	 * @param string $kind   `product`, `variation` or `coupon`.
	 * @param string $field  The history field that changes.
	 * @param string $old    The value before.
	 * @param string $new    The value after.
	 * @param string $seen   The route the entries should name.
	 */
	#[DataProvider( 'provide_first_changes' )]
	public function test_the_first_change_is_recorded_after_a_baseline( string $action, string $route, string $kind, string $field, string $old, string $new, string $seen ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- The names say what they hold.
		// Arrange.
		$user = $this->asManager();
		$id   = match ( $kind ) {
			'coupon'    => $this->makeCoupon( $old ),
			'variation' => $this->makeVariable( $old )['variation'],
			default     => $this->makeProduct( $old ),
		};

		// Act.
		$this->act( $action, $route, $user, array( (string) $id, $new ) );

		// Assert.
		$entries = $this->fieldEntries( $kind, $id, $field );
		$this->assertCount( 2, $entries );
		$this->assertSame( ChangeType::WooCommerceBaseline, $entries[0]->type );
		$this->assertSame( array( null, $old ), array( $entries[0]->oldValue, $entries[0]->newValue ) );
		$this->assertSame( ChangeType::WooCommerce, $entries[1]->type );
		$this->assertSame( array( $old, $new ), array( $entries[1]->oldValue, $entries[1]->newValue ) );
		$this->assertSame( array( $user, Route::from( $seen ) ), array( $entries[1]->userId, $entries[1]->route ) );
		$this->assertSame( $this->displayName( $user ), $entries[1]->userName );
	}

	/**
	 * Gives the ways a first change is made.
	 *
	 * @return array<string, array{string, string, string, string, string, string, string}>
	 */
	public static function provide_first_changes(): array {
		return array(
			'a product by code'              => array( 'product-code', 'none', 'product', 'regular_price', '10', '20', 'cli' ),
			'a product through edit_post()'  => array( 'product-edit-post', 'admin', 'product', 'regular_price', '10', '20', 'admin' ),
			'a product through the REST API' => array( 'product-rest', 'rest', 'product', 'regular_price', '10', '20', 'rest' ),
			'a variation by code'            => array( 'variation-code', 'none', 'variation', 'regular_price', '10', '20', 'cli' ),
			'a coupon by code'               => array( 'coupon-code', 'none', 'coupon', 'amount', '5', '8', 'cli' ),
			'a coupon through edit_post()'   => array( 'coupon-edit-post', 'admin', 'coupon', 'amount', '5', '8', 'admin' ),
		);
	}

	/**
	 * When a price is saved on each route, the recorder should write the person and the route, and a baseline by the system for that route.
	 *
	 * Method under test: {@see Recorder::register()}
	 *
	 * @param string $route    The route the script simulates.
	 * @param bool   $loggedIn Whether a person is logged in.
	 */
	#[DataProvider( 'provide_routes' )]
	public function test_the_person_and_route_are_recorded( string $route, bool $loggedIn ): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'product-code', $route, $loggedIn ? $user : 0, array( (string) $id, '20' ) );

		// Assert.
		$entries = $this->entriesOf( 'product', $id );
		$changes = array_values( array_filter( $entries, static fn( HistoryEntry $entry ): bool => ChangeType::WooCommerce === $entry->type ) );
		$this->assertNotSame( array(), $changes );
		foreach ( $changes as $entry ) {
			$this->assertSame( $loggedIn ? $user : 0, $entry->userId );
			$this->assertSame( $loggedIn ? $this->displayName( $user ) : 'System', $entry->userName );
			$this->assertSame( $route, $entry->route->value );
		}
		foreach ( $entries as $entry ) {
			if ( ChangeType::WooCommerceBaseline === $entry->type ) {
				$this->assertSame( array( 0, 'System', $route ), array( $entry->userId, $entry->userName, $entry->route->value ) );
			}
		}
	}

	/**
	 * Gives the routes the script simulates. WooCommerce's background queue is the scheduled route.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function provide_routes(): array {
		return array(
			'rest'      => array( 'rest', true ),
			'admin'     => array( 'admin', true ),
			'scheduled' => array( 'scheduled', false ),
		);
	}

	/**
	 * When the edit screen sets a sale price and a sale window, the recorder should write the price and both dates with their old and new values.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_sale_price_and_its_dates_are_recorded(): void {
		// Arrange.
		$id   = $this->makeProduct();
		$user = $this->asManager();

		// Act.
		$this->act( 'product-edit-sale', 'admin', $user, array( (string) $id ) );

		// Assert.
		$expected = array(
			'sale_price' => '8',
			'sale_start' => (string) gmmktime( 0, 0, 0, 1, 1, 2030 ),
			'sale_end'   => (string) gmmktime( 23, 59, 59, 2, 1, 2030 ),
		);
		foreach ( $expected as $field => $value ) {
			$entries = $this->fieldEntries( 'product', $id, $field );
			$this->assertCount( 2, $entries, "{$field} has its baseline and its change." );
			$this->assertSame( ChangeType::WooCommerce, $entries[1]->type );
			$this->assertSame( '', $entries[1]->oldValue );
			$this->assertSame( $value, $entries[1]->newValue );
		}
	}

	// endregion first change

	// region status changes

	/**
	 * When a product is moved to the trash, the recorder should write its old and new status.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_trashing_a_product_is_recorded(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'trash', 'admin', $user, array( (string) $id ) );

		// Assert.
		$this->assertSame( array( 'publish', 'publish', 'trash' ), $this->statuses( 'product', $id ) );
	}

	/**
	 * When a draft product comes back from the trash, the recorder should write the change from trash to draft.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_restoring_a_product_from_the_trash_is_recorded(): void {
		// Arrange. WooCommerce restores a product to the status it had; a draft shows that the plugin records the change from the trash.
		$user = $this->asManager();
		$id   = $this->makeProduct( '10', 'draft' );
		wp_trash_post( $id );
		$this->forgetHistory();

		// Act.
		$this->act( 'untrash', 'admin', $user, array( (string) $id ) );

		// Assert.
		$this->assertSame( array( 'trash', 'trash', 'draft' ), $this->statuses( 'product', $id ) );
	}

	/**
	 * When a product is deleted for good, the recorder should write its status as deleted and every other field as none.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_deleting_a_product_is_recorded_as_deleted(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'delete', 'admin', $user, array( (string) $id ) );

		// Assert.
		$this->assertSame( array( 'publish', 'publish', Recorder::GONE ), $this->statuses( 'product', $id ) );
		foreach ( WooCommerceSource::PRODUCT_FIELDS as $field ) {
			if ( 'status' !== $field ) {
				$last = $this->fieldEntries( 'product', $id, $field );
				$this->assertNull( $last[ count( $last ) - 1 ]->newValue, $field );
			}
		}
	}

	/**
	 * When a coupon is deleted for good, the recorder should write its status as deleted.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_deleting_a_coupon_is_recorded_as_deleted(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeCoupon();

		// Act.
		$this->act( 'delete', 'admin', $user, array( (string) $id ) );

		// Assert.
		$this->assertSame( array( 'publish', 'publish', Recorder::GONE ), $this->statuses( 'coupon', $id ) );
		$this->assertNull( $this->fieldEntries( 'coupon', $id, 'amount' )[1]->newValue );
	}

	/**
	 * When a scheduled product is published by WordPress, the recorder should write the change from future to publish by the system.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_scheduled_publication_is_recorded(): void {
		// Arrange.
		$id = wp_insert_post(
			array(
				'post_type'     => 'product',
				'post_title'    => 'Coming soon',
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		update_post_meta( $id, '_regular_price', '10' );
		update_post_meta( $id, '_price', '10' );
		$this->forgetHistory();

		// Act.
		$this->act( 'publish-scheduled', 'scheduled', 0, array( (string) $id ) );

		// Assert.
		$this->assertSame( array( 'future', 'future', 'publish' ), $this->statuses( 'product', $id ) );
		$last = $this->fieldEntries( 'product', $id, 'status' )[1];
		$this->assertSame( array( 0, 'System', Route::Scheduled ), array( $last->userId, $last->userName, $last->route ) );
	}

	/**
	 * When a scheduled sale starts, the recorder should write the current price changing from the regular price to the sale price.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_sale_that_starts_is_recorded(): void {
		// Arrange.
		$id = $this->makeProduct();
		update_post_meta( $id, '_sale_price', '8' );
		update_post_meta( $id, '_sale_price_dates_from', (string) ( time() - HOUR_IN_SECONDS ) );
		update_post_meta( $id, '_sale_price_dates_to', (string) ( time() + DAY_IN_SECONDS ) );
		$this->forgetHistory();

		// Act.
		$this->act( 'sale-starts', 'scheduled', 0 );

		// Assert.
		$prices = $this->fieldEntries( 'product', $id, 'current_price' );
		$this->assertCount( 2, $prices );
		$this->assertSame( array( '10', '8' ), array( $prices[1]->oldValue, $prices[1]->newValue ) );
		$this->assertSame( ChangeType::WooCommerce, $prices[1]->type );
	}

	/**
	 * When a product changes to variable, the recorder should write its prices as none.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_product_changed_to_variable_has_its_prices_recorded_as_none(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'to-variable', 'admin', $user, array( (string) $id ) );

		// Assert.
		$prices = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertCount( 2, $prices );
		$this->assertSame( array( '10', null ), array( $prices[1]->oldValue, $prices[1]->newValue ) );
	}

	/**
	 * When a variable product is saved, the recorder should write only its status, because a variation holds the prices.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_variable_product_records_only_its_status(): void {
		// Arrange.
		$user  = $this->asManager();
		$ids   = $this->makeVariable();
		$title = 'Renamed';
		wp_update_post(
			array(
				'ID'         => $ids['parent'],
				'post_title' => $title,
			)
		);
		$this->forgetHistory();

		// Act.
		$this->act( 'to-variable', 'admin', $user, array( (string) $ids['parent'] ) );

		// Assert.
		$fields = array_unique( array_map( static fn( HistoryEntry $entry ): string => $entry->field, $this->entriesOf( 'product', $ids['parent'] ) ) );
		$this->assertSame( array( 'status' ), array_values( $fields ) );
	}

	// endregion status changes

	// region parents

	/**
	 * When a variation's price changes, the recorder should add no price entry for its parent.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_variation_price_adds_nothing_for_its_parent(): void {
		// Arrange.
		$user = $this->asManager();
		$ids  = $this->makeVariable();

		// Act.
		$this->act( 'variation-code', 'none', $user, array( (string) $ids['variation'], '20' ) );

		// Assert.
		$this->assertCount( 2, $this->fieldEntries( 'variation', $ids['variation'], 'regular_price' ) );
		foreach ( $this->entriesOf( 'product', $ids['parent'] ) as $entry ) {
			$this->assertSame( 'status', $entry->field );
		}
	}

	/**
	 * When a grouped product's child changes price, the recorder should add no entry for the parent.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_child_price_adds_nothing_for_its_grouped_parent(): void {
		// Arrange.
		$user = $this->asManager();
		$ids  = $this->makeGrouped();

		// Act.
		$this->act( 'product-code', 'none', $user, array( (string) $ids['child'], '20' ) );

		// Assert.
		$this->assertCount( 2, $this->fieldEntries( 'product', $ids['child'], 'regular_price' ) );
		foreach ( $this->entriesOf( 'product', $ids['parent'] ) as $entry ) {
			$this->assertSame( 'status', $entry->field );
		}
	}

	// endregion parents

	// region new items

	/**
	 * When a product is made from an auto-draft, the recorder should write only baselines, with no blank first entry.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_new_product_from_an_auto_draft_has_only_baseline_entries(): void {
		// Arrange.
		$user = $this->asManager();

		// Act.
		$output = $this->act( 'create-from-auto-draft', 'admin', $user, array( '15' ) );

		// Assert.
		$entries = $this->entriesOf( 'product', $output['id'] );
		$this->assertNotSame( array(), $entries );
		foreach ( $entries as $entry ) {
			$this->assertSame( ChangeType::WooCommerceBaseline, $entry->type );
			$this->assertNull( $entry->oldValue );
			$this->assertNotSame( 'auto-draft', $entry->newValue );
		}
		$this->assertSame( '15', $this->fieldEntries( 'product', $output['id'], 'regular_price' )[0]->newValue );
		$this->assertSame( 'publish', $this->fieldEntries( 'product', $output['id'], 'status' )[0]->newValue );
	}

	/**
	 * When Add New is opened and left, the recorder should write nothing.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_opening_add_new_records_nothing(): void {
		// Arrange.
		$user = $this->asManager();

		// Act.
		$this->act( 'open-add-new', 'admin', $user );

		// Assert.
		$this->assertSame( 0, $this->countRows( 'history' ) );
	}

	/**
	 * When a product is made by code, the recorder should write its values as baselines by the system.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_new_product_made_by_code_is_noted(): void {
		// Arrange.
		$user = $this->asManager();

		// Act.
		$output = $this->act( 'create-product', 'none', $user, array( '12' ) );

		// Assert.
		$entries = $this->entriesOf( 'product', $output['id'] );
		$this->assertNotSame( array(), $entries );
		foreach ( $entries as $entry ) {
			$this->assertSame( array( ChangeType::WooCommerceBaseline, 0, 'System' ), array( $entry->type, $entry->userId, $entry->userName ) );
		}
		$this->assertSame( '12', $this->fieldEntries( 'product', $output['id'], 'regular_price' )[0]->newValue );
	}

	// endregion new items

	// region what is not recorded

	/**
	 * When a price is set to a placeholder and replaced in the same request, the recorder should never record the placeholder.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_placeholder_price_replaced_in_the_same_request_is_never_recorded(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'placeholder', 'none', $user, array( (string) $id ) );

		// Assert.
		$prices = $this->fieldEntries( 'product', $id, 'regular_price' );
		$this->assertSame( array( '10', '30' ), array( $prices[1]->oldValue, $prices[1]->newValue ) );
		foreach ( $this->entriesOf( 'product', $id ) as $entry ) {
			$this->assertStringNotContainsString( '999999999999999', (string) $entry->oldValue . (string) $entry->newValue );
		}
	}

	/**
	 * When only the stock changes, the recorder should create no item row, no entry and no saving time.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_stock_only_save_costs_nothing(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'stock', 'none', $user, array( (string) $id ) );

		// Assert.
		$this->assertSame( 0, $this->countRows( 'items' ) );
		$this->assertSame( 0, $this->countRows( 'history' ) );
	}

	/**
	 * When a page is saved, the recorder should write no item row.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_saving_a_page_writes_no_item_row(): void {
		// Arrange.
		$user = $this->asManager();
		$page = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'A page',
				'post_status' => 'publish',
			)
		);
		$this->forgetHistory();

		// Act.
		$this->act( 'page', 'admin', $user, array( (string) $page ) );

		// Assert.
		$this->assertSame( 0, $this->countRows( 'items' ) );
		$this->assertSame( 0, $this->countRows( 'history' ) );
	}

	/**
	 * When a price is edited directly in the database, the recorder should record nothing, because the catch-up check finds it.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_direct_meta_edit_records_nothing(): void {
		// Arrange.
		$id = $this->makeProduct();

		// Act.
		$this->act( 'meta-edit', 'none', 0, array( (string) $id, '99' ) );

		// Assert.
		$this->assertSame( '99', $this->storedMeta( $id, '_regular_price' ) );
		$this->assertSame( 0, $this->countRows( 'history' ) );
		$this->assertSame( 0, $this->countRows( 'items' ) );
	}

	/**
	 * When a legacy coupon holds only an expiry date, the recorder should baseline the converted timestamp and not count a later save of the same expiry as a change.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_a_legacy_expiry_date_is_not_a_false_change(): void {
		// Arrange. The site is set far from UTC, because WooCommerce reads the date in the site's time zone.
		$zone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/New_York' );
		$id = wp_insert_post(
			array(
				'post_type'   => 'shop_coupon',
				'post_title'  => 'LEGACY',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $id, 'discount_type', 'fixed_cart' );
		update_post_meta( $id, 'coupon_amount', '5' );
		update_post_meta( $id, 'expiry_date', '2030-06-15' );
		$this->forgetHistory();
		$this->asManager();

		// Act.
		try {
			$this->act( 'coupon-touch-expiry', 'none', get_current_user_id(), array( (string) $id ) );
		} finally {
			update_option( 'timezone_string', $zone );
		}

		// Assert. Local midnight in New York is 04:00 UTC in June.
		$expires = $this->fieldEntries( 'coupon', $id, 'expires' );
		$this->assertCount( 1, $expires );
		$this->assertSame( (string) gmmktime( 4, 0, 0, 6, 15, 2030 ), $expires[0]->newValue );
		$this->assertNotNull( $this->storedMeta( $id, 'date_expires' ), 'The save wrote the new meta row.' );
		foreach ( $this->entriesOf( 'coupon', $id ) as $entry ) {
			$this->assertSame( ChangeType::WooCommerceBaseline, $entry->type );
		}
	}

	// endregion what is not recorded

	// region failures

	/**
	 * When the history table is gone, the save should still succeed and the reason should be logged.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_a_missing_history_table_does_not_stop_the_save(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		try {
			$this->act( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'BREAK' => 'missing_table' ) );
		} finally {
			$this->installTables();
		}

		// Assert.
		$this->assertSame( '20', $this->storedMeta( $id, '_regular_price' ) );
		$this->assertCount( 2, $this->failuresOf( 'write_failed', $id ), 'Db::locked() logs each failed attempt, with the item: the baseline at the start and the recording at the end.' );
		$this->assertNotContains( 'not_saved', array_column( $this->logged(), 'reason' ) );
	}

	/**
	 * When the tables are missing from the start, the recorder should log it once and write nothing.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_missing_tables_are_logged_once(): void {
		// Arrange. A recorder of its own, with a schema that has not remembered an earlier answer.
		global $wpdb;
		$db       = new Db( $wpdb );
		$first    = $this->makeProduct();
		$second   = $this->makeProduct();
		$recorder = new Recorder( $db, $this->history, new Schema( $db ), new WooCommerceSource( $db, $wpdb ), new RouteDetector() );
		$db->run( 'DROP TABLE %i', $db->table( 'history' ) );
		$file     = (string) tempnam( sys_get_temp_dir(), 'rvlog' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back below.

		// Act.
		try {
			$begin = new \ReflectionMethod( $recorder, 'begin' );
			$begin->invoke( $recorder, $first );
			$begin->invoke( $recorder, $second );
			$recorder->finish();
		} finally {
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back.
			$this->installTables();
		}
		$text = (string) file_get_contents( $file );
		unlink( $file );

		// Assert.
		$this->assertSame( 1, substr_count( $text, 'tables_missing' ), $text );
		$this->assertSame( 1, substr_count( $text, 'reusable_values ' ), $text );
	}

	/**
	 * When the history's inserts fail, the save should still succeed and the reason should be logged.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_failing_inserts_do_not_stop_the_save(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'BREAK' => 'history_insert' ) );

		// Assert.
		$this->assertSame( '20', $this->storedMeta( $id, '_regular_price' ) );
		$this->assertSame( 0, $this->countRows( 'history' ) );
		$this->assertCount( 2, $this->failuresOf( 'write_failed', $id ), 'Db::locked() logs each failed attempt, with the item: the baseline at the start and the recording at the end.' );
		$this->assertNotContains( 'not_saved', array_column( $this->logged(), 'reason' ) );
	}

	/**
	 * When WooCommerce has a transaction open, the recorder should not commit it, so that rolling back undoes the caller's work.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_an_open_transaction_is_not_committed(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'transaction-rollback', 'none', $user, array( (string) $id, '20' ) );

		// Assert.
		$this->assertSame( '10', $this->storedMeta( $id, '_regular_price' ) );
		foreach ( $this->entriesOf( 'product', $id ) as $entry ) {
			$this->assertSame( ChangeType::WooCommerceBaseline, $entry->type );
			$this->assertNotSame( '20', $entry->newValue );
		}
		$reasons = array();
		foreach ( $this->logged() as $line ) {
			if ( 'lock_failed' === $line['event'] ) {
				$reasons[] = $line['reason'] ?? '';
			}
		}
		$this->assertSame( array( 'transaction_open' ), $reasons, 'Db::locked() logs the cause once.' );
	}

	/**
	 * When a before-save hook cannot even look at the object, the save should go on and the reason should be logged with the hook's name.
	 *
	 * Method under test: {@see Recorder::register()}
	 *
	 * @param non-empty-string $hook The hook the recorder listens to.
	 * @param string           $kind `product` or `coupon`.
	 */
	#[DataProvider( 'provide_before_save_hooks' )]
	public function test_a_before_save_hook_that_fails_does_not_stop_the_save( string $hook, string $kind ): void {
		// Arrange. An object whose changes cannot be read, as if a filter or a later change threw there.
		$object = 'coupon' === $kind
			? new class() extends \WC_Coupon {
				/**
				 * Always fails.
				 *
				 * @return never
				 * @throws \RuntimeException Always.
				 */
				public function get_changes() {
					throw new \RuntimeException( 'Broken for the test.' );
				}
			}
			: new class() extends \WC_Product_Simple {
				/**
				 * Always fails.
				 *
				 * @return never
				 * @throws \RuntimeException Always.
				 */
				public function get_changes() {
					throw new \RuntimeException( 'Broken for the test.' );
				}
			};

		// Act.
		$lines = $this->capturedLog(
			static function () use ( $hook, $object ): void {
				do_action( $hook, $object ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- A WooCommerce hook.
			}
		);

		// Assert.
		$this->assertContains(
			array(
				'event'   => 'recorder_skipped',
				'reason'  => 'error',
				'where'   => $hook,
				'message' => 'Broken for the test.',
			),
			$lines
		);
	}

	/**
	 * Gives the before-save hooks the recorder listens to and the kind of object each gets.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provide_before_save_hooks(): array {
		return array(
			'a product' => array( 'woocommerce_before_product_object_save', 'product' ),
			'a coupon'  => array( 'woocommerce_before_data_object_save', 'coupon' ),
		);
	}

	/**
	 * When reading the saved post fails in an after-save hook, the save should succeed and the reason should be logged with the hook's name.
	 *
	 * Method under test: {@see Recorder::register()}
	 *
	 * @param string $action The script action that saves the object.
	 * @param string $hook   The after-save hook the recorder listens to.
	 * @param string $kind   `product` or `coupon`.
	 * @param string $field  The field the action changes.
	 */
	#[DataProvider( 'provide_after_save_hooks' )]
	public function test_an_after_save_hook_that_fails_does_not_stop_the_save( string $action, string $hook, string $kind, string $field ): void {
		// Arrange.
		$user = $this->asManager();
		$id   = 'coupon' === $kind ? $this->makeCoupon( '5' ) : $this->makeProduct();

		// Act.
		$this->act( $action, 'none', $user, array( (string) $id, '20' ), array( 'BREAK' => 'throw_after_save' ) );

		// Assert.
		$this->assertSame( '20', 'coupon' === $kind ? $this->storedMeta( $id, 'coupon_amount' ) : $this->storedMeta( $id, '_regular_price' ), "The {$field} was saved." );
		$this->assertContains(
			array(
				'event'   => 'recorder_skipped',
				'reason'  => 'error',
				'where'   => $hook,
				'message' => 'Broken for the test.',
			),
			$this->logged()
		);
	}

	/**
	 * Gives the after-save hooks the recorder listens to, with an action that saves an object they fire for.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function provide_after_save_hooks(): array {
		return array(
			'a product' => array( 'product-code', 'woocommerce_after_product_object_save', 'product', 'regular price' ),
			'a coupon'  => array( 'coupon-code', 'woocommerce_after_data_object_save', 'coupon', 'amount' ),
		);
	}

	/**
	 * When recording one item fails with an error that is not the database's, the others should still be recorded and the log should name the item as text.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_an_unexpected_error_for_one_item_does_not_lose_the_others(): void {
		// Arrange.
		$user = $this->asManager();
		$ids  = array( $this->makeProduct(), $this->makeProduct(), $this->makeProduct() );

		// Act. The first item saved is the one whose recording fails.
		$this->act( 'many', 'none', $user, array_merge( array( '20' ), array_map( 'strval', $ids ) ), array( 'BREAK' => 'throw_first_record' ) );

		// Assert.
		$this->assertContains(
			array(
				'event'   => 'recorder_skipped',
				'reason'  => 'error',
				'where'   => 'finish',
				'item'    => 'product:' . $ids[0],
				'message' => 'Broken for the test.',
			),
			$this->logged()
		);
		$this->assertSame( array( '10' ), array_map( static fn( HistoryEntry $entry ): ?string => $entry->newValue, $this->fieldEntries( 'product', $ids[0], 'regular_price' ) ), 'The failed item has its baseline only.' );
		foreach ( array( $ids[1], $ids[2] ) as $id ) {
			$entries = $this->fieldEntries( 'product', $id, 'regular_price' );
			$this->assertSame( '20', end( $entries )->newValue ?? null, "Product {$id} was recorded." );
		}
	}

	/**
	 * When noting that a save began fails, the log should name the item as text, as the line from the end of the request does.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_an_error_when_a_save_begins_names_the_item_as_text(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'BREAK' => 'throw_in_begin' ) );

		// Assert.
		$this->assertSame( '20', $this->storedMeta( $id, '_regular_price' ) );
		$this->assertContains(
			array(
				'event'   => 'recorder_skipped',
				'reason'  => 'error',
				'where'   => 'begin',
				'item'    => 'product:' . $id,
				'message' => 'Broken for the test.',
			),
			$this->logged()
		);
	}

	/**
	 * When other code leaves a transaction open as the request ends, the recorder should not commit it and the log should give the reason.
	 *
	 * Method under test: {@see Recorder::finish()}
	 */
	public function test_a_transaction_left_open_at_the_end_is_not_committed(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$this->act( 'product-code', 'none', $user, array( (string) $id, '20' ), array( 'BREAK' => 'open_transaction' ) );

		// Assert.
		$this->assertSame( '20', $this->storedMeta( $id, '_regular_price' ) );
		$refused = array_values( array_filter( $this->logged(), static fn( array $line ): bool => 'lock_failed' === ( $line['event'] ?? '' ) ) );
		$this->assertCount( 1, $refused );
		$this->assertSame( 'transaction_open', $refused[0]['reason'] );
		$this->assertSame( array( 'product:' . $id ), $refused[0]['items'] );
		$this->assertSame( array( '10' ), array_map( static fn( HistoryEntry $entry ): ?string => $entry->newValue, $this->fieldEntries( 'product', $id, 'regular_price' ) ), 'Only the baseline was written.' );
	}

	// endregion failures

	/**
	 * Runs some code and gives the plugin's log lines it wrote, as lists of fields.
	 *
	 * @param callable():void $work The code.
	 * @return list<array<string,mixed>>
	 */
	private function capturedLog( callable $work ): array {
		$file     = (string) tempnam( sys_get_temp_dir(), 'rvlog' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back below.
		try {
			$work();
		} finally {
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back.
		}
		$lines = array();
		foreach ( explode( "\n", (string) file_get_contents( $file ) ) as $line ) {
			$at = strpos( $line, 'reusable_values {' );
			if ( false !== $at ) {
				$lines[] = (array) json_decode( substr( $line, $at + strlen( 'reusable_values ' ) ), true );
			}
		}
		unlink( $file );

		return $lines;
	}

	/**
	 * Lists the logged lines of one event that name a product.
	 *
	 * @param string $event The event name.
	 * @param int    $id    The product ID.
	 * @return list<array<string,mixed>>
	 */
	private function failuresOf( string $event, int $id ): array {
		return array_values(
			array_filter(
				$this->logged(),
				static fn( array $line ): bool => ( $line['event'] ?? '' ) === $event && in_array( 'product:' . $id, (array) ( $line['items'] ?? array() ), true )
			)
		);
	}

	// region announcement

	/**
	 * When a save is recorded, reusable_values_changed should fire once with the changes.
	 *
	 * Method under test: {@see Recorder::register()}
	 */
	public function test_the_changed_action_fires_once_with_the_changes(): void {
		// Arrange.
		$user = $this->asManager();
		$id   = $this->makeProduct();

		// Act.
		$handle = $this->startAction( 'product-code', 'none', $user, array( (string) $id, '20' ) );
		$output = $this->finishWp( $handle );

		// Assert.
		preg_match_all( '/^announced=(.*)$/m', $output, $found );
		$this->assertCount( 1, $found[1] );
		$changes = (array) json_decode( $found[1][0], true );
		$this->assertContains(
			array(
				'source'      => 'product',
				'item'        => (string) $id,
				'field'       => 'regular_price',
				'old'         => '10',
				'new'         => '20',
				'change_type' => 'WooCommerce',
			),
			$changes
		);
	}

	// endregion announcement

	/**
	 * Gives the old and new status of an item: the baseline's new value, then the last entry's old and new values.
	 *
	 * @param string $source `product` or `coupon`.
	 * @param int    $id     The post's ID.
	 * @return array{0:?string,1:?string,2:?string} Baseline status, old status and new status of the last change.
	 */
	private function statuses( string $source, int $id ): array {
		$entries = $this->fieldEntries( $source, $id, 'status' );
		$last    = $entries[ count( $entries ) - 1 ];
		return array( $entries[0]->newValue, $last->oldValue, $last->newValue );
	}
}

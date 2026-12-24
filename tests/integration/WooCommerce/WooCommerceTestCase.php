<?php
/**
 * Shared helpers for the tests that need WooCommerce.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\WooCommerce;

use ReusableValues\ChangeLog;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Tests\Integration\IntegrationTestCase;

// The tests read and empty the plugin's tables, and WordPress's own, directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Makes products, variations and coupons without leaving history behind, runs actions in their own processes, and reads the history.
 *
 * The plugin records in every process that has it, this one too. A fixture is made as a new item, which the recorder
 * only notes, and the tables are emptied afterwards, so each test starts with no history.
 */
abstract class WooCommerceTestCase extends IntegrationTestCase {

	/**
	 * The database.
	 *
	 * @var Db
	 */
	protected Db $db;

	/**
	 * The history.
	 *
	 * @var History
	 */
	protected History $history;

	/**
	 * The file the script's log lines go to.
	 *
	 * @var string
	 */
	private string $log_file = '';

	/**
	 * Builds the objects, makes sure the tables exist and empties them again after the cleanup of earlier tests.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$this->db      = new Db( $wpdb );
		$this->history = new History( $this->db, new ChangeLog() );
		$this->forgetHistory();
		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'rvwoo' );
	}

	/**
	 * Removes the products, then empties the tables, so that the recorder's notes about the removal do not reach other tests.
	 */
	protected function tearDown(): void {
		$this->installTables();
		$this->removeTestPosts();
		$this->forgetHistory();
		if ( file_exists( $this->log_file ) ) {
			unlink( $this->log_file );
		}
		parent::tearDown();
	}

	/**
	 * Empties the history and the item rows.
	 */
	protected function forgetHistory(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $this->db->table( 'history' ) ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $this->db->table( 'items' ) ) );
	}

	/**
	 * Makes a simple product and gives its ID.
	 *
	 * @param string $price  The regular price.
	 * @param string $status The status.
	 * @return positive-int
	 */
	protected function makeProduct( string $price = '10', string $status = 'publish' ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Product ' . wp_generate_password( 6, false ) );
		$product->set_regular_price( $price );
		$product->set_status( $status );
		$id = $product->save();
		$this->assertPositive( $id );
		$this->forgetHistory();

		return $id;
	}

	/**
	 * Makes a variable product with one variation.
	 *
	 * @param string $price The variation's regular price.
	 * @return array{parent: positive-int, variation: positive-int}
	 */
	protected function makeVariable( string $price = '10' ): array {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable ' . wp_generate_password( 6, false ) );
		$parent->set_status( 'publish' );
		$parent_id = $parent->save();
		$this->assertPositive( $parent_id );

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_regular_price( $price );
		$variation->set_status( 'publish' );
		$variation_id = $variation->save();
		$this->assertPositive( $variation_id );
		$this->forgetHistory();

		return array(
			'parent'    => $parent_id,
			'variation' => $variation_id,
		);
	}

	/**
	 * Makes a grouped product with one child.
	 *
	 * @param string $price The child's regular price.
	 * @return array{parent: positive-int, child: positive-int}
	 */
	protected function makeGrouped( string $price = '10' ): array {
		$child_id = $this->makeProduct( $price );
		$parent   = new \WC_Product_Grouped();
		$parent->set_name( 'Grouped ' . wp_generate_password( 6, false ) );
		$parent->set_status( 'publish' );
		$parent->set_children( array( $child_id ) );
		$parent_id = $parent->save();
		$this->assertPositive( $parent_id );
		$this->forgetHistory();

		return array(
			'parent' => $parent_id,
			'child'  => $child_id,
		);
	}

	/**
	 * Makes a coupon and gives its ID.
	 *
	 * @param string $amount The amount.
	 * @param string $status The status.
	 * @param string $type   The discount type.
	 * @return positive-int
	 */
	protected function makeCoupon( string $amount = '5', string $status = 'publish', string $type = 'fixed_cart' ): int {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'CODE' . strtoupper( wp_generate_password( 6, false ) ) );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->set_status( $status );
		$id = $coupon->save();
		$this->assertPositive( $id );
		$this->forgetHistory();

		return $id;
	}

	/**
	 * Gives the visible text of some HTML.
	 *
	 * @param string $html The HTML.
	 */
	protected function text( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Fails unless the ID is a real post's.
	 *
	 * @param int $id The ID.
	 * @phpstan-assert positive-int $id
	 */
	protected function assertPositive( int $id ): void {
		if ( $id <= 0 ) {
			$this->fail( 'WooCommerce did not save the fixture.' );
		}
	}

	/**
	 * Gives a user's display name.
	 *
	 * @param int $id The user's ID.
	 */
	protected function displayName( int $id ): string {
		$user = get_userdata( $id );
		if ( false === $user ) {
			$this->fail( 'No such user.' );
		}

		return $user->display_name;
	}

	/**
	 * Gives the history of one item, oldest entry first.
	 *
	 * @param string     $source `product`, `variation` or `coupon`.
	 * @param int|string $item   The post's ID.
	 * @return list<HistoryEntry>
	 */
	protected function entriesOf( string $source, int|string $item ): array {
		return array_reverse( $this->history->page( new HistoryQuery( array( $source ), (string) $item ), 1000 ) );
	}

	/**
	 * Gives the entries of one field of an item, oldest first.
	 *
	 * @param string     $source `product`, `variation` or `coupon`.
	 * @param int|string $item   The post's ID.
	 * @param string     $field  The field.
	 * @return list<HistoryEntry>
	 */
	protected function fieldEntries( string $source, int|string $item, string $field ): array {
		return array_values( array_filter( $this->entriesOf( $source, $item ), static fn( HistoryEntry $entry ): bool => $entry->field === $field ) );
	}

	/**
	 * Counts the rows of one of the plugin's tables.
	 *
	 * @param string $which `history` or `items`.
	 */
	protected function countRows( string $which ): int {
		return (int) $this->db->single( 'SELECT COUNT(*) FROM %i', $this->db->table( $which ) );
	}

	/**
	 * Gives one stored meta value, read from the database and not from a cache.
	 *
	 * @param int    $id  The post's ID.
	 * @param string $key The meta key.
	 */
	protected function storedMeta( int $id, string $key ): ?string {
		global $wpdb;
		return $this->db->single( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1', $wpdb->postmeta, $id, $key );
	}

	/**
	 * Runs `woo-action.php` to the end.
	 *
	 * @param string               $action The action.
	 * @param string               $route  `none`, `rest`, `admin` or `scheduled`.
	 * @param int                  $user   The user's ID, or 0.
	 * @param list<string>         $args   The action's own arguments.
	 * @param array<string,string> $env    Environment values for the process.
	 * @return array<string,string> What the script printed as `key=value` lines. The last line of a key wins.
	 */
	protected function act( string $action, string $route, int $user, array $args = array(), array $env = array() ): array {
		$handle = $this->startAction( $action, $route, $user, $args, $env );
		return $this->finishAction( $handle );
	}

	/**
	 * Starts `woo-action.php` and returns at once.
	 *
	 * @param string               $action The action.
	 * @param string               $route  `none`, `rest`, `admin` or `scheduled`.
	 * @param int                  $user   The user's ID, or 0.
	 * @param list<string>         $args   The action's own arguments.
	 * @param array<string,string> $env    Environment values for the process.
	 * @return array{process: resource, pipes: array<int, resource>, state: \ReusableValues\Tests\Integration\ScriptState}
	 */
	protected function startAction( string $action, string $route, int $user, array $args = array(), array $env = array() ): array {
		return $this->startWp(
			'woo-action.php',
			array_merge( array( $action, $route, (string) $user ), $args ),
			array_merge( array( 'LOG_FILE' => $this->log_file ), $env )
		);
	}

	/**
	 * Waits for a started action and parses what it printed.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: \ReusableValues\Tests\Integration\ScriptState} $handle From {@see self::startAction()}.
	 * @return array<string,string>
	 */
	protected function finishAction( array $handle ): array {
		$output = $this->finishWp( $handle );
		$this->assertStringStartsWith( 'ready', $output, $this->errorsOf( $handle ) );
		$this->assertSame( 0, $this->exitCodeOf( $handle ), $output . $this->errorsOf( $handle ) );
		wp_cache_flush();
		$parsed = $this->parse( $output );
		$this->assertArrayHasKey( 'acted_after', $parsed, 'The action ended before it finished. Output: ' . $output . ' Errors: ' . $this->errorsOf( $handle ) );

		return $parsed;
	}

	/**
	 * Parses `key=value` lines. The last line of a key wins.
	 *
	 * @param string $output What a script printed.
	 * @return array<string,string>
	 */
	protected function parse( string $output ): array {
		$out = array();
		foreach ( explode( "\n", $output ) as $line ) {
			if ( 1 === preg_match( '/^([a-z_]+)=(.*)$/', $line, $found ) ) {
				$out[ $found[1] ] = $found[2];
			}
		}

		return $out;
	}

	/**
	 * Gives the plugin's log lines the actions wrote, as lists of fields.
	 *
	 * @return list<array<string,mixed>>
	 */
	protected function logged(): array {
		$lines = array();
		foreach ( explode( "\n", (string) file_get_contents( $this->log_file ) ) as $line ) {
			$at = strpos( $line, 'reusable_values {' );
			if ( false !== $at ) {
				$lines[] = (array) json_decode( substr( $line, $at + strlen( 'reusable_values ' ) ), true );
			}
		}

		return $lines;
	}
}

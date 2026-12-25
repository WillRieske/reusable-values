<?php
/**
 * Helpers that put history entries and store items in place for the admin tests.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\ChangeLog;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;

// The tests write history rows and read posts directly, to control the time and the person of an entry.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Writes entries with a chosen time, person and route, which {@see History::append()} would not allow, and makes store items.
 *
 * @phpstan-require-extends AdminTestCase
 */
trait HistoryFixtures {

	/**
	 * Writes one history entry directly.
	 *
	 * @param string      $source   The history source.
	 * @param string      $item     The item.
	 * @param string      $field    The field.
	 * @param string|null $before   The old text, or null for none.
	 * @param string|null $after    The new text, or null for none.
	 * @param string      $type     The change type's code.
	 * @param int|null    $userId   The user's ID, 0 for the system, null for unknown.
	 * @param string      $userName The user's name as saved.
	 * @param string      $at       The time in UTC.
	 * @param string      $reason   The reason.
	 * @param int|null    $restore  The restore number.
	 * @param string|null $file     The backup file's name.
	 * @param string      $route    The route's code.
	 * @return int The entry's ID.
	 */
	protected function entry(
		string $source,
		string $item,
		string $field,
		?string $before,
		?string $after,
		string $type = 'Edit',
		?int $userId = 0,
		string $userName = '',
		string $at = '2026-06-01 12:00:00',
		string $reason = '',
		?int $restore = null,
		?string $file = null,
		string $route = 'admin'
	): int {
		global $wpdb;
		$db = new Db( $wpdb );

		return $db->insert(
			'history',
			array(
				'source'       => $source,
				'item'         => $item,
				'field'        => $field,
				'old_value'    => $before,
				'new_value'    => $after,
				'change_type'  => $type,
				'user_id'      => $userId,
				'user_name'    => $userName,
				'created_at'   => $at,
				'reason'       => $reason,
				'route'        => $route,
				'restore_id'   => $restore,
				'restore_file' => $file,
			)
		);
	}

	/**
	 * Writes many entries of one item with plain SQL, 500 at a time.
	 *
	 * @param int    $count How many.
	 * @param string $source The history source.
	 * @param string $item   The item.
	 * @param string $field  The field.
	 */
	protected function manyEntries( int $count, string $source = 'value', string $item = 'phone', string $field = 'label' ): void {
		global $wpdb;
		$table = ( new Db( $wpdb ) )->table( 'history' );
		for ( $start = 0; $start < $count; $start += 500 ) {
			$rows = array();
			$stop = min( $count, $start + 500 );
			for ( $i = $start; $i < $stop; $i++ ) {
				$rows[] = $wpdb->prepare( '( %s, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s )', $source, $item, $field, 'old ' . $i, 'new ' . $i, 'Edit', 0, '', '2026-06-01 12:00:00', '', 'admin' );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i ( source, item, field, old_value, new_value, change_type, user_id, user_name, created_at, reason, route ) VALUES ', $table ) . implode( ', ', $rows ) );
		}
	}

	/**
	 * Gives the IDs of the rows in the first table of a page's HTML.
	 *
	 * @param string $html The page.
	 * @return list<int>
	 */
	protected function entryIds( string $html ): array {
		$path = $this->xpath( $html );
		$ids  = array();
		$rows = $path->query( '//table[contains(@class,"rv-history")]//tr[@data-entry]' );
		if ( false !== $rows ) {
			foreach ( $rows as $row ) {
				if ( $row instanceof \DOMElement ) {
					$ids[] = (int) $row->getAttribute( 'data-entry' );
				}
			}
		}

		return $ids;
	}

	/**
	 * Gives one argument of an address's query string, or an empty text.
	 *
	 * @param string $url The address.
	 * @param string $key The argument's name.
	 */
	protected function queryArgOf( string $url, string $key ): string {
		$args = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$value = $args[ $key ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Gives a history reader.
	 */
	protected function historyReader(): History {
		global $wpdb;

		return new History( new Db( $wpdb ), new ChangeLog() );
	}

	/**
	 * Empties the history and the item rows, so that a fixture's own records do not reach the test.
	 */
	protected function forgetStoreHistory(): void {
		global $wpdb;
		$db = new Db( $wpdb );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $db->table( 'history' ) ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $db->table( 'items' ) ) );
	}

	/**
	 * Makes a published simple product and gives its ID. The history it made is emptied.
	 *
	 * @param string $name  The name.
	 * @param string $price The regular price.
	 */
	protected function makeProduct( string $name = 'A product', string $price = '10' ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->set_status( 'publish' );
		$id = $product->save();
		$this->forgetStoreHistory();

		return $id;
	}

	/**
	 * Makes a published coupon and gives its ID. The history it made is emptied.
	 *
	 * @param string $code   The code.
	 * @param string $amount The amount.
	 */
	protected function makeCoupon( string $code, string $amount = '5' ): int {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->set_status( 'publish' );
		$id = $coupon->save();
		$this->forgetStoreHistory();

		return $id;
	}
}

<?php
/**
 * Tests for the personal data export, the erasure request and the suggested privacy text.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Privacy;
use ReusableValues\Store\Db;
use ReusableValues\Tests\Integration\Admin\AdminTestCase;
use ReusableValues\Tests\Integration\Admin\HistoryFixtures;

/**
 * Calls the exporter and the eraser the way WordPress does, through the filters that list them.
 */
final class PrivacyTest extends AdminTestCase {

	use HistoryFixtures;

	/**
	 * Makes a user with a known address and gives the user's ID.
	 *
	 * @param string $email The address.
	 */
	private function person( string $email ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'person_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => $email,
				'role'       => 'editor',
			)
		);
		$this->assertIsInt( $id );
		$this->made[] = $id;

		return $id;
	}

	/**
	 * The users {@see self::person()} made.
	 *
	 * @var list<int>
	 */
	private array $made = array();

	/**
	 * Removes the users.
	 */
	protected function tearDown(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $this->made as $id ) {
			wp_delete_user( $id );
		}
		$this->made = array();
		parent::tearDown();
	}

	/**
	 * Gives what WordPress would call for the exporter, found through the filter.
	 *
	 * @return callable(string,int):array{data:list<array<string,mixed>>,done:bool}
	 */
	private function exporter(): callable {
		$list = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$this->assertIsArray( $list );
		$this->assertArrayHasKey( 'reusable-values', $list );
		$this->assertNotSame( '', $list['reusable-values']['exporter_friendly_name'] );
		$this->assertIsCallable( $list['reusable-values']['callback'] );

		return $list['reusable-values']['callback'];
	}

	/**
	 * Gives what WordPress would call for the eraser, found through the filter.
	 *
	 * @return callable(string,int):array<string,mixed>
	 */
	private function eraser(): callable {
		$list = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$this->assertIsArray( $list );
		$this->assertArrayHasKey( 'reusable-values', $list );
		$this->assertNotSame( '', $list['reusable-values']['eraser_friendly_name'] );
		$this->assertIsCallable( $list['reusable-values']['callback'] );

		return $list['reusable-values']['callback'];
	}

	// region export

	/**
	 * When an address belongs to nobody, the exporter should give no data and be done.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_an_unknown_address_has_nothing_to_export(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', 0 );

		// Act.
		$result = ( $this->exporter() )( 'nobody@example.test', 1 );

		// Assert.
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$result
		);
	}

	/**
	 * When a person has 250 entries, the pages should hold each entry once, and only the last page should be done.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_250_entries_come_in_three_pages_without_repeats(): void {
		// Arrange.
		$id = $this->person( 'many@example.test' );
		$this->entry( 'value', 'other', 'label', 'x', 'y', 'Edit', $id + 1000 ); // Someone else's entry never shows.
		global $wpdb;
		$table = ( new Db( $wpdb ) )->table( 'history' );
		for ( $start = 0; $start < 250; $start += 125 ) {
			$rows = array();
			for ( $i = $start; $i < $start + 125; $i++ ) {
				$rows[] = $wpdb->prepare( '( %s, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s )', 'value', 'phone', 'label', 'old ' . $i, 'new ' . $i, 'Edit', $id, 'Some Name', '2026-06-01 12:00:00', '', 'admin' );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i ( source, item, field, old_value, new_value, change_type, user_id, user_name, created_at, reason, route ) VALUES ', $table ) . implode( ', ', $rows ) );
		}
		$export = $this->exporter();

		// Act.
		$one   = $export( 'many@example.test', 1 );
		$two   = $export( 'many@example.test', 2 );
		$three = $export( 'many@example.test', 3 );

		// Assert.
		$this->assertCount( 100, $one['data'] );
		$this->assertCount( 100, $two['data'] );
		$this->assertCount( 50, $three['data'] );
		$this->assertFalse( $one['done'] );
		$this->assertFalse( $two['done'] );
		$this->assertTrue( $three['done'] );
		$ids = array_column( array_merge( $one['data'], $two['data'], $three['data'] ), 'item_id' );
		$this->assertCount( 250, array_unique( $ids ) );
		foreach ( $ids as $item_id ) {
			$this->assertMatchesRegularExpression( '/\Areusable-values-\d+\z/', $item_id );
		}
	}

	/**
	 * When a person has an entry, the exported item should have the group, the label and name-value pairs of what changed.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_an_entry_exports_as_a_group_item_with_named_values(): void {
		// Arrange.
		$id    = $this->person( 'one@example.test' );
		$entry = $this->entry( 'value', 'phone', 'value', '555-0100', '555-0199', 'Edit', $id, 'One Person', '2026-06-01 12:00:00', 'New office' );

		// Act.
		$result = ( $this->exporter() )( 'ONE@example.test', 1 );

		// Assert.
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$item = $result['data'][0];
		$this->assertSame( 'reusable-values', $item['group_id'] );
		$this->assertNotSame( '', $item['group_label'] );
		$this->assertSame( 'reusable-values-' . $entry, $item['item_id'] );
		$pairs = array();
		foreach ( $item['data'] as $pair ) {
			$this->assertSame( array( 'name', 'value' ), array_keys( $pair ) );
			$pairs[ $pair['name'] ] = $pair['value'];
		}
		$this->assertSame( 'phone', $pairs['Item'] );
		$this->assertSame( '555-0100', $pairs['Old value'] );
		$this->assertSame( '555-0199', $pairs['New value'] );
		$this->assertSame( 'New office', $pairs['Reason'] );
		$this->assertSame( '2026-06-01 12:00:00', $pairs['Time (UTC)'] );
	}

	/**
	 * When a person changed a coupon, the export should call it "Coupon" and its number, and the code should appear nowhere, whoever asks.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_coupon_is_never_named_by_its_code(): void {
		// Arrange.
		$id     = $this->person( 'coupon@example.test' );
		$coupon = $this->makeCoupon( 'SECRETCODE' );
		$this->entry( 'coupon', (string) $coupon, 'amount', '5', '6', 'WooCommerce', $id );
		$this->asVisitor(); // The result must not depend on who is signed in.

		// Act.
		$result = ( $this->exporter() )( 'coupon@example.test', 1 );

		// Assert.
		$text = (string) wp_json_encode( $result );
		$this->assertStringContainsString( 'Coupon ' . $coupon, $text );
		$this->assertStringNotContainsString( 'SECRETCODE', $text );
	}

	// endregion

	// region erase

	/**
	 * When a person has entries, the eraser should remove nothing, say that it retained them, and have all four keys.
	 *
	 * Method under test: {@see Privacy::erase()}
	 */
	public function test_the_eraser_retains_the_entries_and_removes_nothing(): void {
		// Arrange.
		$id = $this->person( 'keep@example.test' );
		$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', $id );

		// Act.
		$result = ( $this->eraser() )( 'keep@example.test', 1 );

		// Assert.
		$this->assertEqualsCanonicalizing( array( 'items_removed', 'items_retained', 'messages', 'done' ), array_keys( $result ) );
		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertNotSame( '', $result['messages'][0] );
		$this->assertTrue( $result['done'] );
		global $wpdb;
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new Db( $wpdb ) )->table( 'history' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counts the rows the eraser must leave.
	}

	/**
	 * When a person has no entries, or the address is unknown, the eraser should say it retained nothing, with all four keys.
	 *
	 * Method under test: {@see Privacy::erase()}
	 */
	public function test_the_eraser_retains_nothing_when_there_are_no_entries(): void {
		// Arrange.
		$this->person( 'none@example.test' );
		$erase = $this->eraser();

		// Act.
		$known   = $erase( 'none@example.test', 1 );
		$unknown = $erase( 'nobody@example.test', 1 );

		// Assert.
		foreach ( array( $known, $unknown ) as $result ) {
			$this->assertEqualsCanonicalizing( array( 'items_removed', 'items_retained', 'messages', 'done' ), array_keys( $result ) );
			$this->assertFalse( $result['items_removed'] );
			$this->assertFalse( $result['items_retained'] );
			$this->assertCount( 1, $result['messages'] );
			$this->assertTrue( $result['done'] );
		}
	}

	// endregion

	// region policy text

	/**
	 * When an administrator opens an admin page, the suggested privacy text should include the plugin's.
	 *
	 * Method under test: {@see Privacy::register()}
	 */
	public function test_the_suggested_policy_text_includes_the_plugins(): void {
		// Arrange.
		$this->asManager();

		// Act.
		// The other plugins' admin_init callbacks expect a real admin request, so only this plugin's own run.
		$all  = $GLOBALS['wp_filter']['admin_init'] ?? null;
		$only = new \WP_Hook();
		if ( $all instanceof \WP_Hook ) {
			foreach ( $all->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Privacy ) {
						$only->add_filter( 'admin_init', $callback['function'], $priority, 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action.
					}
				}
			}
		}
		$GLOBALS['wp_filter']['admin_init'] = $only; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts the hooks back after the test.
		try {
			do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action.
		} finally {
			if ( $all instanceof \WP_Hook ) {
				$GLOBALS['wp_filter']['admin_init'] = $all; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts the hooks back after the test.
			}
		}
		$text = \WP_Privacy_Policy_Content::get_suggested_policy_text();

		// Assert.
		$this->assertStringContainsString( 'Reusable Values', (string) wp_json_encode( $text ) );
		$this->assertStringContainsString( 'display name', (string) wp_json_encode( $text ) );
	}

	// endregion
}

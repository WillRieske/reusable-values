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
use ReusableValues\Store\DbError;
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
	 * When a person's entry has a change type and a route this version does not know, the export should still include it, as Unknown.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_an_entry_with_unknown_codes_still_exports(): void {
		// Arrange.
		$id = $this->person( 'one@example.test' );
		$this->entry( 'value', 'phone', 'value', 'a', 'b', 'FromANewerVersion', $id, 'One Person', '2026-06-01 12:00:00', '', null, null, 'telepathy' );

		// Act.
		$result = ( $this->exporter() )( 'one@example.test', 1 );

		// Assert.
		$this->assertCount( 1, $result['data'] );
		$pairs = array();
		foreach ( $result['data'][0]['data'] as $pair ) {
			$pairs[ $pair['name'] ] = $pair['value'];
		}
		$this->assertSame( 'Unknown', $pairs['Change'] );
		$this->assertSame( 'Unknown', $pairs['Route'] );
	}

	/**
	 * When a person has an entry, the export should include the display name saved with it, even when it differs from the current one.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_the_export_includes_the_name_saved_with_the_entry(): void {
		// Arrange.
		$id = $this->person( 'named@example.test' );
		$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', $id, 'Old Display Name' );

		// Act.
		$result = ( $this->exporter() )( 'named@example.test', 1 );

		// Assert.
		$pairs = array_column( $result['data'][0]['data'], 'value', 'name' );
		$this->assertSame( 'Old Display Name', $pairs['Name saved with the entry'] );
	}

	/**
	 * When a language gives two labels the same word, the export should still hold every pair.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_equal_labels_do_not_drop_pairs(): void {
		// Arrange.
		$id = $this->person( 'same@example.test' );
		$this->entry( 'value', 'phone', 'label', 'a', 'b', 'Edit', $id, 'Some Name' );
		$same = static fn( string $text ): string => in_array( $text, array( 'Item', 'Field', 'Source', 'Route' ), true ) ? 'Same' : $text;
		add_filter( 'gettext_reusable-values', $same );

		// Act.
		try {
			$result = ( $this->exporter() )( 'same@example.test', 1 );
		} finally {
			remove_filter( 'gettext_reusable-values', $same );
		}

		// Assert.
		$this->assertCount( 10, $result['data'][0]['data'] );
	}

	/**
	 * When a value holds markup or entities, the export should carry it as escaped text, so that WordPress's own filtering does not strip it.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_markup_in_a_value_is_escaped(): void {
		// Arrange.
		$id = $this->person( 'html@example.test' );
		$this->entry( 'value', 'phone', 'value', '<b>bold</b> a < b', '<i>Tom &amp; Ann</i>', 'Edit', $id );

		// Act.
		$result = ( $this->exporter() )( 'html@example.test', 1 );

		// Assert.
		$pairs = array_column( $result['data'][0]['data'], 'value', 'name' );
		$this->assertSame( '&lt;b&gt;bold&lt;/b&gt; a &lt; b', $pairs['Old value'] );
		$this->assertSame( '&lt;i&gt;Tom &amp;amp; Ann&lt;/i&gt;', $pairs['New value'] );
		$this->assertSame( '<b>bold</b> a < b', wp_specialchars_decode( $pairs['Old value'], ENT_QUOTES ) );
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

	/**
	 * When the history cannot be read, the eraser should not throw, and should say that entries may have been kept.
	 *
	 * Method under test: {@see Privacy::erase()}
	 */
	public function test_the_eraser_does_not_throw_when_the_history_is_unreadable(): void {
		// Arrange.
		global $wpdb;
		$this->person( 'broken@example.test' );
		$table = ( new Db( $wpdb ) )->table( 'history' );
		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $table . '_away' ) );

		// Act.
		try {
			$result = ( $this->eraser() )( 'broken@example.test', 1 );
			$thrown = false;
		} catch ( DbError ) {
			$result = array();
			$thrown = true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table . '_away', $table ) );
		}

		// Assert.
		$this->assertFalse( $thrown );
		$this->assertEqualsCanonicalizing( array( 'items_removed', 'items_retained', 'messages', 'done' ), array_keys( $result ) );
		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertStringContainsString( 'could not be read', $result['messages'][0] );
		$this->assertTrue( $result['done'] );
	}

	/**
	 * When the history cannot be read, the exporter should still throw, so that a gap is never silent.
	 *
	 * Method under test: {@see Privacy::export()}
	 */
	public function test_the_exporter_throws_when_the_history_is_unreadable(): void {
		// Arrange.
		global $wpdb;
		$this->person( 'broken2@example.test' );
		$table = ( new Db( $wpdb ) )->table( 'history' );
		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $table . '_away' ) );

		// Act.
		try {
			( $this->exporter() )( 'broken2@example.test', 1 );
			$thrown = false;
		} catch ( DbError ) {
			$thrown = true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table . '_away', $table ) );
		}

		// Assert.
		$this->assertTrue( $thrown );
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
		$property = new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' );
		$property->setValue( null, array() ); // The static content may hold text from an earlier test.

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
		$this->assertSame( array( 'Reusable Values' ), array_column( (array) $property->getValue(), 'plugin_name' ) );
		$this->assertStringContainsString( 'Reusable Values', (string) wp_json_encode( $text ) );
		$this->assertStringContainsString( 'display name', (string) wp_json_encode( $text ) );
	}

	// endregion
}

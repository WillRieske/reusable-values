<?php
/**
 * Tests for the backup file's writer.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Backup;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Backup\Exporter;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Source\Item;
use ReusableValues\Source\Source;
use ReusableValues\Source\Sources;
use ReusableValues\Source\ValueSource;
use ReusableValues\Store\Db;
use ReusableValues\Store\DbError;
use ReusableValues\Store\ItemKey;
use ReusableValues\Tests\Integration\Admin\AdminTestCase;
use ReusableValues\Tests\Integration\Admin\HistoryFixtures;

// The tests change columns and rows directly, to make the damage the exporter must survive.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Writes the file into a list of pieces and reads it back as JSON.
 */
final class ExporterTest extends AdminTestCase {

	use HistoryFixtures;

	/**
	 * Signs in a manager.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
	}

	// region write

	/**
	 * When the history holds 2,500 entries, write should give valid JSON with every value, every entry and the file's header, in pieces.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_it_writes_every_value_and_every_entry(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555-0100', 'Phone', array( 'max_length' => 50 ), 'The phone number.' );
		$this->createValue( 'guests', Type::NumberRange, array( '8', '10' ) );
		$this->manyEntries( 2500, 'value', 'old-thing' );
		$pieces = array();

		// Act.
		$this->exporter()->write(
			static function ( string $text ) use ( &$pieces ): void {
				$pieces[] = $text;
			}
		);

		// Assert.
		$data = json_decode( implode( '', $pieces ), true );
		$this->assertIsArray( $data );
		$this->assertSame( 'reusable-values-backup', $data['format'] );
		$this->assertSame( 1, $data['format_version'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['created_at'] );
		$this->assertSame( REUSABLE_VALUES_VERSION, $data['plugin_version'] );
		$this->assertSame( array( 'guests', 'phone' ), array_column( $data['values'], 'name' ) );
		$this->assertSame(
			array(
				'name'        => 'phone',
				'type'        => 'short-text',
				'value'       => '555-0100',
				'limits'      => array( 'max_length' => 50 ),
				'label'       => 'Phone',
				'description' => 'The phone number.',
			),
			$data['values'][1]
		);
		$this->assertSame( '[8,10]', $data['values'][0]['value'] );
		$this->assertSame( array(), $data['woocommerce'] );
		$this->assertCount( 10 + 2500, $data['history'] );
		$this->assertCount( 2510, array_unique( array_column( $data['history'], 'id' ) ) );
		$this->assertGreaterThan( 3, count( $pieces ), 'The file is printed piece by piece.' );
		$entry = $data['history'][0];
		$this->assertSame(
			array( 'id', 'source', 'item', 'field', 'old', 'new', 'change_type', 'user_id', 'user_name', 'created_at', 'reason', 'route', 'restore_id', 'restore_file' ),
			array_keys( $entry )
		);
		$this->assertSame( 'old-thing', $entry['item'] );
		$this->assertSame( '2026-06-01T12:00:00Z', $entry['created_at'] );
		$this->assertSame( 'Edit', $entry['change_type'] );
		$this->assertSame( 'admin', $entry['route'] );
	}

	/**
	 * When a value has no limits, write should give them as an empty JSON object and not as an empty list.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_empty_limits_are_an_empty_object(): void {
		// Arrange.
		$this->createValue( 'seats', Type::WholeNumber, '5' );

		// Act.
		$text = $this->export();

		// Assert.
		$this->assertStringContainsString( '"limits":{}', $text );
		$data = json_decode( $text, false );
		$this->assertInstanceOf( \stdClass::class, $data->values[0]->limits );
	}

	/**
	 * When an entry has a change type and route this version does not know, write should keep both codes as stored.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_an_entry_with_unknown_codes_keeps_them_in_the_file(): void {
		// Arrange.
		$id = $this->entry( 'value', 'phone', 'value', 'a', 'b', 'FromANewerVersion', 0, '', '2026-06-01 12:00:00', '', null, null, 'telepathy' );

		// Act.
		$data = json_decode( $this->export(), true );

		// Assert.
		$this->assertIsArray( $data );
		$rows = array_values( array_filter( $data['history'], static fn( array $row ): bool => $row['id'] === $id ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'FromANewerVersion', $rows[0]['change_type'] );
		$this->assertSame( 'telepathy', $rows[0]['route'] );
	}

	/**
	 * When a person may not see the store's items, write should give no store entries, and no entries of any source but value, and still every value.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_it_leaves_out_what_the_person_may_not_see(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->entry( 'coupon', '456', 'amount', '5', '6' );
		$this->entry( 'product', '123', 'status', 'a', 'b' );
		$this->asRole( 'editor' );
		wp_get_current_user()->add_cap( 'manage_reusable_values' );

		// Act.
		$data = json_decode( $this->export(), true );

		// Assert.
		$this->assertIsArray( $data );
		$this->assertSame( array( 'phone' ), array_column( $data['values'], 'name' ) );
		$this->assertSame( array(), $data['woocommerce'] );
		$this->assertSame( array( 'value' ), array_values( array_unique( array_column( $data['history'], 'source' ) ) ) );
	}

	/**
	 * When a store item exists, write should give its stored fields and history, and never a coupon's code.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	#[Group( 'woocommerce' )]
	public function test_it_exports_store_items_without_coupon_codes(): void {
		// Arrange.
		$coupon_id = $this->makeCoupon( 'SECRETCODE', '20' );
		$this->entry( 'coupon', (string) $coupon_id, 'amount', '5', '20' );

		// Act.
		$text = $this->export();

		// Assert.
		$data = json_decode( $text, true );
		$this->assertIsArray( $data );
		$this->assertStringNotContainsString( 'SECRETCODE', $text );
		$this->assertCount( 1, $data['woocommerce'] );
		$this->assertSame( 'coupon', $data['woocommerce'][0]['source'] );
		$this->assertSame( (string) $coupon_id, $data['woocommerce'][0]['item'] );
		$this->assertSame( '20', $data['woocommerce'][0]['fields']['amount'] );
		$this->assertContains( 'coupon', array_column( $data['history'], 'source' ) );
	}

	/**
	 * When a value's limits are damaged, write should give the stored text as it is, and the file should still be valid JSON.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_damaged_limits_are_written_as_the_stored_text(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET limits = %s', ( new Db( $wpdb ) )->table( 'values' ), 'not json {' ) );
		wp_cache_flush();
		Plugin::store()->forget();

		// Act.
		$data = json_decode( $this->export(), true );

		// Assert.
		$this->assertIsArray( $data );
		$this->assertSame( 'not json {', $data['values'][0]['limits'] );
	}

	/**
	 * When a value holds a byte that is not UTF-8, write should still give valid JSON, with the byte replaced.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_a_byte_that_is_not_text_does_not_spoil_the_file(): void {
		// Arrange.
		global $wpdb;
		$table = ( new Db( $wpdb ) )->table( 'values' );
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->createValue( 'email', Type::ShortText, 'a@example.test' );
		// A text column cannot hold the byte, so the column is a binary one while the test runs.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY `value` LONGBLOB NOT NULL" );

		try {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = UNHEX( %s ) WHERE name = %s', $table, '66FF67', 'phone' ) );
			Plugin::store()->forget();

			// Act.
			$text = $this->export();
		} finally {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s', $table, 'fg', 'phone' ) );
			$wpdb->query( "ALTER TABLE `{$table}` MODIFY `value` LONGTEXT NOT NULL" );
		}

		// Assert.
		$data = json_decode( $text, true );
		$this->assertIsArray( $data );
		$this->assertSame( array( 'email', 'phone' ), array_column( $data['values'], 'name' ) );
		$this->assertSame( "f\u{FFFD}g", $data['values'][1]['value'] );
	}

	/**
	 * When a source gives text that is not UTF-8, write should still give valid JSON.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_a_store_field_that_is_not_text_does_not_spoil_the_file(): void {
		// Arrange.
		$source   = new class() implements Source {
			/**
			 * Gives the history source it owns.
			 *
			 * @return list<string>
			 */
			public function ids(): array {
				return array( 'coupon' );
			}

			/**
			 * Gives a title.
			 */
			public function title(): string {
				return 'Store';
			}

			/**
			 * Says it is visible.
			 */
			public function isVisible(): bool {
				return true;
			}

			/**
			 * Gives one item, once.
			 *
			 * @param int    $afterId The ID to start after.
			 * @param int    $limit   Unused.
			 * @param string $search  Unused.
			 * @return list<Item>
			 */
			public function items( int $afterId, int $limit, string $search = '' ): array {
				return 0 === $afterId ? array( new Item( new ItemKey( 'coupon', '9' ), 'A coupon', 9 ) ) : array();
			}

			/**
			 * Finds nothing.
			 *
			 * @param ItemKey $key Unused.
			 */
			public function item( ItemKey $key ): ?Item {
				return null;
			}

			/**
			 * Gives no titles.
			 *
			 * @param list<ItemKey> $keys Unused.
			 * @return array<string,string>
			 */
			public function titles( array $keys ): array {
				return array();
			}

			/**
			 * Gives a field with a byte that is not text, and a field the item lacks.
			 *
			 * @param list<ItemKey> $keys Unused.
			 * @return array<string,array<string,?string>>
			 */
			public function read( array $keys ): array {
				return array(
					'coupon:9' => array(
						'amount' => "5\xFF",
						'status' => null,
					),
				);
			}

			/**
			 * Gives the field's name.
			 *
			 * @param string $field The field.
			 */
			public function fieldLabel( string $field ): string {
				return $field;
			}

			/**
			 * Gives the value as it is.
			 *
			 * @param ItemKey $key   Unused.
			 * @param string  $field Unused.
			 * @param string  $value The value.
			 */
			public function display( ItemKey $key, string $field, string $value ): string {
				return $value;
			}

			/**
			 * Gives no address.
			 *
			 * @param ItemKey $key Unused.
			 */
			public function editUrl( ItemKey $key ): ?string {
				return null;
			}
		};
		$exporter = new Exporter( Plugin::store(), $this->historyReader(), static fn(): Sources => new Sources( new ValueSource( Plugin::store(), static fn(): string => '' ), $source ) );
		$text     = '';

		// Act.
		$exporter->write(
			static function ( string $piece ) use ( &$text ): void {
				$text .= $piece;
			}
		);

		// Assert.
		$data = json_decode( $text, true );
		$this->assertIsArray( $data );
		$this->assertSame( array( 'amount' => "5\u{FFFD}" ), $data['woocommerce'][0]['fields'] );
	}

	/**
	 * When the values cannot be read, write should throw before it prints anything, and never give a valid file with no values.
	 *
	 * Method under test: {@see Exporter::write()}
	 */
	public function test_a_failed_read_of_the_values_is_not_an_empty_backup(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555' );
		$table  = ( new Db( $wpdb ) )->table( 'values' );
		$pieces = array();
		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $table . '_away' ) );

		// Act.
		try {
			$this->exporter()->write(
				static function ( string $piece ) use ( &$pieces ): void {
					$pieces[] = $piece;
				}
			);
			$thrown = false;
		} catch ( DbError ) {
			$thrown = true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table . '_away', $table ) );
		}

		// Assert.
		$this->assertTrue( $thrown );
		$this->assertSame( array(), $pieces );
	}

	// endregion write

	/**
	 * Gives an exporter that reads the plugin's own store and sources.
	 */
	private function exporter(): Exporter {
		return new Exporter( Plugin::store(), $this->historyReader(), static fn(): Sources => Plugin::sources() );
	}

	/**
	 * Writes the file and gives its text.
	 */
	private function export(): string {
		$text = '';
		$this->exporter()->write(
			static function ( string $piece ) use ( &$text ): void {
				$text .= $piece;
			}
		);

		return $text;
	}
}

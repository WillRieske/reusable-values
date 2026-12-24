<?php
/**
 * Tests for the restore preview and for restoring a backup file.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Backup;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\Backup\BackupFile;
use ReusableValues\Backup\Exporter;
use ReusableValues\Backup\PreviewRow;
use ReusableValues\Backup\RestoreItem;
use ReusableValues\Backup\RestorePreview;
use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Registry\Registration;
use ReusableValues\Source\Sources;
use ReusableValues\Source\ValueSource;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\DbError;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\Schema;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

// The tests make the database fail and change it directly, to see what the restore does then.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Builds a preview from a file, restores rows from it, and reads the values and the history afterwards.
 */
final class RestoreTest extends IntegrationTestCase {

	use BackupFixtures;

	/**
	 * The database.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * The history.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * The store under test.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The person who restores.
	 *
	 * @var Actor
	 */
	private Actor $actor;

	/**
	 * Builds the objects and makes sure the tables exist.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$this->db      = new Db( $wpdb );
		$this->history = new History( $this->db, new ChangeLog() );
		$this->store   = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );
		$this->actor   = new Actor( 7, 'Pat Example', Route::Admin );
	}

	/**
	 * Removes the trigger a test may have left.
	 */
	protected function tearDown(): void {
		global $wpdb;
		$wpdb->query( 'DROP TRIGGER IF EXISTS rv_fail_history' );
		$this->installTables();
		parent::tearDown();
	}

	// region preview

	/**
	 * When a file has new, changed and unchanged values, of should give each its status, check the ones that can be restored, and show the old and new text.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_gives_each_row_its_status(): void {
		// Arrange.
		$this->make( 'same-one', Type::ShortText, 'a' );
		$this->make( 'change-one', Type::ShortText, 'a' );
		$this->make( 'hours', Type::NumberRange, array( '8', '10' ) );
		$json = $this->fileOf(
			array(
				$this->rowOf( 'add-one', 'short-text', 'new' ),
				$this->rowOf( 'same-one', 'short-text', 'a' ),
				$this->rowOf( 'change-one', 'short-text', 'b' ),
				$this->rowOf( 'hours', 'number-range', '[8,12]' ),
			)
		);

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( array( 'add', 'same', 'change', 'change' ), array_map( static fn( PreviewRow $row ): string => $row->status, $preview->rows ) );
		$this->assertSame( array( true, false, true, true ), array_map( static fn( PreviewRow $row ): bool => $row->checked, $preview->rows ) );
		$this->assertSame( array( '', 'a', 'a', "8\u{2013}10" ), array_map( static fn( PreviewRow $row ): string => $row->old, $preview->rows ) );
		$this->assertSame( array( 'new', 'a', 'b', "8\u{2013}12" ), array_map( static fn( PreviewRow $row ): string => $row->new, $preview->rows ) );
		$this->assertSame( array( null, null, null, null ), array_map( static fn( PreviewRow $row ): ?string => $row->reason, $preview->rows ) );
		$this->assertSame( $this->history->latestIdOfSource( 'value' ), $preview->seenLatestId );
	}

	/**
	 * When a row can never be restored, of should say so with the reason, and leave it unchecked.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 *
	 * @param array<string,mixed> $row    The file's row.
	 * @param string              $reason The reason expected.
	 */
	#[DataProvider( 'provide_rows_that_cannot_be_restored' )]
	public function test_the_preview_says_why_a_row_cannot_be_restored( array $row, string $reason ): void {
		// Arrange.
		$this->make( 'site-text', Type::ShortText, 'a' );
		$this->make( 'was-deleted', Type::ShortText, 'a' );
		$this->store->delete( 'was-deleted', $this->versionOf( 'was-deleted' ), static fn(): array => array(), $this->actor );

		// Act.
		$preview = $this->previewOf( $this->fileOf( array( $row ) ) );

		// Assert.
		$this->assertCount( 1, $preview->rows );
		$this->assertSame( 'cannot', $preview->rows[0]->status );
		$this->assertSame( $reason, $preview->rows[0]->reason );
		$this->assertFalse( $preview->rows[0]->checked );
	}

	/**
	 * Gives rows that cannot be restored and the reason each gets.
	 *
	 * @return array<string,array{array<string,mixed>,string}>
	 */
	public static function provide_rows_that_cannot_be_restored(): array {
		$row = static fn( string $name, string $type, string $value, array|string $limits = array(), string $label = 'L', string $description = 'D' ): array => array(
			'name'        => $name,
			'type'        => $type,
			'value'       => $value,
			'limits'      => $limits,
			'label'       => $label,
			'description' => $description,
		);

		return array(
			'an invalid name'                    => array( $row( 'Not Valid', 'short-text', 'a' ), 'name_invalid' ),
			'an unknown type'                    => array( $row( 'x', 'colour', 'a' ), 'type_unknown' ),
			'a type that differs from the site'  => array( $row( 'site-text', 'whole-number', '5' ), 'type_fixed' ),
			'a type that differs from a deleted' => array( $row( 'was-deleted', 'whole-number', '5' ), 'type_differs_from_deleted' ),
			'damaged limits'                     => array( $row( 'x', 'whole-number', '5', 'not json' ), 'limits_invalid' ),
			'a blank label'                      => array( $row( 'x', 'short-text', 'a', array(), '' ), 'label_blank' ),
			'a long label'                       => array( $row( 'x', 'short-text', 'a', array(), str_repeat( 'a', 201 ) ), 'label_too_long' ),
			'a blank description'                => array( $row( 'x', 'short-text', 'a', array(), 'L', '  ' ), 'description_blank' ),
			'a long description'                 => array( $row( 'x', 'short-text', 'a', array(), 'L', str_repeat( 'a', 1001 ) ), 'description_too_long' ),
			'a value above its own limit'        => array( $row( 'x', 'whole-number', '50', array( 'max' => 10 ) ), 'value_invalid' ),
			'a value that is not a number'       => array( $row( 'x', 'whole-number', 'ten' ), 'value_invalid' ),
			'a range in the typed form'          => array( $row( 'x', 'number-range', '8-10' ), 'value_invalid' ),
			'a range in the wrong order'         => array( $row( 'x', 'number-range', '[10,8]' ), 'value_invalid' ),
			'a value that is not what is stored' => array( $row( 'x', 'whole-number', '007' ), 'value_invalid' ),
		);
	}

	/**
	 * When a range is in its stored form, of should accept it: the stored form is what the file holds.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_checks_a_range_in_its_stored_form(): void {
		// Arrange.
		$json = $this->fileOf( array( $this->rowOf( 'hours', 'number-range', '[8,10]', array( 'min' => 0 ) ) ) );

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( 'add', $preview->rows[0]->status );
		$this->assertTrue( $preview->rows[0]->checked );
	}

	/**
	 * When a value is required, of should judge it by the code's limits, compare only the value, and leave a changed one unchecked.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_treats_a_required_value_by_the_codes_rules(): void {
		// Arrange.
		$this->makeRequired();
		$json = $this->fileOf(
			array(
				$this->rowOf( 'seats', 'whole-number', '7', array( 'max' => 3 ), 'Other label', 'Other description.' ),
				$this->rowOf( 'rooms', 'whole-number', '50', array(), 'Rooms', 'How many rooms.' ),
				$this->rowOf( 'beds', 'whole-number', '5', array( 'max' => 2 ), 'Another label', 'Another description.' ),
			)
		);

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( 'change', $preview->rows[0]->status );
		$this->assertTrue( $preview->rows[0]->required );
		$this->assertFalse( $preview->rows[0]->checked, 'A changed required value starts unchecked.' );
		$this->assertSame( 'cannot', $preview->rows[1]->status );
		$this->assertSame( 'value_invalid', $preview->rows[1]->reason, 'The code allows 10 at most.' );
		$this->assertSame( 'same', $preview->rows[2]->status, 'Only the value is compared.' );
	}

	/**
	 * When the preview is made, of should change nothing.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_previewing_changes_nothing(): void {
		// Arrange.
		$this->make( 'phone', Type::ShortText, 'a' );
		$before = $this->snapshot();
		$json   = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'b' ), $this->rowOf( 'email', 'short-text', 'c' ) ) );

		// Act.
		$this->previewOf( $json );

		// Assert.
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * When two values in the file contain each other, of should show both unchecked, with a note that names the other.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_marks_a_loop_inside_the_file(): void {
		// Arrange.
		$json = $this->fileOf(
			array(
				$this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ),
				$this->rowOf( 'b', 'formatted-text', 'See [reusable_value name="a"]' ),
				$this->rowOf( 'c', 'short-text', 'plain' ),
			)
		);

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( array( 'add', 'add', 'add' ), array_map( static fn( PreviewRow $row ): string => $row->status, $preview->rows ) );
		$this->assertSame( array( false, false, true ), array_map( static fn( PreviewRow $row ): bool => $row->checked, $preview->rows ) );
		$this->assertSame( 'b', $preview->rows[0]->note );
		$this->assertSame( 'a', $preview->rows[1]->note );
		$this->assertNull( $preview->rows[2]->note );
	}

	/**
	 * When only one value in the file contains another, of should show it checked and with no note.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_accepts_one_value_that_contains_another(): void {
		// Arrange.
		$json = $this->fileOf(
			array(
				$this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ),
				$this->rowOf( 'b', 'formatted-text', 'plain' ),
			)
		);

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( array( true, true ), array_map( static fn( PreviewRow $row ): bool => $row->checked, $preview->rows ) );
		$this->assertSame( array( null, null ), array_map( static fn( PreviewRow $row ): ?string => $row->note, $preview->rows ) );
	}

	/**
	 * When a value in the file contains a value of the site that contains it back, of should mark the loop too.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_marks_a_loop_through_a_value_of_the_site(): void {
		// Arrange.
		$this->make( 'b', Type::FormattedText, 'See [reusable_value name="a"]' );
		$json = $this->fileOf( array( $this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ) ) );

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( 'add', $preview->rows[0]->status );
		$this->assertFalse( $preview->rows[0]->checked );
		$this->assertSame( 'b', $preview->rows[0]->note );
	}

	/**
	 * When only the label, description or limits differ, of should list those fields with the text on the site and in the file.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_lists_the_fields_that_differ(): void {
		// Arrange.
		$this->make( 'phone', Type::ShortText, 'a' );
		$this->make( 'seats', Type::WholeNumber, '5' );
		$json = $this->fileOf(
			array(
				$this->rowOf( 'phone', 'short-text', 'a', array(), 'Another label', 'A description.' ),
				$this->rowOf( 'seats', 'whole-number', '5', array( 'max' => 9 ), 'A label', 'Another description.' ),
			)
		);

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( array( 'change', 'change' ), array_map( static fn( PreviewRow $row ): string => $row->status, $preview->rows ) );
		$this->assertSame( array( array( 'field' => 'label', 'old' => 'A label', 'new' => 'Another label' ) ), $preview->rows[0]->changes ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$this->assertSame( array( 'limits', 'description' ), array_column( $preview->rows[1]->changes, 'field' ) );
		$this->assertSame( '{"max":9}', $preview->rows[1]->changes[0]['new'] );
	}

	/**
	 * When a value is not on the site, of should list every field the restore would write, with the type and the limits, in full.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_an_added_value_lists_every_field_it_would_write(): void {
		// Arrange.
		$json = $this->fileOf( array( $this->rowOf( 'seats', 'whole-number', '5', array( 'max' => 9 ), 'Seats', 'How many seats.' ) ) );

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$row = $preview->rows[0];
		$this->assertSame( 'add', $row->status );
		$this->assertSame( array( 'value', 'type', 'limits', 'label', 'description' ), array_column( $row->changes, 'field' ) );
		$this->assertSame( array( '5', 'whole-number', '{"max":9}', 'Seats', 'How many seats.' ), array_column( $row->changes, 'new' ) );
		$this->assertSame( array( '', '', '', '', '' ), array_column( $row->changes, 'old' ) );
	}

	/**
	 * When formatted texts differ only in their markup, of should show the stored text of both, because the plain texts are equal.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_shows_the_markup_when_only_the_markup_differs(): void {
		// Arrange.
		$this->make( 'link', Type::FormattedText, '<a href="https://example.test/old">Read</a>' );
		$json = $this->fileOf( array( $this->rowOf( 'link', 'formatted-text', '<a href="https://example.test/new">Read</a>' ) ) );

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$row = $preview->rows[0];
		$this->assertSame( 'change', $row->status );
		$this->assertSame( 'value', $row->changes[0]['field'] );
		$this->assertStringContainsString( 'example.test/old', $row->changes[0]['old'] );
		$this->assertStringContainsString( 'example.test/new', $row->changes[0]['new'] );
	}

	/**
	 * When a long text differs only after its 200th character, of should still give the whole texts, so that the difference can be shown.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_keeps_the_whole_text_of_a_long_value(): void {
		// Arrange.
		$this->make( 'essay', Type::FormattedText, str_repeat( 'a', 300 ) . 'old' );
		$json = $this->fileOf( array( $this->rowOf( 'essay', 'formatted-text', str_repeat( 'a', 300 ) . 'new' ) ) );

		// Act.
		$preview = $this->previewOf( $json );

		// Assert.
		$this->assertSame( str_repeat( 'a', 300 ) . 'old', $preview->rows[0]->changes[0]['old'] );
		$this->assertSame( str_repeat( 'a', 300 ) . 'new', $preview->rows[0]->changes[0]['new'] );
	}

	/**
	 * When the store already holds an older copy of the values, of should still compare with the database as it is now.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_compares_with_the_database_not_with_an_older_copy(): void {
		// Arrange.
		global $wpdb;
		$json  = $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'from the file' ) ) );
		$file  = BackupFile::parse( $json );
		$other = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );
		$this->store->all(); // The copy, which does not have `fresh`.
		$other->create( new Draft( 'fresh', Type::ShortText, 'saved since', Limits::fromArray( Type::ShortText, array() ), 'A label', 'A description.' ), $this->actor );
		$this->assertInstanceOf( BackupFile::class, $file );

		// Act.
		$preview = RestorePreview::of( $file, $this->store, $this->history );

		// Assert.
		$this->assertSame( 'change', $preview->rows[0]->status );
		$this->assertSame( 'saved since', $preview->rows[0]->old );
	}

	/**
	 * When the values cannot be read, of should throw, and not show every row as one to add.
	 *
	 * Method under test: {@see RestorePreview::of()}
	 */
	public function test_the_preview_fails_when_the_values_cannot_be_read(): void {
		// Arrange.
		global $wpdb;
		$this->make( 'phone', Type::ShortText, 'a' );
		$file = BackupFile::parse( $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'b' ) ) ) );
		$this->assertInstanceOf( BackupFile::class, $file );
		$table = $this->db->table( 'values' );
		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $table . '_away' ) );

		// Act.
		try {
			RestorePreview::of( $file, $this->store, $this->history );
			$thrown = false;
		} catch ( DbError ) {
			$thrown = true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table . '_away', $table ) );
		}

		// Assert.
		$this->assertTrue( $thrown );
	}

	// endregion preview

	// region restoreBackup

	/**
	 * When some rows are chosen, restoreBackup should write only those, as RestoreBackup entries that share one number and the file's name.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_writes_only_the_chosen_rows_in_one_group(): void {
		// Arrange.
		$this->make( 'one', Type::ShortText, 'a' );
		$json    = $this->fileOf(
			array(
				$this->rowOf( 'one', 'short-text', 'b' ),
				$this->rowOf( 'two', 'short-text', 'new', array(), 'Two', 'The second.' ),
				$this->rowOf( 'three', 'short-text', 'other' ),
			)
		);
		$preview = $this->previewOf( $json );
		$before  = $this->history->latestIdOfSource( 'value' );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'one', 'two' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertTrue( $outcome->changed );
		$this->assertSame( 'b', $this->store->find( 'one' )?->value );
		$two = $this->store->find( 'two' );
		$this->assertInstanceOf( StoredValue::class, $two );
		$this->assertSame( 'new', $two->value );
		$this->assertSame( 'Two', $two->label );
		$this->assertSame( 'The second.', $two->description );
		$this->assertNull( $this->store->find( 'three' ) );
		$entries = array_values( array_filter( $this->entriesAfter( $before ), static fn( HistoryEntry $entry ): bool => 'value' === $entry->source ) );
		$this->assertCount( 6, $entries, 'One value entry for the change, and five fields for the new value.' );
		foreach ( $entries as $entry ) {
			$this->assertSame( ChangeType::RestoreBackup, $entry->type );
			$this->assertSame( 'backup.json', $entry->restoreFile );
			$this->assertSame( 7, $entry->userId );
		}
		$this->assertCount( 1, array_unique( array_map( static fn( HistoryEntry $entry ): ?int => $entry->restoreId, $entries ) ) );
		$this->assertSame( $entries[0]->id, $entries[0]->restoreId, 'The number is the ID of the first entry.' );
		$this->assertSame( $outcome->changes[ count( $outcome->changes ) - 1 ]->id, $this->store->find( 'two' )?->version );
	}

	/**
	 * When the write fails after some rows were written, restoreBackup should leave nothing behind.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_writes_everything_or_nothing(): void {
		// Arrange.
		global $wpdb;
		$this->make( 'one', Type::ShortText, 'a' );
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'one', 'short-text', 'b' ), $this->rowOf( 'two', 'short-text', 'new' ) ) ) );
		$items   = $this->itemsOf( $preview, array( 'one', 'two' ) );
		$before  = $this->snapshot();
		$wpdb->query( $wpdb->prepare( "CREATE TRIGGER rv_fail_history BEFORE INSERT ON %i FOR EACH ROW BEGIN IF NEW.item = 'two' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Failing on purpose'; END IF; END", $this->db->table( 'history' ) ) );

		// Act.
		try {
			$outcome = $this->store->restoreBackup( $items, $preview->seenLatestId, 'backup.json', $this->actor );
		} finally {
			$wpdb->query( 'DROP TRIGGER IF EXISTS rv_fail_history' );
		}

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'not_saved', $outcome->errors['form'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * When any value was added, edited, deleted or changed directly after the preview, restoreBackup should refuse and write nothing.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 *
	 * @param string $change What happened after the preview.
	 */
	#[DataProvider( 'provide_changes_after_the_preview' )]
	public function test_it_refuses_when_a_value_changed_after_the_preview( string $change ): void {
		// Arrange.
		global $wpdb;
		$this->make( 'edited', Type::ShortText, 'a' );
		$this->make( 'removed', Type::ShortText, 'a' );
		$this->make( 'direct', Type::ShortText, 'a' );
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'new' ) ) ) );
		$items   = $this->itemsOf( $preview, array( 'fresh' ) );
		match ( $change ) {
			'added'   => $this->make( 'late', Type::ShortText, 'a' ),
			'edited'  => $this->store->update( new Draft( 'edited', Type::ShortText, 'b', Limits::fromArray( Type::ShortText, array() ), 'A label', 'A description.' ), $this->versionOf( 'edited' ), $this->actor ),
			'deleted' => $this->store->delete( 'removed', $this->versionOf( 'removed' ), static fn(): array => array(), $this->actor ),
			default   => $wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s', $this->db->table( 'values' ), 'sneaky', 'direct' ) ),
		};
		// A direct change is found when the page loads, which is before any form is handled.
		$this->store->recordOutsideChanges( $this->actor );
		$before = $this->snapshot();

		// Act.
		$outcome = $this->store->restoreBackup( $items, $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'changed_since', $outcome->errors['form'] );
		$this->assertSame( $before, $this->snapshot() );
		$this->assertNull( $this->store->find( 'fresh' ) );
	}

	/**
	 * Gives the things that can happen after a preview.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_changes_after_the_preview(): array {
		return array(
			'a value was added'   => array( 'added' ),
			'a value was edited'  => array( 'edited' ),
			'a value was deleted' => array( 'deleted' ),
			'a direct change'     => array( 'direct' ),
		);
	}

	/**
	 * When a chosen row was changed directly after the preview and nothing recorded it yet, restoreBackup should still refuse.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_finds_a_direct_change_to_a_chosen_value(): void {
		// Arrange.
		global $wpdb;
		$this->make( 'direct', Type::ShortText, 'a' );
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'direct', 'short-text', 'b' ) ) ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE name = %s', $this->db->table( 'values' ), 'sneaky', 'direct' ) );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'direct' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'changed_since', $outcome->errors['form'] );
		$this->assertSame( 'sneaky', $this->store->find( 'direct' )?->value );
	}

	/**
	 * When the chosen rows would make values contain each other, restoreBackup should refuse with the loop, and accept either one alone.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_refuses_a_loop_among_the_chosen_rows(): void {
		// Arrange.
		$preview = $this->previewOf(
			$this->fileOf(
				array(
					$this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ),
					$this->rowOf( 'b', 'formatted-text', 'See [reusable_value name="a"]' ),
				)
			)
		);

		// Act.
		$both = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'a', 'b' ) ), $preview->seenLatestId, 'backup.json', $this->actor );
		$one  = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'a' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertFalse( $both->saved );
		$this->assertSame( 'loop', $both->errors['form'] );
		$this->assertSame( array( 'a', 'b', 'a' ), $both->loop );
		$this->assertTrue( $one->saved );
		$this->assertNotNull( $this->store->find( 'a' ) );
		$this->assertNull( $this->store->find( 'b' ) );
	}

	/**
	 * When the chosen set is no loop as a whole, restoreBackup should write it whatever the order of writing, even if the site's value contains a new one.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_restores_a_set_that_is_only_a_loop_halfway_through(): void {
		// Arrange. The site has b, which contains a. The file has a, which contains b, and a plain b. After the restore b is plain, so there is no loop.
		$this->make( 'b', Type::FormattedText, 'See [reusable_value name="a"]' );
		$preview = $this->previewOf(
			$this->fileOf(
				array(
					$this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ),
					$this->rowOf( 'b', 'formatted-text', 'Plain' ),
				)
			)
		);

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'a', 'b' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertSame( array(), array_map( static fn( PreviewRow $row ): ?string => $row->note, array_filter( $preview->rows, static fn( PreviewRow $row ): bool => null !== $row->note ) ) );
		$this->assertTrue( $outcome->saved, (string) wp_json_encode( $outcome->errors ) );
		$this->store->forget();
		$this->assertSame( 'See [reusable_value name="b"]', $this->store->find( 'a' )?->value );
		$this->assertSame( 'Plain', $this->store->find( 'b' )?->value );
	}

	/**
	 * When a chosen row would close a loop through a value of the site, restoreBackup should refuse.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_refuses_a_loop_through_a_value_of_the_site(): void {
		// Arrange.
		$this->make( 'b', Type::FormattedText, 'See [reusable_value name="a"]' );
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ) ) ) );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'a' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertSame( 'loop', $outcome->errors['form'] ?? '' );
		$this->assertSame( array( 'a', 'b', 'a' ), $outcome->loop );
		$this->assertNull( $this->store->find( 'a' ) );
	}

	/**
	 * When a chosen row fails the row checks, restoreBackup should refuse with that code and write nothing.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_checks_every_chosen_row_again(): void {
		// Arrange.
		$this->make( 'phone', Type::ShortText, 'a' );
		$before = $this->snapshot();
		$seen   = $this->history->latestIdOfSource( 'value' );
		$good   = new RestoreItem( 'good', Type::ShortText, 'x', '{"max_length":200}', 'L', 'D' );
		$wrong  = new RestoreItem( 'phone', Type::WholeNumber, '5', '{}', 'L', 'D' );

		// Act.
		$outcome = $this->store->restoreBackup( array( $good, $wrong ), $seen, 'backup.json', $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'type_fixed', $outcome->errors['form'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * When no row is chosen, restoreBackup should refuse with nothing_to_restore.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_refuses_an_empty_choice(): void {
		// Arrange & Act.
		$outcome = $this->store->restoreBackup( array(), 0, 'backup.json', $this->actor );

		// Assert.
		$this->assertFalse( $outcome->saved );
		$this->assertSame( 'nothing_to_restore', $outcome->errors['form'] );
	}

	/**
	 * When a value is required, restoreBackup should write only its value, and never its limits, label or description.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_writes_only_the_value_of_a_required_value(): void {
		// Arrange.
		$this->makeRequired();
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'seats', 'whole-number', '7', array( 'max' => 3 ), 'Other label', 'Other description.' ) ) ) );
		$before  = $this->history->latestIdOfSource( 'value' );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'seats' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$seats = $this->store->find( 'seats' );
		$this->assertInstanceOf( StoredValue::class, $seats );
		$this->assertSame( '7', $seats->value );
		$this->assertSame( '{"max":10}', $seats->limits );
		$this->assertSame( 'Seats', $seats->label );
		$this->assertSame( 'How many seats.', $seats->description );
		$this->assertSame( array( 'value' ), array_map( static fn( HistoryEntry $entry ): string => $entry->field, $this->entriesAfter( $before ) ) );
	}

	/**
	 * When the site has a value the file lacks, restoreBackup should leave it alone.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_leaves_a_value_missing_from_the_file_alone(): void {
		// Arrange.
		$this->make( 'extra', Type::ShortText, 'keep me' );
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'other', 'short-text', 'x' ) ) ) );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'other' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertSame( 'keep me', $this->store->find( 'extra' )?->value );
	}

	/**
	 * When the file also holds history and store entries, restoreBackup should not import them.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_never_imports_history_or_store_entries(): void {
		// Arrange.
		global $wpdb;
		$entry   = array(
			'id'           => 99999,
			'source'       => 'coupon',
			'item'         => '456',
			'field'        => 'amount',
			'old'          => '5',
			'new'          => '6',
			'change_type'  => 'Edit',
			'user_id'      => 1,
			'user_name'    => 'Someone',
			'created_at'   => '2026-12-24T12:00:00Z',
			'reason'       => '',
			'route'        => 'admin',
			'restore_id'   => null,
			'restore_file' => null,
		);
		$json    = $this->fileOf(
			array( $this->rowOf( 'phone', 'short-text', 'x' ) ),
			array(
				'history'     => array( $entry, array_merge( $entry, array( 'source' => 'value', 'item' => 'phone', 'id' => 99998 ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
				'woocommerce' => array( array( 'source' => 'coupon', 'item' => '456', 'fields' => array( 'amount' => '20' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
			)
		);
		$preview = $this->previewOf( $json );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'phone' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertTrue( $outcome->saved );
		$this->assertSame( 5, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->db->table( 'history' ) ) ), 'Only the five entries of the new value.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source <> %s OR id >= 99998', $this->db->table( 'history' ), 'value' ) ) );
	}

	/**
	 * When a deleted value comes back from a file, restoreBackup should create it with all five fields.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_it_brings_back_a_deleted_value(): void {
		// Arrange.
		$this->make( 'gone', Type::ShortText, 'a' );
		$this->store->delete( 'gone', $this->versionOf( 'gone' ), static fn(): array => array(), $this->actor );
		$preview = $this->previewOf( $this->fileOf( array( $this->rowOf( 'gone', 'short-text', 'back', array(), 'Gone', 'Was deleted.' ) ) ) );

		// Act.
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, array( 'gone' ) ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertSame( 'add', $preview->rows[0]->status );
		$this->assertTrue( $outcome->saved );
		$this->assertSame( 'back', $this->store->find( 'gone' )?->value );
	}

	/**
	 * When a backup is exported, values are deleted or changed, and the file is restored, the values should match the file again.
	 *
	 * Method under test: {@see ValueStore::restoreBackup()}
	 */
	public function test_a_round_trip_brings_the_values_back(): void {
		// Arrange.
		$this->make( 'phone', Type::ShortText, '555-0100' );
		$this->make( 'hours', Type::NumberRange, array( '8', '10' ) );
		$this->make( 'seats', Type::WholeNumber, '5' );
		$this->make( 'note', Type::FormattedText, 'See [reusable_value name="phone"]' );
		$wanted = $this->valuesOf();
		$text   = '';
		( new Exporter( $this->store, $this->history, fn(): Sources => new Sources( new ValueSource( $this->store, static fn(): string => '' ) ) ) )->write(
			static function ( string $piece ) use ( &$text ): void {
				$text .= $piece;
			}
		);
		$this->store->delete( 'hours', $this->versionOf( 'hours' ), static fn(): array => array(), $this->actor );
		$this->store->delete( 'seats', $this->versionOf( 'seats' ), static fn(): array => array(), $this->actor );
		$this->store->update( new Draft( 'phone', Type::ShortText, 'changed', Limits::fromArray( Type::ShortText, array() ), 'A label', 'A description.' ), $this->versionOf( 'phone' ), $this->actor );
		$preview = $this->previewOf( $text );

		// Act.
		$chosen  = array_values( array_map( static fn( PreviewRow $row ): string => $row->name, array_filter( $preview->rows, static fn( PreviewRow $row ): bool => $row->checked ) ) );
		$outcome = $this->store->restoreBackup( $this->itemsOf( $preview, $chosen ), $preview->seenLatestId, 'backup.json', $this->actor );

		// Assert.
		$this->assertSame( array( 'hours', 'phone', 'seats' ), $chosen );
		$this->assertTrue( $outcome->saved );
		$this->assertSame( $wanted, $this->valuesOf() );
	}

	// endregion restoreBackup

	/**
	 * Creates a value through the store.
	 *
	 * @param string                   $name  The name.
	 * @param Type                     $type  The type.
	 * @param string|array<int,string> $value What was typed.
	 */
	private function make( string $name, Type $type, string|array $value ): void {
		$outcome = $this->store->create( new Draft( $name, $type, $value, Limits::fromArray( $type, array() ), 'A label', 'A description.' ), $this->actor );
		$this->assertTrue( $outcome->saved, 'The test value could not be created.' );
	}

	/**
	 * Makes `seats` a required value with the limit 10, and creates it with the value 5.
	 */
	private function makeRequired(): void {
		$limits = Limits::fromArray( Type::WholeNumber, array( 'max' => 10 ) );
		$this->store->create( new Draft( 'seats', Type::WholeNumber, '5', $limits, 'Seats', 'How many seats.' ), $this->actor );
		$this->store->create( new Draft( 'beds', Type::WholeNumber, '5', $limits, 'Beds', 'How many beds.' ), $this->actor );
		$this->store->create( new Draft( 'rooms', Type::WholeNumber, '5', $limits, 'Rooms', 'How many rooms.' ), $this->actor );
		$this->store->setRequired(
			array(
				'seats' => new Registration( 'seats', Type::WholeNumber, '5', $limits, 'Seats', 'How many seats.' ),
				'beds'  => new Registration( 'beds', Type::WholeNumber, '5', $limits, 'Beds', 'How many beds.' ),
				'rooms' => new Registration( 'rooms', Type::WholeNumber, '5', $limits, 'Rooms', 'How many rooms.' ),
			)
		);
	}

	/**
	 * Gives the preview of a file's text.
	 *
	 * @param string $json The file.
	 */
	private function previewOf( string $json ): RestorePreview {
		$file = BackupFile::parse( $json );
		$this->assertInstanceOf( BackupFile::class, $file );
		return RestorePreview::of( $file, $this->store, $this->history );
	}

	/**
	 * Gives the items of the named rows.
	 *
	 * @param RestorePreview $preview The preview.
	 * @param list<string>   $names   The names.
	 * @return list<RestoreItem>
	 */
	private function itemsOf( RestorePreview $preview, array $names ): array {
		$items = array();
		foreach ( $preview->rows as $row ) {
			if ( in_array( $row->name, $names, true ) && null !== $row->item ) {
				$items[] = $row->item;
			}
		}

		return $items;
	}

	/**
	 * Gives the version of a value, which is the ID of its newest entry.
	 *
	 * @param string $name The name.
	 */
	private function versionOf( string $name ): int {
		$this->store->forget();

		return $this->store->find( $name )->version ?? 0;
	}

	/**
	 * Gives every history entry after an ID, oldest first.
	 *
	 * @param int $id The last ID to leave out.
	 * @return list<HistoryEntry>
	 */
	private function entriesAfter( int $id ): array {
		$entries = array_filter( $this->history->page( new HistoryQuery(), 1000 ), static fn( HistoryEntry $entry ): bool => $entry->id > $id );

		return array_values( array_reverse( $entries ) );
	}

	/**
	 * Gives the stored values and the history as they are, to compare before and after.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(): array {
		global $wpdb;

		return array(
			'values'  => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name', $this->db->table( 'values' ) ), ARRAY_A ),
			'history' => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $this->db->table( 'history' ) ), ARRAY_A ),
		);
	}

	/**
	 * Gives the five fields of every value, by name.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function valuesOf(): array {
		$this->store->forget();
		$out = array();
		foreach ( $this->store->all() as $name => $stored ) {
			$out[ (string) $name ] = $stored->fields();
		}

		return $out;
	}
}

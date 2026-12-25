<?php
/**
 * Tests for reading a backup file.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Backup;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\Backup\BackupFile;
use ReusableValues\Backup\RestoreItem;
use ReusableValues\Core\Type;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Parses files and checks what is refused, what is ignored, and which rows can never be restored.
 */
final class BackupFileTest extends IntegrationTestCase {

	use BackupFixtures;

	// region parse

	/**
	 * When the file is a whole backup, parse should keep every value row, with an item for each row that can be restored.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_it_reads_a_whole_file(): void {
		// Arrange.
		$json = $this->fileOf(
			array(
				$this->rowOf( 'phone', 'short-text', '555-0100', array( 'max_length' => 50 ), 'Phone', 'The phone number.' ),
				$this->rowOf( 'guests', 'number-range', '[8,10]' ),
			)
		);

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertCount( 2, $file->rows );
		$item = $file->rows[0]['item'];
		$this->assertInstanceOf( RestoreItem::class, $item );
		$this->assertSame( 'phone', $item->name );
		$this->assertSame( Type::ShortText, $item->type );
		$this->assertSame( '555-0100', $item->value );
		$this->assertSame( '{"max_length":50}', $item->limits );
		$this->assertSame( 'Phone', $item->label );
		$this->assertSame( 'The phone number.', $item->description );
		$this->assertNull( $file->rows[0]['problem'] );
		$this->assertSame( '[8,10]', $file->rows[1]['value'] );
	}

	/**
	 * When the file is refused, parse should give the code that says why.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 *
	 * @param string $json The file's text.
	 * @param string $code The code expected.
	 */
	#[DataProvider( 'provide_refused_files' )]
	public function test_it_refuses_a_file_that_is_not_a_backup( string $json, string $code ): void {
		// Arrange & Act.
		$result = BackupFile::parse( $json );

		// Assert.
		$this->assertSame( $code, $result );
	}

	/**
	 * Gives the texts of files that are refused and the code each one gets.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function provide_refused_files(): array {
		$good = array(
			'name'        => 'phone',
			'type'        => 'short-text',
			'value'       => 'a',
			'limits'      => array(),
			'label'       => 'L',
			'description' => 'D',
		);
		$file = static fn( array $change ): string => (string) json_encode(
			array_merge(
				array(
					'format'         => 'reusable-values-backup',
					'format_version' => 1,
					'values'         => array( $good ),
				),
				$change
			)
		);
		$row  = static fn( array $change ): string => $file( array( 'values' => array( array_merge( $good, $change ) ) ) );
		$gone = static function ( string $key ) use ( $good, $file ): string {
			$without = $good;
			unset( $without[ $key ] );
			return $file( array( 'values' => array( $without ) ) );
		};

		return array(
			'not JSON'                  => array( 'this is not JSON', 'backup_not_json' ),
			'an empty text'             => array( '', 'backup_not_json' ),
			'JSON that is a number'     => array( '5', 'backup_not_json' ),
			'another format'            => array( $file( array( 'format' => 'something-else' ) ), 'backup_wrong_format' ),
			'a newer version'           => array( $file( array( 'format_version' => 2 ) ), 'backup_newer' ),
			'no format'                 => array( (string) json_encode( array( 'format_version' => 1, 'values' => array() ) ), 'backup_missing' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
			'no values list'            => array( (string) json_encode( array( 'format' => 'reusable-values-backup', 'format_version' => 1 ) ), 'backup_missing' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
			'a row without a name'      => array( $gone( 'name' ), 'backup_missing' ),
			'a row without a value'     => array( $gone( 'value' ), 'backup_missing' ),
			'a format that is a number' => array( $file( array( 'format' => 5 ) ), 'backup_wrong_types' ),
			'a version that is text'    => array( $file( array( 'format_version' => 'one' ) ), 'backup_wrong_types' ),
			'values that are text'      => array( $file( array( 'values' => 'many' ) ), 'backup_wrong_types' ),
			'a row that is text'        => array( $file( array( 'values' => array( 'phone' ) ) ), 'backup_wrong_types' ),
			'a name that is a number'   => array( $row( array( 'name' => 5 ) ), 'backup_wrong_types' ),
			'a value that is a number'  => array( $row( array( 'value' => 10 ) ), 'backup_wrong_types' ),
			'limits that are a number'  => array( $row( array( 'limits' => 3 ) ), 'backup_wrong_types' ),
			'a name listed twice'       => array( $file( array( 'values' => array( $good, $good ) ) ), 'backup_duplicate' ),
		);
	}

	/**
	 * When the text is longer than the limit, parse should refuse it without reading it.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_it_refuses_a_file_over_the_size_limit(): void {
		// Arrange.
		$json = str_repeat( ' ', BackupFile::MAX_BYTES + 1 );

		// Act.
		$result = BackupFile::parse( $json );

		// Assert.
		$this->assertSame( 'backup_too_big', $result );
		$this->assertSame( 32 * 1024 * 1024, BackupFile::MAX_BYTES );
	}

	/**
	 * When the file has keys this version does not know, parse should ignore them.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_it_ignores_unknown_keys(): void {
		// Arrange.
		$row           = $this->rowOf( 'phone', 'short-text', 'a' );
		$row['future'] = array( 'anything' );
		// The unknown key sits before the values, where the plugin writes its own header keys: a file that ends in anything but the history's list is cut short.
		$json = str_replace( '"values":', '"extra":true,"values":', $this->fileOf( array( $row ) ) );

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertCount( 1, $file->rows );
		$this->assertNotNull( $file->rows[0]['item'] );
	}

	/**
	 * When a file of about 6 MB is parsed, parse should accept it and keep the value rows.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_it_parses_a_file_of_six_megabytes(): void {
		// Arrange.
		$history = array_fill(
			0,
			40000,
			array(
				'id'           => 1,
				'source'       => 'value',
				'item'         => 'phone',
				'field'        => 'value',
				'old'          => 'one',
				'new'          => 'two',
				'change_type'  => 'Edit',
				'user_id'      => 1,
				'user_name'    => 'Someone',
				'created_at'   => '2026-12-24T12:00:00Z',
				'reason'       => '',
				'route'        => 'admin',
				'restore_id'   => null,
				'restore_file' => null,
			)
		);
		$json    = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'a' ) ), array( 'history' => $history ) );

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertGreaterThan( 5 * 1024 * 1024, strlen( $json ) );
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertCount( 1, $file->rows );
	}

	/**
	 * When a file of the biggest size has a long history, parse should read its values under a 256 MB memory limit, because it decodes only the part before the store's entries.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_a_file_near_the_size_limit_with_a_long_history_is_read_in_little_memory(): void {
		// Arrange & Act.
		$lines = explode( "\n", $this->runWp( 'parse-big-backup.php', array( 'marker', '137000' ), array(), '256M' ) );

		// Assert.
		$this->assertSame( 'parsed 1', $lines[1], implode( "\n", $lines ) );
		$size = (int) substr( $lines[2], 5 );
		$this->assertGreaterThan( 32000000, $size );
		$this->assertLessThanOrEqual( BackupFile::MAX_BYTES, $size );
	}

	/**
	 * When a file was reformatted by hand, so that it has no marker between the values and the rest, parse should read it whole if the memory is enough.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_a_reformatted_file_is_read_whole_when_memory_allows(): void {
		// Arrange & Act.
		$lines = explode( "\n", $this->runWp( 'parse-big-backup.php', array( 'spaced', '1000' ), array(), '256M' ) );

		// Assert.
		$this->assertSame( 'parsed 1', $lines[1], implode( "\n", $lines ) );
	}

	/**
	 * When a file was reformatted by hand and is too big to decode in the memory left, parse should refuse it with a message, and not run out of memory.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_a_reformatted_file_too_big_for_the_memory_is_refused(): void {
		// Arrange & Act.
		$lines = explode( "\n", $this->runWp( 'parse-big-backup.php', array( 'spaced', '95000' ), array(), '256M' ) );

		// Assert.
		$this->assertSame( 'refused backup_low_memory', $lines[1], implode( "\n", $lines ) );
	}

	/**
	 * When a file has the marker but does not end the way the plugin ends its files, parse should refuse it as cut short.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 *
	 * @param string $cut How the file ends.
	 */
	#[DataProvider( 'provide_cut_files' )]
	public function test_a_file_cut_short_is_refused_with_its_own_message( string $cut ): void {
		// Arrange.
		$whole = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'a' ) ), array( 'history' => array( array( 'id' => 1 ), array( 'id' => 2 ) ) ) );
		$json  = substr( $whole, 0, (int) strpos( $whole, '"history"' ) ) . $cut;

		// Act.
		$result = BackupFile::parse( $json );

		// Assert.
		$this->assertSame( 'backup_cut_short', $result );
	}

	/**
	 * Gives the ends of files that stop before the plugin's last two characters.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_cut_files(): array {
		return array(
			'after the marker of the history' => array( '"history":[{"id":1},{"id":' ),
			'at the end of the history list'  => array( '"history":[{"id":1},{"id":2}]' ),
			'with the braces missing'         => array( '"history":[' ),
			'with nothing after the list'     => array( '' ),
		);
	}

	/**
	 * When the text of a value holds the marker, parse should still keep the value whole, because inside a JSON text a quote is written with a backslash.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_a_value_that_holds_the_marker_text_is_kept_whole(): void {
		// Arrange.
		$text = 'before ],"woocommerce":[ after';
		$json = $this->fileOf( array( $this->rowOf( 'phone', 'long-text', $text ), $this->rowOf( 'second', 'short-text', 'b' ) ) );

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertCount( 2, $file->rows );
		$this->assertSame( $text, $file->rows[0]['value'] );
	}

	/**
	 * When the part after the values is damaged but the file ends the right way, parse should still read the values, because a restore never reads the rest.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_it_does_not_read_the_part_a_restore_never_uses(): void {
		// Arrange.
		$whole = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'a' ) ) );
		$json  = substr( $whole, 0, (int) strpos( $whole, '"woocommerce"' ) ) . '"woocommerce":[not json at all],"history":[{{]}';

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertCount( 1, $file->rows );
	}

	/**
	 * When the file ends with a line break after the last brace, parse should still accept it.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_a_line_break_after_the_end_is_accepted(): void {
		// Arrange.
		$json = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'a' ) ) ) . "\n";

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
	}

	/**
	 * When limits are an empty list or hold null bounds, parse should accept them and leave out the absent bounds.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 */
	public function test_it_accepts_empty_list_and_null_bounds_as_limits(): void {
		// Arrange.
		$json = $this->fileOf(
			array(
				$this->rowOf( 'seats', 'whole-number', '5', array() ),
				$this->rowOf( 'rooms', 'whole-number', '5', array( 'min' => null, 'max' => 10 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
				$this->rowOf( 'slots', 'whole-number', '5', array( 'min' => null, 'max' => null ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
			)
		);

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertSame( '{}', $file->rows[0]['item']?->limits );
		$this->assertSame( '{"max":10}', $file->rows[1]['item']?->limits );
		$this->assertSame( '{}', $file->rows[2]['item']?->limits );
	}

	/**
	 * When a row is damaged, parse should still read the file and mark that row with the reason it cannot be restored.
	 *
	 * Method under test: {@see BackupFile::parse()}
	 *
	 * @param array<string,mixed> $row    The row.
	 * @param string              $reason The reason expected.
	 */
	#[DataProvider( 'provide_damaged_rows' )]
	public function test_a_damaged_row_cannot_be_restored_and_the_rest_can( array $row, string $reason ): void {
		// Arrange.
		$json = $this->fileOf( array( $row, $this->rowOf( 'fine', 'short-text', 'a' ) ) );

		// Act.
		$file = BackupFile::parse( $json );

		// Assert.
		$this->assertInstanceOf( BackupFile::class, $file );
		$this->assertCount( 2, $file->rows );
		$this->assertNull( $file->rows[0]['item'] );
		$this->assertSame( $reason, $file->rows[0]['problem'] );
		$this->assertNotNull( $file->rows[1]['item'] );
	}

	/**
	 * Gives damaged rows and the reason each one gets.
	 *
	 * @return array<string,array{array<string,mixed>,string}>
	 */
	public static function provide_damaged_rows(): array {
		$base = array(
			'name'        => 'phone',
			'type'        => 'short-text',
			'value'       => 'a',
			'limits'      => array(),
			'label'       => 'L',
			'description' => 'D',
		);

		return array(
			'an unknown type'          => array( array_merge( $base, array( 'type' => 'colour' ) ), 'type_unknown' ),
			'a limit that is text'     => array( array_merge( $base, array( 'limits' => array( 'max_length' => 'many' ) ) ), 'limits_invalid' ),
			'a limit the type lacks'   => array( array_merge( $base, array( 'limits' => array( 'min' => 1 ) ) ), 'limits_invalid' ),
			'limits that are not JSON' => array( array_merge( $base, array( 'limits' => 'not json' ) ), 'limits_invalid' ),
			'an invalid name'          => array( array_merge( $base, array( 'name' => 'Not Valid' ) ), 'name_invalid' ),
			'an invalid name and type' => array( array_merge( $base, array( 'name' => '1abc', 'type' => 'colour' ) ), 'name_invalid' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		);
	}

	// endregion parse
}

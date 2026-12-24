<?php
/**
 * Tests for the history's CSV file, and the request that sends it.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Admin\EntryView;
use ReusableValues\Admin\HistoryCsv;
use ReusableValues\Admin\HistoryTab;
use ReusableValues\Plugin;
use ReusableValues\RouteDetector;
use ReusableValues\Store\HistoryQuery;

/**
 * Writes the file with a recording print function, and sends it through the tab with recording header and finish functions, so that nothing real is sent or ended.
 */
final class HistoryCsvTest extends AdminTestCase {

	use HistoryFixtures;

	/**
	 * The header lines the tab sent.
	 *
	 * @var list<string>
	 */
	private array $headers = array();

	/**
	 * How many times the tab ended the request.
	 *
	 * @var int
	 */
	private int $finished = 0;

	/**
	 * Signs in a manager and clears what the recorders saw.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
		$this->headers  = array();
		$this->finished = 0;
	}

	// region write

	/**
	 * When the history holds 2,500 entries, write should print the byte order mark, the header, and every entry in chunks of 1,000.
	 *
	 * Method under test: {@see HistoryCsv::write()}
	 */
	public function test_it_writes_every_entry_in_chunks_of_a_thousand(): void {
		// Arrange.
		$this->manyEntries( 2500 );
		$printed = array();

		// Act.
		$this->csv()->write(
			new HistoryQuery( array( 'value' ) ),
			static function ( string $text ) use ( &$printed ): void {
				$printed[] = $text;
			}
		);

		// Assert.
		$this->assertCount( 5, $printed );
		$this->assertSame( "\xEF\xBB\xBF", $printed[0] );
		$rows = $this->rowsOf( implode( '', array_slice( $printed, 1 ) ) );
		$this->assertCount( 2501, $rows );
		$this->assertSame( 'Time (UTC)', $rows[0][1] );
		$this->assertSame( 'Time (site)', $rows[0][2] );
		$this->assertCount( 2500, array_unique( array_column( array_slice( $rows, 1 ), 0 ) ) );
		$this->assertSame( '2026-06-01 12:00:00', $rows[1][1] );
	}

	/**
	 * When a text could run as a formula in a spreadsheet, write should put an apostrophe in front of it.
	 *
	 * Method under test: {@see HistoryCsv::write()}
	 */
	public function test_it_neutralizes_formulas(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', '=1+1', '-5+2', 'Edit', 3, '@Ann', '2026-06-01 12:00:00', "\t=cmd", 4, '+file.json' );
		$out = '';

		// Act.
		$this->csv()->write(
			new HistoryQuery( array( 'value' ) ),
			static function ( string $text ) use ( &$out ): void {
				$out .= $text;
			}
		);

		// Assert.
		$row = $this->rowsOf( substr( $out, 3 ) )[1];
		$this->assertContains( "'=1+1", $row );
		$this->assertContains( "'-5+2", $row );
		$this->assertContains( "'@Ann", $row );
		$this->assertContains( "'\t=cmd", $row );
		$this->assertContains( "'+file.json", $row );
	}

	/**
	 * When a query has no sources, write should print the header and no entries, because an empty list would mean every source.
	 *
	 * Method under test: {@see HistoryCsv::write()}
	 */
	public function test_an_empty_source_list_writes_no_rows(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$out = '';

		// Act.
		$this->csv()->write(
			new HistoryQuery( array() ),
			static function ( string $text ) use ( &$out ): void {
				$out .= $text;
			}
		);

		// Assert.
		$this->assertCount( 1, $this->rowsOf( substr( $out, 3 ) ) );
	}

	/**
	 * When an entry has a change type and a route this version does not know, write should still print it, as Unknown.
	 *
	 * Method under test: {@see HistoryCsv::write()}
	 */
	public function test_an_entry_with_unknown_codes_is_still_written(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'value', 'a', 'b', 'FromANewerVersion', 0, '', '2026-06-01 12:00:00', '', null, null, 'telepathy' );
		$printed = '';

		// Act.
		$this->csv()->write(
			new HistoryQuery( array( 'value' ) ),
			static function ( string $text ) use ( &$printed ): void {
				$printed .= $text;
			}
		);

		// Assert.
		$rows = $this->rowsOf( substr( $printed, 3 ) );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Unknown', $rows[1][9] );
		$this->assertSame( 'Unknown', $rows[1][12] );
		$this->assertSame( 'b', $rows[1][8] );
	}

	/**
	 * When the entries name many products, write should read their titles with a query for each chunk, not a query for each product.
	 *
	 * Method under test: {@see HistoryCsv::write()}
	 */
	#[Group( 'woocommerce' )]
	public function test_the_titles_of_many_products_cost_one_query(): void {
		// Arrange.
		$names = array( 'Alpha', 'Bravo', 'Charlie', 'Delta' );
		$ids   = array();
		foreach ( $names as $name ) {
			$ids[] = $this->makeProduct( $name ); // Each product empties the history, so the entries come after.
		}
		foreach ( $ids as $id ) {
			$this->entry( 'product', (string) $id, 'regular_price', '10', '12' );
		}
		$singles = 0;
		$count   = static function ( string $query ) use ( &$singles ): string {
			if ( str_contains( $query, 'post_title AS title' ) && str_contains( $query, 'WHERE ID = ' ) ) {
				++$singles;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$printed = '';

		// Act.
		try {
			$this->csv()->write(
				new HistoryQuery( array( 'product' ) ),
				static function ( string $text ) use ( &$printed ): void {
					$printed .= $text;
				}
			);
		} finally {
			remove_filter( 'query', $count );
		}

		// Assert.
		$this->assertSame( 0, $singles );
		$rows = $this->rowsOf( substr( $printed, 3 ) );
		$this->assertCount( 5, $rows );
		$this->assertContains( 'Delta (' . $ids[3] . ')', array_column( $rows, 4 ) );
	}

	// endregion write

	// region handle

	/**
	 * When the tab handles a request for the CSV, it should send the headers, print the file with the same filters as the page, and end the request.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_the_tab_sends_the_file_with_the_pages_filters(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$this->entry( 'value', 'email', 'label', 'c', 'd' );

		// Act.
		$out = $this->download( array( 'item' => 'value:phone' ) );

		// Assert.
		$rows = $this->rowsOf( substr( $out, 3 ) );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'phone', $rows[1][4] );
		$this->assertSame( "\xEF\xBB\xBF", substr( $out, 0, 3 ) );
		$this->assertSame( 1, $this->finished );
		$this->assertContains( 'Content-Type: text/csv; charset=utf-8', $this->headers );
		$this->assertMatchesRegularExpression( '/^Content-Disposition: attachment; filename="reusable-values-history-\d{8}-\d{6}\.csv"$/m', implode( "\n", $this->headers ) );
	}

	/**
	 * When output was printed before the file, handle should discard it so that the file starts with the byte order mark.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_earlier_output_never_reaches_the_file(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		ob_start();
		$tab = $this->tab();
		echo 'junk before the file';
		ob_start();
		echo 'more junk';
		$this->prepareRequest( array() );

		// Act.
		$tab->handle();
		$out = (string) ob_get_clean();

		// Assert.
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $out );
		$this->assertStringNotContainsString( 'junk', $out );
	}

	/**
	 * When the token is wrong or missing, or the person lacks the permission, handle should refuse the CSV request and send nothing.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_the_csv_request_needs_a_token_and_the_permission(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );

		foreach ( array( 'missing', 'wrong', 'no permission' ) as $case ) {
			$this->headers = array();
			ob_start();
			$tab = $this->tab();
			$this->prepareRequest( array(), 'wrong' === $case ? 'abcdef1234' : ( 'missing' === $case ? '' : null ) );
			if ( 'no permission' === $case ) {
				$this->asRole( 'editor' );
			}

			// Act.
			$died = false;
			try {
				$tab->handle();
			} catch ( DieException ) {
				$died = true;
			} finally {
				$out = (string) ob_get_clean();
			}

			// Assert.
			$this->assertTrue( $died, $case );
			$this->assertSame( '', $out, $case );
			$this->assertSame( array(), $this->headers, $case );
			$this->assertSame( 0, $this->finished, $case );
		}
	}

	/**
	 * When a manager lacks the store's own permission, the file should hold no product or coupon row, also with no filter, and coupons should never show their code.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	#[Group( 'woocommerce' )]
	public function test_store_rows_follow_the_stores_permission_and_never_show_a_code(): void {
		// Arrange.
		$coupon_id = $this->makeCoupon( 'SECRETCODE' );
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$this->entry( 'coupon', (string) $coupon_id, 'amount', '5', '6' );
		$this->entry( 'product', '123', 'status', 'a', 'b' );

		// Act.
		$with = $this->download( array() );
		$this->asRole( 'editor' );
		wp_get_current_user()->add_cap( 'manage_reusable_values' );
		$without = $this->download( array() );

		// Assert.
		$this->assertCount( 4, $this->rowsOf( substr( $with, 3 ) ) );
		$this->assertStringContainsString( 'Coupon ' . $coupon_id, $with );
		$this->assertStringNotContainsString( 'SECRETCODE', $with );
		$this->assertCount( 2, $this->rowsOf( substr( $without, 3 ) ) );
		$this->assertStringNotContainsString( 'Coupon', $without );
	}

	/**
	 * When the filters ask for what the person may not see, handle should send a file with the header row and no entries.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_filter_for_what_the_person_may_not_see_gives_only_the_header(): void {
		// Arrange.
		$this->entry( 'product', '123', 'status', 'a', 'b' );
		$this->asRole( 'editor' );
		wp_get_current_user()->add_cap( 'manage_reusable_values' );

		// Act.
		$out = $this->download( array( 'item' => 'product:123' ) );

		// Assert.
		$this->assertCount( 1, $this->rowsOf( substr( $out, 3 ) ) );
		$this->assertSame( 1, $this->finished );
	}

	/**
	 * When the history cannot be read at all, the tab should send no file and no header, and the page should say that the history could not be read.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_a_failed_read_sends_no_file_and_shows_an_error(): void {
		// Arrange.
		global $wpdb;
		$table = $wpdb->prefix . 'reusable_values_history';
		$moved = $table . '_moved';
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The test takes the table away for a moment.
		$wpdb->query( "RENAME TABLE `{$table}` TO `{$moved}`" );

		// Act.
		try {
			[ $out, $html ] = $this->downloadAndRender( array() );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table goes back.
			$wpdb->query( "RENAME TABLE `{$moved}` TO `{$table}`" );
		}

		// Assert.
		$this->assertSame( '', $out );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
		$this->assertStringContainsString( 'The history could not be read.', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
	}

	/**
	 * When the server's temporary storage refuses a write, the tab should send no file, and the page should blame the storage, not the database.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_a_refused_write_sends_no_file_and_blames_the_storage(): void {
		// Arrange.
		stream_wrapper_register( 'rvfull', RefusingStream::class );
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );
		$this->prepareRequest( array() );
		ob_start();
		$tab = $this->tab( static fn() => fopen( 'rvfull://file', 'w+' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream that refuses.

		// Act.
		try {
			$tab->handle();
			$out = (string) ob_get_contents();
			ob_clean();
			$tab->render();
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			stream_wrapper_unregister( 'rvfull' );
		}

		// Assert.
		$this->assertSame( '', $out );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
		$this->assertStringContainsString( 'temporary storage', $html );
		$this->assertStringNotContainsString( 'The history could not be read.', $html );
	}

	/**
	 * When the history cannot be read after the first thousand entries were read, the tab should send nothing of the file, so that no cut file can pass for a whole one.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_a_read_that_fails_half_way_sends_no_file(): void {
		// Arrange.
		$this->manyEntries( 2500 );
		$reads = 0;
		$break = static function ( string $query ) use ( &$reads ): string {
			if ( str_contains( $query, 'reusable_values_history' ) && str_contains( $query, 'LIMIT' ) && str_contains( $query, 'ORDER BY' ) ) {
				++$reads;
				if ( 2 === $reads ) {
					return 'SELECT * FROM reusable_values_does_not_exist';
				}
			}
			return $query;
		};
		add_filter( 'query', $break );

		// Act.
		try {
			[ $out, $html ] = $this->downloadAndRender( array() );
		} finally {
			remove_filter( 'query', $break );
		}

		// Assert.
		$this->assertGreaterThanOrEqual( 2, $reads );
		$this->assertSame( '', $out );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
		$this->assertStringContainsString( 'The history could not be read.', $html );
	}

	/**
	 * When the file is sent, the headers should say its length, and the length should be the file's.
	 *
	 * Method under test: {@see HistoryTab::handle()}
	 */
	public function test_the_file_says_its_length(): void {
		// Arrange.
		$this->entry( 'value', 'phone', 'label', 'a', 'b' );

		// Act.
		$out = $this->download( array() );

		// Assert.
		$this->assertContains( 'Content-Length: ' . strlen( $out ), $this->headers );
	}

	// endregion handle

	/**
	 * Gives a writer.
	 */
	private function csv(): HistoryCsv {
		return new HistoryCsv( $this->historyReader(), new EntryView( static fn() => Plugin::sources() ) );
	}

	/**
	 * Makes a tab whose headers and end of request are recorded.
	 *
	 * @param callable():mixed|null $openStream Opens the stream that holds the file, or null for the default.
	 */
	private function tab( ?callable $openStream = null ): HistoryTab {
		$view = new EntryView( static fn() => Plugin::sources() );

		return new HistoryTab(
			$this->historyReader(),
			Plugin::store(),
			static fn() => Plugin::sources(),
			$view,
			new HistoryCsv( $this->historyReader(), $view ),
			new RouteDetector(),
			function (): void {
				++$this->finished;
			},
			function ( string $line ): void {
				$this->headers[] = $line;
			},
			$openStream
		);
	}

	/**
	 * Sets the request variables of a CSV request.
	 *
	 * @param array<string,string> $filters The filters.
	 * @param string|null          $nonce   The token to send, an empty text for none, or null for a genuine one.
	 */
	private function prepareRequest( array $filters, ?string $nonce = null ): void {
		$_GET = array_merge(
			array(
				'page'   => 'reusable-values',
				'tab'    => 'history',
				'rv_csv' => '1',
			),
			$filters
		);
		if ( '' !== $nonce ) {
			$_GET['_wpnonce'] = $nonce ?? wp_create_nonce( HistoryTab::CSV_NONCE );
		}
		$_GET     = wp_slash( $_GET );
		$_REQUEST = $_GET;
	}

	/**
	 * Requests the file as the current person and gives what was printed.
	 *
	 * @param array<string,string> $filters The filters.
	 */
	private function download( array $filters ): string {
		ob_start();
		$tab = $this->tab();
		$this->prepareRequest( $filters );
		try {
			$tab->handle();
		} finally {
			$out = (string) ob_get_clean();
		}

		return $out;
	}

	/**
	 * Requests the file as the current person, then prints the page, and gives what was sent and what the page printed.
	 *
	 * @param array<string,string> $filters The filters.
	 * @return array{0:string,1:string}
	 */
	private function downloadAndRender( array $filters ): array {
		ob_start();
		$tab = $this->tab();
		$this->prepareRequest( $filters );
		try {
			$tab->handle();
			$sent = (string) ob_get_contents();
			ob_clean();
			$tab->render();
			$page = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		return array( $sent, $page );
	}

	/**
	 * Reads CSV text into rows.
	 *
	 * @param string $csv The text, without the byte order mark.
	 * @return list<list<string>>
	 */
	private function rowsOf( string $csv ): array {
		$stream = fopen( 'php://temp', 'w+' );
		$this->assertNotFalse( $stream );
		fwrite( $stream, $csv );
		rewind( $stream );
		$rows = array();
		$row  = fgetcsv( $stream, 0, ',', '"', '' );
		while ( false !== $row ) {
			$rows[] = array_map( 'strval', $row );
			$row    = fgetcsv( $stream, 0, ',', '"', '' );
		}
		fclose( $stream );

		return $rows;
	}
}

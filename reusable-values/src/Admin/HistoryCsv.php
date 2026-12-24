<?php
/**
 * The History tab's CSV file.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\CsvCell;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;

/**
 * Writes the entries a query finds as CSV, newest first, 1,000 at a time so that a long history never has to fit in memory.
 */
final class HistoryCsv {

	/**
	 * How many entries one read gives.
	 */
	public const CHUNK = 1000;

	/**
	 * Creates the writer.
	 *
	 * @param History   $history The history.
	 * @param EntryView $view    Turns an entry into text.
	 */
	public function __construct(
		private readonly History $history,
		private readonly EntryView $view
	) {
	}

	/**
	 * Gives the names of the columns, translated.
	 *
	 * @return list<string>
	 */
	public static function columns(): array {
		return array(
			__( 'Entry ID', 'reusable-values' ),
			__( 'Time (UTC)', 'reusable-values' ),
			__( 'Time (site)', 'reusable-values' ),
			__( 'Source', 'reusable-values' ),
			__( 'Item', 'reusable-values' ),
			__( 'Item ID', 'reusable-values' ),
			__( 'Field', 'reusable-values' ),
			__( 'Old value', 'reusable-values' ),
			__( 'New value', 'reusable-values' ),
			__( 'Change', 'reusable-values' ),
			__( 'User', 'reusable-values' ),
			__( 'User ID', 'reusable-values' ),
			__( 'Route', 'reusable-values' ),
			__( 'Reason', 'reusable-values' ),
			__( 'Restore number', 'reusable-values' ),
			__( 'Restore file', 'reusable-values' ),
		);
	}

	/**
	 * Prints the byte order mark, the header row, and then every entry the query finds.
	 *
	 * Text a spreadsheet could run as a formula is neutralized with {@see CsvCell::safe()}.
	 *
	 * @param HistoryQuery          $query The entries to write. Its source list must not be empty: an empty list writes no rows.
	 * @param callable(string):void $emit Gets each piece of the file.
	 * @throws DbError When the entries cannot be read.
	 */
	public function write( HistoryQuery $query, callable $emit ): void {
		$this->writeEmpty( $emit );
		if ( array() === $query->sources ) {
			return; // An empty list would mean every source, so it means no rows instead.
		}
		$before = PHP_INT_MAX;
		$more   = true;
		while ( $more ) {
			$entries = $this->history->page( $query, self::CHUNK, $before );
			$count   = count( $entries );
			if ( 0 === $count ) {
				break;
			}
			$text = '';
			foreach ( $entries as $entry ) {
				$text .= self::line( $this->row( $entry ) );
			}
			$emit( $text );
			$before = $entries[ $count - 1 ]->id;
			$more   = $count >= self::CHUNK;
		}
	}

	/**
	 * Prints the byte order mark and the header row, and no entries. It is the file for a filter that asks for what the person may not see.
	 *
	 * @param callable(string):void $emit Gets each piece of the file.
	 */
	public function writeEmpty( callable $emit ): void {
		$emit( "\xEF\xBB\xBF" );
		$emit( self::line( array_map( array( CsvCell::class, 'safe' ), self::columns() ) ) );
	}

	/**
	 * Prints a last line that says the file is not whole, for an export whose read failed after the file had begun.
	 *
	 * @param callable(string):void $emit Gets each piece of the file.
	 */
	public function writeIncomplete( callable $emit ): void {
		$emit( self::line( array( CsvCell::safe( __( 'The file is incomplete: the history could not be read.', 'reusable-values' ) ) ) ) );
	}

	/**
	 * Gives the cells of one entry, each made safe.
	 *
	 * @param HistoryEntry $entry The entry.
	 * @return list<string>
	 */
	private function row( HistoryEntry $entry ): array {
		$cells = array(
			(string) $entry->id,
			$this->view->utcText( $entry ),
			$this->view->localText( $entry ),
			EntryView::sourceLabel( $entry->source ),
			$this->view->itemLabel( $entry->source, $entry->item ),
			$entry->item,
			$this->view->fieldLabel( $entry ),
			$this->view->oldText( $entry ),
			$this->view->newText( $entry ),
			EntryView::typeLabel( $entry->type ),
			$this->view->userLabel( $entry ),
			null === $entry->userId ? '' : (string) $entry->userId,
			EntryView::routeLabel( $entry->route ),
			$this->view->reason( $entry ),
			null === $entry->restoreId ? '' : (string) $entry->restoreId,
			$entry->restoreFile ?? '',
		);

		return array_map( array( CsvCell::class, 'safe' ), $cells );
	}

	/**
	 * Gives one line of CSV, with its line break.
	 *
	 * @param list<string> $cells The cells.
	 */
	private static function line( array $cells ): string {
		$stream = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A memory stream, not a file.
		if ( false === $stream ) {
			return '';
		}
		// The empty escape character is required: its default is deprecated in PHP 8.4.
		fputcsv( $stream, $cells, ',', '"', '' );
		rewind( $stream );
		$line = (string) stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.

		return $line;
	}
}

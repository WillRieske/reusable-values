<?php
/**
 * Writes the backup file.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Backup;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Source\Source;
use ReusableValues\Source\Sources;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;

/**
 * Prints the file as JSON, piece by piece, so that a long history never has to fit in memory. It holds what the current person may see.
 *
 * It holds the values, the store's own stored fields and every history entry. A restore reads only the values. Coupon codes are never
 * written: the sources do not read them.
 */
final class Exporter {

	/**
	 * How many entries or items one read gives.
	 */
	public const CHUNK = 1000;

	/**
	 * How the file's JSON is written. A byte that is not UTF-8 becomes the replacement character, and never turns the whole file into `false`.
	 */
	private const FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;

	/**
	 * Gives the sources.
	 *
	 * @var \Closure():Sources
	 */
	private \Closure $sources;

	/**
	 * Creates the exporter.
	 *
	 * @param ValueStore         $store    The values.
	 * @param History            $history  The history.
	 * @param callable():Sources $sources  Gives the sources. It is a function because they are built after the plugin starts.
	 */
	public function __construct(
		private readonly ValueStore $store,
		private readonly History $history,
		callable $sources
	) {
		$this->sources = \Closure::fromCallable( $sources );
	}

	/**
	 * Prints the whole file.
	 *
	 * @param callable(string):void $emit Gets each piece of the file.
	 * @throws DbError When the values cannot be read, before anything is printed, or when the history or a store item cannot be read. What was printed before is then not a whole file.
	 */
	public function write( callable $emit ): void {
		// Read first, so that a failure can still show an error page, and never passes for a site without values.
		$values = $this->store->readAllOrFail();
		$emit(
			'{"format":' . self::encode( BackupFile::FORMAT )
			. ',"format_version":' . BackupFile::VERSION
			. ',"created_at":' . self::encode( gmdate( 'Y-m-d\TH:i:s\Z' ) )
			. ',"plugin_version":' . self::encode( (string) constant( 'REUSABLE_VALUES_VERSION' ) )
			. ',"values":['
		);
		$first = true;
		foreach ( $values as $stored ) {
			$emit( ( $first ? '' : ',' ) . self::encode( self::valueRow( $stored ) ) );
			$first = false;
		}

		$visible = $this->visibleSources();
		$emit( '],"woocommerce":[' );
		$first = true;
		foreach ( $visible as $source ) {
			if ( in_array( 'value', $source->ids(), true ) ) {
				continue;
			}
			$this->writeItems( $source, $emit, $first );
		}

		$emit( '],"history":[' );
		$ids = array();
		foreach ( $visible as $source ) {
			array_push( $ids, ...$source->ids() );
		}
		$this->writeHistory( $ids, $emit );
		$emit( ']}' );
	}

	/**
	 * Gives the sources the current person may see.
	 *
	 * @return list<Source>
	 */
	private function visibleSources(): array {
		return ( $this->sources )()->visible();
	}

	/**
	 * Prints the stored fields of a source's items, a chunk at a time.
	 *
	 * @param Source                $source The source.
	 * @param callable(string):void $emit  Gets each piece.
	 * @param bool                  $first  Whether nothing has been printed in the list yet.
	 * @throws DbError When the items cannot be read.
	 */
	private function writeItems( Source $source, callable $emit, bool &$first ): void {
		$after = 0;
		while ( true ) {
			$items = $source->items( $after, self::CHUNK );
			$count = count( $items );
			if ( 0 === $count ) {
				return;
			}
			$read = $source->read( array_map( static fn( $item ): ItemKey => $item->key, $items ) );
			$text = '';
			foreach ( $items as $item ) {
				$fields = array_filter( $read[ (string) $item->key ] ?? array(), static fn( ?string $field ): bool => null !== $field );
				$text  .= ( $first ? '' : ',' ) . self::encode(
					array(
						'source' => $item->key->source,
						'item'   => $item->key->item,
						'fields' => (object) $fields,
					)
				);
				$first  = false;
				$after  = $item->id;
			}
			$emit( $text );
			if ( $count < self::CHUNK ) {
				return;
			}
		}
	}

	/**
	 * Prints the history entries of some sources, newest first, a chunk at a time.
	 *
	 * @param list<string>          $sources The history sources to include. An empty list prints no entries.
	 * @param callable(string):void $emit   Gets each piece.
	 * @throws DbError When the entries cannot be read.
	 */
	private function writeHistory( array $sources, callable $emit ): void {
		if ( array() === $sources ) {
			return;
		}
		$query  = new HistoryQuery( $sources );
		$before = PHP_INT_MAX;
		$first  = true;
		while ( true ) {
			$entries = $this->history->page( $query, self::CHUNK, $before );
			$count   = count( $entries );
			if ( 0 === $count ) {
				return;
			}
			$text = '';
			foreach ( $entries as $entry ) {
				$text .= ( $first ? '' : ',' ) . self::encode( self::entryRow( $entry ) );
				$first = false;
			}
			$emit( $text );
			if ( $count < self::CHUNK ) {
				return;
			}
			$before = $entries[ $count - 1 ]->id;
		}
	}

	/**
	 * Gives one value as the file holds it.
	 *
	 * The limits are a JSON object, so that an empty set is `{}`. Limits that are not an object, which only a direct database edit can make, are written as the stored text.
	 *
	 * @param StoredValue $stored The value.
	 * @return array<string,mixed>
	 */
	private static function valueRow( StoredValue $stored ): array {
		$limits = json_decode( $stored->limits, false );

		return array(
			'name'        => $stored->name,
			'type'        => $stored->type,
			'value'       => $stored->value,
			'limits'      => $limits instanceof \stdClass ? $limits : $stored->limits,
			'label'       => $stored->label,
			'description' => $stored->description,
		);
	}

	/**
	 * Gives one history entry as the file holds it.
	 *
	 * @param HistoryEntry $entry The entry.
	 * @return array<string,mixed>
	 */
	private static function entryRow( HistoryEntry $entry ): array {
		$time = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $entry->createdAt, new \DateTimeZone( 'UTC' ) );

		return array(
			'id'           => $entry->id,
			'source'       => $entry->source,
			'item'         => $entry->item,
			'field'        => $entry->field,
			'old'          => $entry->oldValue,
			'new'          => $entry->newValue,
			'change_type'  => $entry->type->value,
			'user_id'      => $entry->userId,
			'user_name'    => $entry->userName,
			'created_at'   => false === $time ? $entry->createdAt : $time->format( 'Y-m-d\TH:i:s\Z' ),
			'reason'       => $entry->reason,
			'route'        => $entry->route->value,
			'restore_id'   => $entry->restoreId,
			'restore_file' => $entry->restoreFile,
		);
	}

	/**
	 * Gives the JSON text of a value.
	 *
	 * @param mixed $data The value.
	 */
	private static function encode( mixed $data ): string {
		$text = wp_json_encode( $data, self::FLAGS );

		return false === $text ? 'null' : $text;
	}
}

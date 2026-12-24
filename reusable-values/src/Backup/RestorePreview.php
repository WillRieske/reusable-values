<?php
/**
 * What restoring a backup file would do, before anything is written.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Backup;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Shortcode\ValueRenderer;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;

/**
 * A row for each value in the file, with its status, and the number that tells whether the site changed since.
 */
final class RestorePreview {

	/**
	 * Creates the preview. Use {@see self::of()}.
	 *
	 * @param list<PreviewRow> $rows         The rows, in the order of the file.
	 * @param int              $seenLatestId The ID of the newest history entry of any value when the preview was made.
	 */
	private function __construct(
		public readonly array $rows,
		public readonly int $seenLatestId
	) {
	}

	/**
	 * Compares every value in the file with the site. It changes nothing.
	 *
	 * @param BackupFile $file    The file.
	 * @param ValueStore $store   The values of the site, whose rules judge each row.
	 * @param History    $history The history, for the number that tells whether the site changed since.
	 * @throws DbError When the site's values or history cannot be read.
	 */
	public static function of( BackupFile $file, ValueStore $store, History $history ): self {
		$seen = $history->latestIdOfSource( 'value' );
		$site = $store->all();

		$rows = array();
		foreach ( $file->rows as $row ) {
			$rows[] = self::rowOf( $row, $store, $site[ $row['name'] ] ?? null );
		}

		return new self( self::markLoops( $rows, $store ), $seen );
	}

	/**
	 * Judges one row of the file against the site.
	 *
	 * @param array{name:string,type:string,value:string,limits:string,label:string,description:string,item:?RestoreItem,problem:?string} $row  The row.
	 * @param ValueStore                                                                                                                  $store The store.
	 * @param StoredValue|null                                                                                                            $site The value on the site with this name, if any.
	 * @throws DbError When the history cannot be read.
	 */
	private static function rowOf( array $row, ValueStore $store, ?StoredValue $site ): PreviewRow {
		$item = $row['item'];
		$old  = null === $site ? '' : self::shown( $site->typeOrNull(), $site->value );
		$new  = self::shown( Type::tryFrom( $row['type'] ), $row['value'] );
		if ( null === $item ) {
			return new PreviewRow( $row['name'], PreviewRow::CANNOT, $row['problem'] ?? 'type_unknown', null, false, false, $old, $new, $row['label'], $row['description'], null );
		}
		$required = $store->isRequired( $item->name );
		$reason   = $store->checkBackupItem( $item );
		if ( null !== $reason ) {
			return new PreviewRow( $row['name'], PreviewRow::CANNOT, $reason, null, $required, false, $old, $new, $row['label'], $row['description'], null );
		}
		$status = null === $site ? PreviewRow::ADD : ( self::differs( $item, $site, $required ) ? PreviewRow::CHANGE : PreviewRow::SAME );

		return new PreviewRow( $row['name'], $status, null, null, $required, PreviewRow::SAME !== $status && ! $required, $old, $new, $row['label'], $row['description'], $item );
	}

	/**
	 * Tells whether restoring the item would change the value on the site. For a required value only the value counts.
	 *
	 * @param RestoreItem $item     The value in the file.
	 * @param StoredValue $site     The value on the site.
	 * @param bool        $required Whether plugin code depends on the value.
	 */
	private static function differs( RestoreItem $item, StoredValue $site, bool $required ): bool {
		if ( $item->value !== $site->value ) {
			return true;
		}

		return ! $required && ( $item->type->value !== $site->type || ! Limits::sameMeaning( $item->limits, $site->limits ) || Validator::trim( $item->label ) !== $site->label || Validator::trim( $item->description ) !== $site->description );
	}

	/**
	 * Gives a value as people read it.
	 *
	 * @param Type|null $type  The type, or null when it is unknown.
	 * @param string    $value The stored text.
	 */
	private static function shown( ?Type $type, string $value ): string {
		return null === $type ? $value : ValueRenderer::plain( $type, $value );
	}

	/**
	 * Unchecks the rows that would make values contain each other, and notes which other values are in the loop.
	 *
	 * One loop check covers the rows that start checked, laid over the values on the site.
	 *
	 * @param list<PreviewRow> $rows  The rows.
	 * @param ValueStore       $store The store.
	 * @return list<PreviewRow>
	 * @throws DbError When the values cannot be read.
	 */
	private static function markLoops( array $rows, ValueStore $store ): array {
		$items = array();
		foreach ( $rows as $row ) {
			if ( $row->checked && null !== $row->item ) {
				$items[] = $row->item;
			}
		}
		$loops = $store->loopsAmong( $items );
		if ( array() === $loops ) {
			return $rows;
		}

		return array_map(
			static function ( PreviewRow $row ) use ( $loops ): PreviewRow {
				if ( ! isset( $loops[ $row->name ] ) ) {
					return $row;
				}
				$others = array_values( array_unique( array_filter( $loops[ $row->name ], static fn( string $name ): bool => $name !== $row->name ) ) );

				return $row->inLoop( implode( ', ', $others ) );
			},
			$rows
		);
	}
}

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
		$site = $store->readAllOrFail(); // Fresh, so that a save since the request began is in it, and a failed read is not an empty site.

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
		$changes = null === $site ? self::fieldsOf( $item, $required ) : self::changesOf( $item, $site, $required );
		$status  = null === $site ? PreviewRow::ADD : ( array() !== $changes ? PreviewRow::CHANGE : PreviewRow::SAME );

		return new PreviewRow( $row['name'], $status, null, null, $required, PreviewRow::SAME !== $status && ! $required, $old, $new, $row['label'], $row['description'], $item, $changes );
	}

	/**
	 * Lists the fields that restoring a value that is not on the site would write, with the text in the file. For a required value only the value counts.
	 *
	 * @param RestoreItem $item     The value in the file.
	 * @param bool        $required Whether plugin code depends on the value.
	 * @return list<array{field:string,old:string,new:string}>
	 */
	private static function fieldsOf( RestoreItem $item, bool $required ): array {
		$fields = array(
			'value'       => self::shown( $item->type, $item->value ),
			'type'        => $item->type->value,
			'limits'      => $item->limits,
			'label'       => Validator::trim( $item->label ),
			'description' => Validator::trim( $item->description ),
		);
		$list   = array();
		foreach ( $fields as $field => $text ) {
			if ( ! $required || 'value' === $field ) {
				$list[] = array(
					'field' => $field,
					'old'   => '',
					'new'   => $text,
				);
			}
		}

		return $list;
	}

	/**
	 * Lists the fields that restoring the item would change, with the text on the site and in the file. For a required value only the value counts.
	 *
	 * A value shows as people read it, unless that text is the same on both sides (formatted text whose markup differs): then it shows the stored text.
	 *
	 * @param RestoreItem $item     The value in the file.
	 * @param StoredValue $site     The value on the site.
	 * @param bool        $required Whether plugin code depends on the value.
	 * @return list<array{field:string,old:string,new:string}> Empty when nothing would change.
	 */
	private static function changesOf( RestoreItem $item, StoredValue $site, bool $required ): array {
		$changes = array();
		if ( $item->value !== $site->value ) {
			$old = self::shown( $site->typeOrNull(), $site->value );
			$new = self::shown( $item->type, $item->value );
			if ( $old === $new ) {
				$old = $site->value;
				$new = $item->value;
			}
			$changes[] = array(
				'field' => 'value',
				'old'   => $old,
				'new'   => $new,
			);
		}
		if ( $required ) {
			return $changes;
		}
		if ( $item->type->value !== $site->type ) {
			$changes[] = array(
				'field' => 'type',
				'old'   => $site->type,
				'new'   => $item->type->value,
			);
		}
		if ( ! Limits::sameMeaning( $item->limits, $site->limits ) ) {
			$changes[] = array(
				'field' => 'limits',
				'old'   => $site->limits,
				'new'   => $item->limits,
			);
		}
		foreach ( array(
			'label'       => array( $site->label, Validator::trim( $item->label ) ),
			'description' => array( $site->description, Validator::trim( $item->description ) ),
		) as $field => $texts ) {
			if ( $texts[0] !== $texts[1] ) {
				$changes[] = array(
					'field' => $field,
					'old'   => $texts[0],
					'new'   => $texts[1],
				);
			}
		}

		return $changes;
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

<?php
/**
 * The permanent history of every change.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;

/**
 * Writes and reads history entries. Entries are never edited or deleted, apart from setting the restore number inside the transaction that creates them.
 */
final class History {

	/**
	 * How many items one query asks about at most.
	 */
	private const CHUNK = 200;

	/**
	 * Creates the history.
	 *
	 * @param Db        $db      The database.
	 * @param ChangeLog $changes Where saved changes are collected for announcing.
	 */
	public function __construct(
		private readonly Db $db,
		private readonly ChangeLog $changes
	) {
	}

	/**
	 * Appends one entry per changed field. Call it inside {@see Db::locked()}.
	 *
	 * Outside it, the entry and the change it belongs to would be saved separately, so this refuses. It also
	 * refuses the display-only Unknown change type and route, which only stand for codes read from the database.
	 * A write that fails throws {@see DbError}, which {@see Db::locked()} turns into a rollback.
	 *
	 * With a group, every entry gets the ID of the group's first entry as its restore number. A group
	 * belongs to one transaction: if that is rolled back, drop the group too.
	 *
	 * @param ItemKey                                  $item    The item.
	 * @param array<string,array{0:?string,1:?string}> $changed Old and new text of each changed field, in the order to write them.
	 * @param ChangeType                               $type    The kind of change.
	 * @param Actor                                    $actor   Who made it.
	 * @param string                                   $reason  The reason the person gave.
	 * @param RestoreGroup|null                        $group   The restore the entries belong to, if any.
	 * @return list<Change>
	 * @throws \LogicException When called outside {@see Db::locked()}, or with the Unknown change type or route.
	 */
	public function append( ItemKey $item, array $changed, ChangeType $type, Actor $actor, string $reason = '', ?RestoreGroup $group = null ): array {
		if ( ! $this->db->isLocking() ) {
			throw new \LogicException( 'History::append() must run inside Db::locked(), so that an entry and its change are saved together.' );
		}
		if ( ChangeType::Unknown === $type || Route::Unknown === $actor->route ) {
			throw new \LogicException( 'The Unknown change type and route are for display only and are never written.' );
		}
		$now     = gmdate( 'Y-m-d H:i:s' );
		$written = array();
		foreach ( $changed as $field => $texts ) {
			$field = (string) $field;
			$id    = $this->db->insert(
				'history',
				array(
					'source'       => $item->source,
					'item'         => $item->item,
					'field'        => $field,
					'old_value'    => $texts[0],
					'new_value'    => $texts[1],
					'change_type'  => $type->value,
					'user_id'      => $actor->userId,
					'user_name'    => $actor->userName,
					'created_at'   => $now,
					'reason'       => $reason,
					'route'        => $actor->route->value,
					'restore_id'   => $group?->number,
					'restore_file' => $group?->file,
				)
			);
			if ( null !== $group && null === $group->number ) {
				$this->db->update( 'history', array( 'restore_id' => $id ), array( 'id' => $id ) );
				$group->number = $id;
			}
			$written[] = new Change( $item, $field, $texts[0], $texts[1], $type, $id );
		}
		if ( array() !== $written ) {
			$this->db->onCommit( fn() => $this->changes->add( ...$written ) );
		}
		return $written;
	}

	/**
	 * Gives the latest new value of every field. It is empty when the item has no history.
	 *
	 * @param ItemKey $item The item.
	 * @return array<string,?string>
	 */
	public function latest( ItemKey $item ): array {
		return $this->fields( $item, PHP_INT_MAX );
	}

	/**
	 * Gives the latest new value of every field for many items, in one query for each 200 items.
	 *
	 * @param list<ItemKey> $items The items.
	 * @return array<string,array<string,?string>> Keyed by "source:item"; an item with no history gets an empty array.
	 */
	public function latestOf( array $items ): array {
		$out = array();
		foreach ( $items as $key ) {
			$out[ (string) $key ] = array();
		}
		$table = $this->db->table( 'history' );
		foreach ( array_chunk( $items, self::CHUNK ) as $chunk ) {
			$args = array( $table, $table );
			foreach ( $chunk as $key ) {
				$args[] = $key->source;
				$args[] = $key->item;
			}
			$pairs = implode( ', ', array_fill( 0, count( $chunk ), '( %s, %s )' ) );
			$rows  = $this->db->rows(
				'SELECT h.source AS source, h.item AS item, h.field AS field, h.new_value AS value FROM %i h JOIN ( SELECT MAX(id) AS id FROM %i WHERE ( source, item ) IN ( ' . $pairs . ' ) GROUP BY source, item, field ) m ON m.id = h.id',
				...$args
			);
			foreach ( $rows as $row ) {
				$out[ $row['source'] . ':' . $row['item'] ][ (string) $row['field'] ] = $row['value'];
			}
		}
		return $out;
	}

	/**
	 * Gives the newest entry of each of many items, in one query for each 200 items.
	 *
	 * @param list<ItemKey> $items The items.
	 * @return array<string,HistoryEntry> Keyed by "source:item"; an item with no history is left out.
	 */
	public function latestEntryOf( array $items ): array {
		$out   = array();
		$table = $this->db->table( 'history' );
		foreach ( array_chunk( $items, self::CHUNK ) as $chunk ) {
			$args = array( $table, $table );
			foreach ( $chunk as $key ) {
				$args[] = $key->source;
				$args[] = $key->item;
			}
			$pairs = implode( ', ', array_fill( 0, count( $chunk ), '( %s, %s )' ) );
			$rows  = $this->db->rows(
				'SELECT h.* FROM %i h JOIN ( SELECT MAX(id) AS id FROM %i WHERE ( source, item ) IN ( ' . $pairs . ' ) GROUP BY source, item ) m ON m.id = h.id ORDER BY h.source, h.item',
				...$args
			);
			foreach ( $rows as $row ) {
				$out[ $row['source'] . ':' . $row['item'] ] = HistoryEntry::fromRow( $row );
			}
		}
		return $out;
	}

	/**
	 * Gives the state just after entry $id: the latest new value of every field up to it.
	 *
	 * @param ItemKey $item The item.
	 * @param int     $id   The entry's ID.
	 * @return array<string,?string>
	 */
	public function stateAt( ItemKey $item, int $id ): array {
		return $this->fields( $item, $id );
	}

	/**
	 * Gives the ID of the item's newest entry, or 0 when it has no history.
	 *
	 * @param ItemKey $item The item.
	 */
	public function latestId( ItemKey $item ): int {
		return (int) $this->db->single( 'SELECT MAX(id) FROM %i WHERE source = %s AND item = %s', $this->db->table( 'history' ), $item->source, $item->item );
	}

	/**
	 * Gives the last type the value had, also after its deletion, or null for a name with no history.
	 *
	 * @param ItemKey $item The value.
	 */
	public function lastType( ItemKey $item ): ?string {
		return $this->db->single(
			"SELECT COALESCE( new_value, old_value ) FROM %i WHERE source = %s AND item = %s AND field = 'type' ORDER BY id DESC LIMIT 1",
			$this->db->table( 'history' ),
			$item->source,
			$item->item
		);
	}

	/**
	 * Gives the last type of every value that has history, also after its deletion, in one query.
	 *
	 * @return array<string,string> The type's slug by value name.
	 */
	public function lastTypes(): array {
		$out  = array();
		$rows = $this->db->rows(
			"SELECT h.item, COALESCE( h.new_value, h.old_value ) AS type FROM %i h JOIN ( SELECT MAX(id) AS id FROM %i WHERE source = 'value' AND field = 'type' GROUP BY item ) m ON m.id = h.id",
			$this->db->table( 'history' ),
			$this->db->table( 'history' )
		);
		foreach ( $rows as $row ) {
			if ( is_string( $row['type'] ) ) {
				$out[ strval( $row['item'] ) ] = $row['type'];
			}
		}
		return $out;
	}

	/**
	 * Gives the ID of the newest entry of a source, or 0.
	 *
	 * @param string $source value, product, variation or coupon.
	 */
	public function latestIdOfSource( string $source ): int {
		return (int) $this->db->single( 'SELECT MAX(id) FROM %i WHERE source = %s', $this->db->table( 'history' ), $source );
	}

	/**
	 * Gives one entry, or null for an unknown ID.
	 *
	 * @param int $id The entry's ID.
	 */
	public function entry( int $id ): ?HistoryEntry {
		$rows = $this->db->rows( 'SELECT * FROM %i WHERE id = %d', $this->db->table( 'history' ), $id );
		return array() === $rows ? null : HistoryEntry::fromRow( $rows[0] );
	}

	/**
	 * Gives a page of entries, newest first.
	 *
	 * @param HistoryQuery $query    Which entries.
	 * @param int          $limit    How many at most.
	 * @param int          $beforeId Only entries with a smaller ID than this.
	 * @return list<HistoryEntry>
	 */
	public function page( HistoryQuery $query, int $limit, int $beforeId = PHP_INT_MAX ): array {
		$where = array( 'id < %d' );
		$args  = array( $this->db->table( 'history' ), $beforeId );
		if ( array() !== $query->sources ) {
			$where[] = 'source IN ( ' . implode( ', ', array_fill( 0, count( $query->sources ), '%s' ) ) . ' )';
			array_push( $args, ...$query->sources );
		}
		if ( null !== $query->item ) {
			$where[] = 'item = %s';
			$args[]  = $query->item;
		}
		if ( array() !== $query->types ) {
			$where[] = 'change_type IN ( ' . implode( ', ', array_fill( 0, count( $query->types ), '%s' ) ) . ' )';
			foreach ( $query->types as $type ) {
				$args[] = $type->value;
			}
		}
		if ( null !== $query->userId ) {
			$where[] = 'user_id = %d';
			$args[]  = $query->userId;
		}
		if ( null !== $query->fromUtc ) {
			$where[] = 'created_at >= %s';
			$args[]  = $query->fromUtc;
		}
		if ( null !== $query->toUtc ) {
			$where[] = 'created_at <= %s';
			$args[]  = $query->toUtc;
		}
		if ( null !== $query->restoreId ) {
			$where[] = 'restore_id = %d';
			$args[]  = $query->restoreId;
		}
		$args[] = max( 1, $limit );
		$rows   = $this->db->rows( 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d', ...$args );
		return array_map( static fn( array $row ): HistoryEntry => HistoryEntry::fromRow( $row ), $rows );
	}

	/**
	 * Gives the people who made entries, one query for all of them.
	 *
	 * The system and entries with an unknown user are left out. The name is the one saved with the person's entries, so a
	 * person who has been deleted from the site is still listed.
	 *
	 * @param list<string> $sources Only people with entries of these sources, or none listed for all.
	 * @return list<array{id:int,name:string}>
	 * @throws DbError When the entries cannot be read.
	 */
	public function users( array $sources = array() ): array {
		$where = array( 'user_id IS NOT NULL', 'user_id > 0' );
		$args  = array( $this->db->table( 'history' ) );
		if ( array() !== $sources ) {
			$where[] = 'source IN ( ' . implode( ', ', array_fill( 0, count( $sources ), '%s' ) ) . ' )';
			array_push( $args, ...$sources );
		}
		$rows = $this->db->rows( 'SELECT user_id AS id, MAX( user_name ) AS name FROM %i WHERE ' . implode( ' AND ', $where ) . ' GROUP BY user_id ORDER BY MAX( user_name ), user_id', ...$args );
		return array_map(
			static fn( array $row ): array => array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			),
			$rows
		);
	}

	/**
	 * Gives the items with the newest entries, newest first, including items that no longer exist.
	 *
	 * @param list<string> $sources Only items of these sources. An empty list gives none, so a caller cannot ask for everything by mistake.
	 * @param int          $limit   How many items at most.
	 * @return list<ItemKey>
	 * @throws DbError When the entries cannot be read.
	 */
	public function recentItems( array $sources, int $limit ): array {
		if ( array() === $sources ) {
			return array();
		}
		$args = array_merge( array( $this->db->table( 'history' ) ), $sources, array( max( 1, $limit ) ) );
		$rows = $this->db->rows(
			'SELECT source, item FROM %i WHERE source IN ( ' . implode( ', ', array_fill( 0, count( $sources ), '%s' ) ) . " ) AND item <> '*' GROUP BY source, item ORDER BY MAX( id ) DESC LIMIT %d",
			...$args
		);
		return array_map( static fn( array $row ): ItemKey => new ItemKey( (string) $row['source'], (string) $row['item'] ), $rows );
	}

	/**
	 * Gives the names of the values whose latest entries say they exist, in alphabetical order.
	 *
	 * @return list<string>
	 */
	public function existingValueNames(): array {
		$table = $this->db->table( 'history' );
		$rows  = $this->db->rows(
			"SELECT h.item AS item FROM %i h JOIN ( SELECT MAX(id) AS id FROM %i WHERE source = 'value' AND field = 'type' GROUP BY item ) m ON m.id = h.id WHERE h.new_value IS NOT NULL AND h.item <> '*' ORDER BY h.item",
			$table,
			$table
		);
		return array_map( static fn( array $row ): string => (string) $row['item'], $rows );
	}

	/**
	 * Gives each field's newest new value up to an entry.
	 *
	 * @param ItemKey $item  The item.
	 * @param int     $upTo  The highest entry ID to consider.
	 * @return array<string,?string>
	 */
	private function fields( ItemKey $item, int $upTo ): array {
		$table = $this->db->table( 'history' );
		$rows  = $this->db->rows(
			'SELECT h.field AS field, h.new_value AS value FROM %i h JOIN ( SELECT MAX(id) AS id FROM %i WHERE source = %s AND item = %s AND id <= %d GROUP BY field ) m ON m.id = h.id',
			$table,
			$table,
			$item->source,
			$item->item,
			$upTo
		);
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['field'] ] = $row['value'];
		}
		return $out;
	}
}

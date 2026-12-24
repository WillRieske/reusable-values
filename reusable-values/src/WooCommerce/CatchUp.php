<?php
/**
 * Finds the WooCommerce changes that no save announced.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\WooCommerce;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Fields;
use ReusableValues\Core\Route;
use ReusableValues\Log;
use ReusableValues\RouteDetector;
use ReusableValues\Source\Item;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\ItemKey;

/**
 * Compares the stored products, variations and coupons with their history, 200 at a time, and records what differs.
 *
 * Nothing is saved between calls except the time a whole run finished, so a run that stops halfway costs nothing:
 * the next one starts again with the cursor `''`. A cursor is `live:<id>` while items on the site are compared,
 * and `gone:<source>:<item>` while items in the history that are no longer on the site are looked for.
 */
final class CatchUp {

	/**
	 * How many items one call reads at most.
	 */
	public const BATCH = 200;

	/**
	 * The option that holds the time the last whole run finished.
	 */
	public const FINISHED_OPTION = 'reusable_values_catch_up_finished';

	/**
	 * How long, in seconds, a call waits for one item's lock.
	 */
	private const LOCK_WAIT = 1;

	/**
	 * The cursor that starts the gone phase: it sorts before every real position.
	 */
	private const GONE_START = 'gone:coupon:0';

	/**
	 * Creates the check.
	 *
	 * @param Db                $db       The database.
	 * @param History           $history  The history.
	 * @param WooCommerceSource $source   The source that reads stored values.
	 * @param RouteDetector     $detector Finds how the request arrived.
	 * @param float             $timeBudget How long, in seconds, the live phase of a call may take before the call leaves the gone phase to the next one.
	 */
	public function __construct(
		private readonly Db $db,
		private readonly History $history,
		private readonly WooCommerceSource $source,
		private readonly RouteDetector $detector,
		private readonly float $timeBudget = 3.0
	) {
	}

	/**
	 * Gives the time the last whole run finished, or null when none has.
	 */
	public function finishedAt(): ?int {
		$time = get_option( self::FINISHED_OPTION, '' );
		return is_numeric( $time ) && (int) $time > 0 ? (int) $time : null;
	}

	/**
	 * Runs one call of the check.
	 *
	 * The class keeps no state between calls, so it cannot tell whether an earlier call failed. A caller must stop at the first step
	 * with `failed` set and not continue the cursor: only a call that follows failure-free calls may set the finished time.
	 *
	 * @param string $cursor `''` to start, or the `next` of the previous call. Anything else starts over.
	 */
	public function batch( string $cursor ): CatchUpStep {
		$started  = microtime( true );
		$recorded = 0;
		$failed   = false;
		$position = $this->parse( $cursor );
		try {
			if ( 'live' === $position[0] ) {
				$items     = $this->source->items( (int) $position[2], self::BATCH );
				$recorded += $this->checkLive( $items, $failed );
				if ( count( $items ) >= self::BATCH ) {
					return new CatchUpStep( 'live:' . $items[ count( $items ) - 1 ]->id, $recorded, $failed );
				}
				if ( microtime( true ) - $started >= $this->timeBudget ) {
					return new CatchUpStep( self::GONE_START, $recorded, $failed );
				}
				$position = array( 'gone', 'coupon', 0 );
			}
			$next = $this->checkGone( (string) $position[1], (int) $position[2], $recorded, $failed );
		} catch ( DbError $e ) {
			Log::event(
				'catch_up_failed',
				array(
					'cursor'  => $cursor,
					'message' => $e->getMessage(),
				)
			);
			return new CatchUpStep( '' === $cursor ? 'live:0' : $cursor, $recorded, true );
		}
		if ( '' === $next && ! $failed ) {
			update_option( self::FINISHED_OPTION, time(), false );
		}
		return new CatchUpStep( $next, $recorded, $failed );
	}

	/**
	 * Splits a cursor into its phase, source and position. Anything that is not a cursor means the start.
	 *
	 * @param string $cursor The cursor.
	 * @return array{0:string,1:string,2:int}
	 */
	private function parse( string $cursor ): array {
		if ( 1 === preg_match( '/^live:([0-9]{1,18})$/', $cursor, $found ) ) {
			return array( 'live', '', (int) $found[1] );
		}
		if ( 1 === preg_match( '/^gone:(coupon|product|variation):([0-9]{1,18})$/', $cursor, $found ) ) {
			return array( 'gone', $found[1], (int) $found[2] );
		}
		return array( 'live', '', 0 );
	}

	/**
	 * Compares items that are on the site with their history, and records the ones that differ.
	 *
	 * @param list<Item> $items  The items.
	 * @param bool       $failed Set to true when a write failed.
	 * @return int How many items were recorded.
	 * @throws DbError When the stored values or the history cannot be read.
	 */
	private function checkLive( array $items, bool &$failed ): int {
		$keys    = array_map( static fn( Item $item ): ItemKey => $item->key, $items );
		$current = $this->source->read( $keys );
		$latest  = $this->history->latestOf( $keys );
		$done    = 0;
		foreach ( $keys as $key ) {
			$text  = (string) $key;
			$found = $current[ $text ] ?? null;
			if ( null === $found || 'auto-draft' === $found['status'] ) {
				continue;
			}
			$known = $latest[ $text ] ?? array();
			if ( array() !== $known && array() === Fields::changed( $known, $found ) ) {
				continue; // Nothing differs, so no lock is taken.
			}
			$done += $this->recordLive( $key, $failed );
		}
		return $done;
	}

	/**
	 * Records what still differs for one item, inside its lock.
	 *
	 * @param ItemKey $key    The item.
	 * @param bool    $failed Set to true when the write failed.
	 * @return int 1 when something was recorded, otherwise 0.
	 */
	private function recordLive( ItemKey $key, bool &$failed ): int {
		$route = $this->detector->route();
		return $this->locked(
			$key,
			$failed,
			function () use ( $key, $route ): int {
				if ( $this->wasSavedLately( $key ) ) {
					return 0;
				}
				$found = $this->source->read( array( $key ) )[ (string) $key ] ?? null;
				if ( null === $found || 'auto-draft' === $found['status'] ) {
					return 0;
				}
				$latest = $this->history->latest( $key );
				if ( array() === $latest ) {
					$this->history->append( $key, Fields::changed( array(), $found ), ChangeType::WooCommerceBaseline, Actor::system( $route ) );
					return 1;
				}
				return $this->append( $key, Fields::changed( $latest, $found ), $route );
			}
		);
	}

	/**
	 * Looks for items in the history that are no longer on the site, and records them as deleted.
	 *
	 * The query leaves out items that have no history and items whose newest status entry is already `deleted`, so a shop that deleted many
	 * products does not list them again on every run. The check in the loop repeats that test as a second guard.
	 *
	 * @param string $source   The source to start after.
	 * @param int    $after    Only items of that source with a higher number, and every item of a later source.
	 * @param int    $recorded Added to for each item recorded.
	 * @param bool   $failed   Set to true when a write failed.
	 * @return string The next cursor, or an empty string when the phase is done.
	 * @throws DbError When the items cannot be listed.
	 */
	private function checkGone( string $source, int $after, int &$recorded, bool &$failed ): string {
		global $wpdb;
		$rows   = $this->db->rows(
			"SELECT i.source AS source, i.item AS item FROM %i i LEFT JOIN %i p ON p.ID = CAST( i.item AS UNSIGNED ) AND p.post_type = CASE i.source WHEN 'product' THEN 'product' WHEN 'variation' THEN 'product_variation' ELSE 'shop_coupon' END WHERE i.source IN ( 'coupon', 'product', 'variation' ) AND p.ID IS NULL AND EXISTS ( SELECT 1 FROM %i x WHERE x.source = i.source AND x.item = i.item ) AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.source = i.source AND s.item = i.item AND s.field = 'status' AND s.new_value = %s AND s.id = ( SELECT MAX( m.id ) FROM %i m WHERE m.source = i.source AND m.item = i.item AND m.field = 'status' ) ) AND ( i.source > %s OR ( i.source = %s AND CAST( i.item AS UNSIGNED ) > %d ) ) ORDER BY i.source, CAST( i.item AS UNSIGNED ) LIMIT %d",
			$this->db->table( 'items' ),
			$wpdb->posts,
			$this->db->table( 'history' ),
			$this->db->table( 'history' ),
			Recorder::GONE,
			$this->db->table( 'history' ),
			$source,
			$source,
			$after,
			self::BATCH
		);
		$keys   = array_map( static fn( array $row ): ItemKey => new ItemKey( (string) $row['source'], (string) $row['item'] ), $rows );
		$latest = $this->history->latestOf( $keys );
		$route  = $this->detector->route();
		foreach ( $keys as $key ) {
			$known = $latest[ (string) $key ] ?? array();
			if ( array() === $known || Recorder::GONE === ( $known['status'] ?? null ) ) {
				continue; // Never recorded, or already recorded as deleted.
			}
			$recorded += $this->recordGone( $key, $route, $failed );
		}
		if ( count( $keys ) < self::BATCH ) {
			return '';
		}
		$last = $keys[ count( $keys ) - 1 ];
		return 'gone:' . $last->source . ':' . $last->item;
	}

	/**
	 * Records one item as deleted, inside its lock.
	 *
	 * @param ItemKey $key    The item.
	 * @param Route   $route How the request arrived.
	 * @param bool    $failed Set to true when the write failed.
	 * @return int 1 when something was recorded, otherwise 0.
	 */
	private function recordGone( ItemKey $key, Route $route, bool &$failed ): int {
		return $this->locked(
			$key,
			$failed,
			function () use ( $key, $route ): int {
				if ( $this->wasSavedLately( $key ) || null !== ( $this->source->read( array( $key ) )[ (string) $key ] ?? null ) ) {
					return 0; // Saved a moment ago, or back on the site.
				}
				$latest = $this->history->latest( $key );
				if ( array() === $latest || Recorder::GONE === ( $latest['status'] ?? null ) ) {
					return 0;
				}
				$gone           = array_fill_keys( WooCommerceSource::fields( $key->source ), null );
				$gone['status'] = Recorder::GONE;
				return $this->append( $key, Fields::changed( $latest, $gone ), $route );
			}
		);
	}

	/**
	 * Writes changes found by the check, with the user unknown.
	 *
	 * @param ItemKey                                  $key     The item.
	 * @param array<string,array{0:?string,1:?string}> $changed The differences.
	 * @param Route                                    $route   How the request arrived.
	 * @return int 1 when something was written, otherwise 0.
	 */
	private function append( ItemKey $key, array $changed, Route $route ): int {
		if ( array() === $changed ) {
			return 0;
		}
		$this->history->append( $key, $changed, ChangeType::WooCommerceCatchUp, Actor::unknown( $route ), $this->previousCheck() );
		return 1;
	}

	/**
	 * Gives the reason that goes with what the check records: when the previous whole run finished, or an empty text when none has.
	 *
	 * The time of a run in progress is only stored when it ends, so during a run this is always the previous one.
	 */
	private function previousCheck(): string {
		$finished = $this->finishedAt();
		return null === $finished ? '' : 'Previous check finished ' . gmdate( 'Y-m-d H:i', $finished ) . ' UTC';
	}

	/**
	 * Tells whether a save of the item began less than five minutes ago. Call it inside the item's lock.
	 *
	 * @param ItemKey $key The item.
	 */
	private function wasSavedLately( ItemKey $key ): bool {
		$saving = (int) $this->db->single( 'SELECT saving_at FROM %i WHERE source = %s AND item = %s', $this->db->table( 'items' ), $key->source, $key->item );
		return time() - $saving < Recorder::SAVE_WAIT;
	}

	/**
	 * Runs work inside the item's lock. A lock that cannot be had in time, or while WooCommerce has a transaction open, leaves the item for the next check without an error; a write that fails is one.
	 *
	 * @param ItemKey        $key    The item.
	 * @param bool           $failed Set to true when the write failed.
	 * @param callable():int $work The work.
	 * @return int What the work gave, or 0 when it did not run or failed.
	 */
	private function locked( ItemKey $key, bool &$failed, callable $work ): int {
		$began  = false;
		$result = $this->db->locked(
			array( $key ),
			static function () use ( $work, &$began ): int {
				$began = true;
				return $work();
			},
			self::LOCK_WAIT
		);
		if ( null === $result ) {
			$failed = $failed || $began;
			return 0;
		}
		return $result;
	}
}

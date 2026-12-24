<?php
/**
 * Records WooCommerce price and coupon changes as they are saved.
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
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\Schema;

/**
 * Notes each product, variation and coupon that a request saves, and compares it with the history when the request ends.
 *
 * Nothing here may stop a save: every failure is logged, and the catch-up check records what was missed.
 */
final class Recorder {

	/**
	 * How long, in seconds, a catch-up check leaves an item alone after a save began.
	 */
	public const SAVE_WAIT = 300;

	/**
	 * The status of an item that no longer exists.
	 */
	public const GONE = 'deleted';

	/**
	 * How long, in seconds, the end of a request waits for locks: about three seconds in all, and less than four. Time spent recording does not count.
	 */
	private const BUDGET = 3;

	/**
	 * Waits shorter than this many seconds are the cost of taking a free lock, and do not count against the budget.
	 */
	private const FREE_LOCK = 0.05;

	/**
	 * The properties of a product that the history records.
	 */
	private const PRODUCT_KEYS = array( 'price', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'status' );

	/**
	 * The properties of a coupon that the history records.
	 */
	private const COUPON_KEYS = array( 'discount_type', 'amount', 'date_expires', 'status' );

	/**
	 * The items whose first save in this request has been seen, by "source:item".
	 *
	 * @var array<string,true>
	 */
	private array $begun = array();

	/**
	 * The stored values from before the first save, by "source:item".
	 *
	 * @var array<string,array<string,?string>>
	 */
	private array $before = array();

	/**
	 * The items to record when the request ends, by "source:item".
	 *
	 * @var array<string,array{0:ItemKey,1:Actor,2:Route}>
	 */
	private array $noted = array();

	/**
	 * Whether the missing tables were already logged.
	 *
	 * @var bool
	 */
	private bool $warned = false;

	/**
	 * Creates the recorder.
	 *
	 * @param Db                $db       The database.
	 * @param History           $history  The history.
	 * @param Schema            $schema   The tables.
	 * @param WooCommerceSource $source   The source that reads stored values.
	 * @param RouteDetector     $detector Finds how the request arrived.
	 */
	public function __construct(
		private readonly Db $db,
		private readonly History $history,
		private readonly Schema $schema,
		private readonly WooCommerceSource $source,
		private readonly RouteDetector $detector
	) {
	}

	/**
	 * Starts listening for saves.
	 */
	public function register(): void {
		// A hook named for coupons never runs: coupons share the general one with other WooCommerce data.
		// The WooCommerce before-save hooks begin only when a recorded field changed, so stock saves cost nothing.
		add_action(
			'woocommerce_before_data_object_save',
			function ( mixed $saved ): void {
				$this->guarded(
					'woocommerce_before_data_object_save',
					function () use ( $saved ): void {
						if ( $saved instanceof \WC_Coupon && $this->hasRecordedChange( $saved, self::COUPON_KEYS ) ) {
							$this->begin( $saved->get_id() );
						}
					}
				);
			}
		);
		add_action(
			'woocommerce_before_product_object_save',
			function ( mixed $product ): void {
				$this->guarded(
					'woocommerce_before_product_object_save',
					function () use ( $product ): void {
						if ( $product instanceof \WC_Product && $this->hasRecordedChange( $product, self::PRODUCT_KEYS ) ) {
							$this->begin( $product->get_id() );
						}
					}
				);
			}
		);
		// The WordPress hooks stay unconditional.
		add_action(
			'pre_post_update',
			function ( mixed $id ): void {
				$this->guarded(
					'pre_post_update',
					function () use ( $id ): void {
						$this->begin( (int) $id );
					}
				);
			}
		);
		foreach ( array( 'wp_trash_post', 'untrash_post', 'before_delete_post' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $id ) use ( $hook ): void {
					$this->guarded(
						$hook,
						function () use ( $id ): void {
							$this->begin( (int) $id );
						}
					);
				}
			);
		}
		add_action(
			'transition_post_status',
			function ( mixed $newStatus, mixed $old, mixed $post ): void {
				$this->guarded(
					'transition_post_status',
					function () use ( $old, $post ): void {
						if ( $post instanceof \WP_Post ) {
							$this->begin( $post->ID, is_string( $old ) ? $old : null );
						}
					}
				);
			},
			1,
			3
		);
		add_action(
			'woocommerce_after_product_object_save',
			function ( mixed $product ): void {
				$this->guarded(
					'woocommerce_after_product_object_save',
					function () use ( $product ): void {
						if ( $product instanceof \WC_Product ) {
							$this->noteIfBegun( $product->get_id() );
						}
					}
				);
			}
		);
		add_action(
			'woocommerce_after_data_object_save',
			function ( mixed $saved ): void {
				$this->guarded(
					'woocommerce_after_data_object_save',
					function () use ( $saved ): void {
						if ( $saved instanceof \WC_Coupon ) {
							$this->noteIfBegun( $saved->get_id() );
						}
					}
				);
			}
		);
		add_action( 'shutdown', array( $this, 'finish' ), 5 );
	}

	/**
	 * Runs the work of a hook so that nothing it throws reaches WooCommerce: a failure is logged with the hook's name.
	 *
	 * @param string          $where The hook.
	 * @param callable():void $work  What the hook does.
	 */
	private function guarded( string $where, callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			Log::event(
				'recorder_skipped',
				array(
					'reason'  => 'error',
					'where'   => $where,
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Records every item this request saved. Waiting for locks takes about three seconds in all, and less than four, however long the recording takes. What it cannot reach is left to the catch-up check.
	 *
	 * InnoDB waits in whole seconds, so each wait is rounded up: a wait that starts with 0.9 seconds of the budget left can take one second.
	 * An item that fails with an unexpected error is logged and the others go on.
	 */
	public function finish(): void {
		try {
			$pending     = $this->noted;
			$this->noted = array();
			if ( array() === $pending || ! $this->isReady() ) {
				return;
			}
			$waited = 0.0;
			$tried  = 0;
			foreach ( $pending as $note ) {
				if ( $waited >= self::BUDGET ) {
					Log::event(
						'recorder_skipped',
						array(
							'reason'     => 'time_budget',
							'items_left' => count( $pending ) - $tried,
						)
					);
					return;
				}
				++$tried;
				$asked   = microtime( true );
				$working = null;
				try {
					// A null result needs no line here: Db::locked() logged the cause and names the item.
					$this->db->locked(
						array( $note[0] ),
						function () use ( $note, &$working ): bool {
							$working = microtime( true );
							return $this->record( $note[0], $note[1], $note[2] );
						},
						max( 1, (int) ceil( self::BUDGET - $waited ) )
					);
				} catch ( \Throwable $e ) {
					Log::event(
						'recorder_skipped',
						array(
							'reason'  => 'error',
							'where'   => 'finish',
							'item'    => (string) $note[0],
							'message' => $e->getMessage(),
						)
					);
				}
				// Only time spent waiting for the lock counts. The work itself, and the few milliseconds of taking a free lock, do not.
				$wait = ( $working ?? microtime( true ) ) - $asked;
				if ( $wait >= self::FREE_LOCK ) {
					$waited += $wait;
				}
			}
		} catch ( \Throwable $e ) {
			Log::event(
				'recorder_skipped',
				array(
					'reason'  => 'error',
					'where'   => 'finish',
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Tells whether the object has a change in one of the recorded properties.
	 *
	 * @param \WC_Data     $saved The product or coupon about to be saved.
	 * @param list<string> $keys   The recorded properties.
	 */
	private function hasRecordedChange( \WC_Data $saved, array $keys ): bool {
		return array() !== array_intersect_key( $saved->get_changes(), array_flip( $keys ) );
	}

	/**
	 * Gives the key of a post that the history covers, or null for any other post.
	 *
	 * @param int $id The post's ID.
	 */
	private function keyFor( int $id ): ?ItemKey {
		if ( $id <= 0 ) {
			return null;
		}
		$type   = get_post_type( $id );
		$source = false === $type ? null : WooCommerceSource::sourceOf( $type );
		return null === $source ? null : new ItemKey( $source, (string) $id );
	}

	/**
	 * Notes an item after a save, but only if its before-save hook began it.
	 *
	 * @param int $id The post's ID.
	 */
	private function noteIfBegun( int $id ): void {
		$key = $this->keyFor( $id );
		if ( null !== $key && isset( $this->begun[ (string) $key ] ) ) {
			$this->note( $key );
		}
	}

	/**
	 * Remembers an item, with who saved it and how, the first time it is seen.
	 *
	 * @param ItemKey $key The item.
	 */
	private function note( ItemKey $key ): void {
		if ( ! isset( $this->noted[ (string) $key ] ) ) {
			$route                        = $this->detector->route();
			$this->noted[ (string) $key ] = array( $key, Actor::current( $route ), $route );
		}
	}

	/**
	 * Before an item's first save in this request: remembers what is stored, and writes it down if the item has no history.
	 *
	 * @param int         $id        The post's ID.
	 * @param string|null $oldStatus The status the post is leaving, when a status change is what began the save.
	 */
	private function begin( int $id, ?string $oldStatus = null ): void {
		$key = null;
		try {
			$key = $this->keyFor( $id );
			if ( null === $key ) {
				return;
			}
			$this->note( $key );
			if ( isset( $this->begun[ (string) $key ] ) ) {
				return; // One attempt per item per request, so one short wait at most.
			}
			$this->begun[ (string) $key ] = true;
			if ( ! $this->isReady() ) {
				return;
			}
			$before = $this->source->read( array( $key ) )[ (string) $key ] ?? null;
			if ( null === $before ) {
				return;
			}
			if ( null !== $oldStatus ) {
				$before['status'] = $oldStatus;
			}
			if ( in_array( $before['status'], array( 'auto-draft', 'new' ), true ) ) {
				return; // New until the request ends: WordPress publishes it before WooCommerce saves the price.
			}
			$this->before[ (string) $key ] = $before; // In memory too, so a missed lock doesn't lose the old values.
			$route                         = $this->detector->route();
			$this->db->locked(
				array( $key ),
				function () use ( $key, $before, $route ): bool {
					$this->db->update(
						'items',
						array( 'saving_at' => time() ),
						array(
							'source' => $key->source,
							'item'   => $key->item,
						)
					);
					if ( array() === $this->history->latest( $key ) ) {
						$this->history->append( $key, Fields::changed( array(), $before ), ChangeType::WooCommerceBaseline, Actor::system( $route ) );
					}
					return true;
				},
				1
			);
		} catch ( \Throwable $e ) {
			Log::event(
				'recorder_skipped',
				array(
					'reason'  => 'error',
					'where'   => 'begin',
					'item'    => (string) ( $key ?? $id ),
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Writes what differs between the history and the stored values. Call it inside the item's lock.
	 *
	 * @param ItemKey $key   The item.
	 * @param Actor   $actor Who saved it.
	 * @param Route   $route How the request arrived.
	 */
	private function record( ItemKey $key, Actor $actor, Route $route ): bool {
		$text    = (string) $key;
		$found   = $this->source->read( array( $key ) )[ $text ] ?? null;
		$latest  = $this->history->latest( $key );
		$before  = $this->before[ $text ] ?? null;
		$current = $found ?? $this->gone( $key );
		if ( 'auto-draft' === $current['status'] ) {
			return true;
		}
		if ( array() === $latest && null === $before && null === $found ) {
			return true; // It never existed for the history, such as an abandoned auto-draft being cleaned up.
		}
		$system = Actor::system( $route );
		if ( array() === $latest && null !== $before ) {
			$this->history->append( $key, Fields::changed( array(), $before ), ChangeType::WooCommerceBaseline, $system );
			$latest = $before;
		}
		$isNew   = array() === $latest;
		$changed = Fields::changed( $latest, $current );
		if ( array() !== $changed ) {
			$this->history->append( $key, $changed, $isNew ? ChangeType::WooCommerceBaseline : ChangeType::WooCommerce, $isNew ? $system : $actor );
		}
		return true;
	}

	/**
	 * Gives the fields of an item that no longer exists: deleted, and nothing else.
	 *
	 * @param ItemKey $key The item.
	 * @return array<string,?string>
	 */
	private function gone( ItemKey $key ): array {
		return WooCommerceSource::goneFields( $key->source );
	}

	/**
	 * Tells whether the tables exist, and logs it once when they do not.
	 */
	private function isReady(): bool {
		if ( $this->schema->isReady() ) {
			return true;
		}
		if ( ! $this->warned ) {
			$this->warned = true;
			Log::event( 'recorder_skipped', array( 'reason' => 'tables_missing' ) );
		}
		return false;
	}
}

<?php
/**
 * One history entry as text people read.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;
use ReusableValues\Source\Source;
use ReusableValues\Source\Sources;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\StoredValue;

/**
 * Turns the columns of an entry into plain text. The History table, the CSV file and a value's own history all read entries through it, so they cannot disagree.
 */
final class EntryView {

	/**
	 * What shows for an old or new value that does not exist.
	 */
	public const NONE = '(none)';

	/**
	 * What shows for an old or new value that is an empty text.
	 */
	public const BLANK = '(blank)';

	/**
	 * Gives the sources of history.
	 *
	 * @var \Closure():Sources
	 */
	private \Closure $sources;

	/**
	 * The names of items already looked up, so that a long list asks once for each item.
	 *
	 * @var array<string,string>
	 */
	private array $labels = array();

	/**
	 * Which items were found by {@see self::preload()}, keyed by "source:item", so that a list does not check each item on its own.
	 *
	 * @var array<string,bool>
	 */
	private array $found = array();

	/**
	 * Creates the view.
	 *
	 * @param callable():Sources $sources Gives the sources. It is a function because they are built after the plugin starts.
	 */
	public function __construct( callable $sources ) {
		$this->sources = \Closure::fromCallable( $sources );
	}

	/**
	 * Gives a value as stored now, the way people read it.
	 *
	 * @param StoredValue $stored The value.
	 */
	public function currentText( StoredValue $stored ): string {
		if ( '' === $stored->value ) {
			return self::BLANK;
		}
		$source = $this->owner( 'value' );

		return null === $source ? $stored->value : $source->display( ItemKey::value( $stored->name ), 'value', $stored->value );
	}

	/**
	 * Gives the plain label of a change type.
	 *
	 * @param ChangeType $type The change type.
	 */
	public static function typeLabel( ChangeType $type ): string {
		return match ( $type ) {
			ChangeType::Create              => __( 'Added', 'reusable-values' ),
			ChangeType::Edit                => __( 'Edited', 'reusable-values' ),
			ChangeType::Delete              => __( 'Deleted', 'reusable-values' ),
			ChangeType::RestoreVersion      => __( 'Restored an earlier value', 'reusable-values' ),
			ChangeType::RestoreBackup       => __( 'Restored from a backup file', 'reusable-values' ),
			ChangeType::Register            => __( 'Added by plugin code', 'reusable-values' ),
			ChangeType::RegistrationUpdate  => __( 'Updated by plugin code', 'reusable-values' ),
			ChangeType::OutsideChange       => __( 'Changed outside the plugin', 'reusable-values' ),
			ChangeType::Upgrade             => __( 'Changed by a plugin upgrade', 'reusable-values' ),
			ChangeType::WooCommerce         => __( 'WooCommerce save', 'reusable-values' ),
			ChangeType::WooCommerceCatchUp  => __( 'Found by the check', 'reusable-values' ),
			ChangeType::WooCommerceBaseline => __( 'First values recorded', 'reusable-values' ),
			ChangeType::Unknown             => __( 'Unknown', 'reusable-values' ),
		};
	}

	/**
	 * Gives the plain label of a route.
	 *
	 * @param Route $route How the request arrived.
	 */
	public static function routeLabel( Route $route ): string {
		return match ( $route ) {
			Route::Admin     => __( 'Admin page', 'reusable-values' ),
			Route::Rest      => __( 'REST API', 'reusable-values' ),
			Route::Cli       => __( 'Command line', 'reusable-values' ),
			Route::Scheduled => __( 'Scheduled task', 'reusable-values' ),
			Route::Code      => __( 'Code', 'reusable-values' ),
			Route::Unknown   => __( 'Unknown', 'reusable-values' ),
		};
	}

	/**
	 * Gives the plain label of a history source.
	 *
	 * @param string $source value, product, variation or coupon.
	 */
	public static function sourceLabel( string $source ): string {
		return match ( $source ) {
			'value'     => __( 'Value', 'reusable-values' ),
			'product'   => __( 'Product', 'reusable-values' ),
			'variation' => __( 'Variation', 'reusable-values' ),
			'coupon'    => __( 'Coupon', 'reusable-values' ),
			default     => $source,
		};
	}

	/**
	 * Gives the name people know the entry's item by.
	 *
	 * A coupon is always "Coupon 456", because the code is a secret that only the WooCommerce tab may show.
	 *
	 * @param string $source The item's history source.
	 * @param string $item   The item: a value's name, or a post's ID as text.
	 */
	public function itemLabel( string $source, string $item ): string {
		$id = $source . ':' . $item;
		if ( isset( $this->labels[ $id ] ) ) {
			return $this->labels[ $id ];
		}
		$title = 'value' === $source || 'coupon' === $source ? '' : $this->owner( $source )?->item( new ItemKey( $source, $item ) )->label ?? '';

		return $this->remember( $source, $item, $title );
	}

	/**
	 * Looks up the names of many items with one query for each source, so that a long list does not ask for each item on its own. Later calls of {@see self::itemLabel()} for these items use the answer.
	 *
	 * @param list<ItemKey> $keys The items.
	 */
	public function preload( array $keys ): void {
		$bySource = array();
		foreach ( $keys as $key ) {
			if ( ! isset( $this->found[ (string) $key ] ) ) {
				$bySource[ $key->source ][] = $key;
			}
		}
		foreach ( $bySource as $source => $list ) {
			$owner  = $this->owner( (string) $source );
			$titles = null === $owner ? array() : $owner->titles( $list );
			foreach ( $list as $key ) {
				$this->found[ (string) $key ] = isset( $titles[ (string) $key ] );
				if ( 'coupon' !== $key->source ) { // A coupon's code is a secret, so its name never shows.
					$this->remember( $key->source, $key->item, $titles[ (string) $key ] ?? '' );
				}
			}
		}
	}

	/**
	 * Builds the name of an item from its title and keeps it.
	 *
	 * @param string $source The item's history source.
	 * @param string $item   The item.
	 * @param string $title  The item's title, or an empty text when it has none.
	 */
	private function remember( string $source, string $item, string $title ): string {
		if ( 'value' === $source ) {
			$label = $item;
		} else {
			/* translators: 1: the kind of item, such as Product or Coupon, 2: its number. */
			$label = sprintf( __( '%1$s %2$s', 'reusable-values' ), self::sourceLabel( $source ), $item );
			if ( '' !== trim( $title ) ) {
				$label = $title . ' (' . $item . ')';
			}
		}
		$this->labels[ $source . ':' . $item ] = $label;

		return $label;
	}

	/**
	 * Gives the address of the item's edit page, or null when the item is gone or the person may not see its source.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function itemUrl( HistoryEntry $entry ): ?string {
		$source = $this->owner( $entry->source );
		if ( null === $source || ! $source->isVisible() ) {
			return null;
		}
		$key = new ItemKey( $entry->source, $entry->item );

		$exists = $this->found[ (string) $key ] ?? ( null !== $source->item( $key ) );

		return $exists ? $source->editUrl( $key ) : null;
	}

	/**
	 * Gives the label of the field that changed.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function fieldLabel( HistoryEntry $entry ): string {
		return $this->owner( $entry->source )?->fieldLabel( $entry->field ) ?? $entry->field;
	}

	/**
	 * Gives the old value as people read it: "(none)" when there was none, "(blank)" for an empty text.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function oldText( HistoryEntry $entry ): string {
		return $this->shown( $entry, $entry->oldValue );
	}

	/**
	 * Gives the new value as people read it: "(none)" when there is none, "(blank)" for an empty text.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function newText( HistoryEntry $entry ): string {
		return $this->shown( $entry, $entry->newValue );
	}

	/**
	 * Gives the person who made the entry: the name saved with it, "System", or "Unknown".
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function userLabel( HistoryEntry $entry ): string {
		if ( 0 === $entry->userId ) {
			return __( 'System', 'reusable-values' );
		}
		if ( null === $entry->userId || '' === $entry->userName ) {
			return __( 'Unknown', 'reusable-values' );
		}

		return $entry->userName;
	}

	/**
	 * Gives the time in UTC, as "Y-m-d H:i:s".
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function utcText( HistoryEntry $entry ): string {
		return $entry->createdAt;
	}

	/**
	 * Gives the time in the site's time zone, as "Y-m-d H:i:s".
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function localText( HistoryEntry $entry ): string {
		$time = strtotime( $entry->createdAt . ' UTC' );

		return false === $time ? $entry->createdAt : (string) wp_date( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Gives the time as the site's date and time format shows it.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function whenText( HistoryEntry $entry ): string {
		$time = strtotime( $entry->createdAt . ' UTC' );

		return false === $time ? $entry->createdAt : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * Gives the reason the entry carries.
	 *
	 * The check that finds WooCommerce changes writes when the previous check finished as the reason of what it records, such as
	 * "Previous check finished 2026-12-20 10:00 UTC", so that people can tell how long the change may have gone unseen. It is empty
	 * when no check ran before. Every other kind of entry shows the reason the person typed.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public function reason( HistoryEntry $entry ): string {
		return $entry->reason;
	}

	/**
	 * Tells whether the entry is a value's own `value` entry that holds a value, the only kind that can offer a restore.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	public static function holdsValue( HistoryEntry $entry ): bool {
		return 'value' === $entry->source && 'value' === $entry->field && null !== $entry->newValue;
	}

	/**
	 * Tells what the entry may offer: `restore` for a value that exists, `bring-back` for one that was deleted, or null for nothing.
	 *
	 * An entry offers one only when it is a value's own `value` entry that holds a value. A restore also needs a value that differs from the stored one.
	 *
	 * @param HistoryEntry     $entry   The entry.
	 * @param StoredValue|null $current The value as stored now, or null when it does not exist.
	 */
	public static function offer( HistoryEntry $entry, ?StoredValue $current ): ?string {
		if ( ! self::holdsValue( $entry ) ) {
			return null;
		}
		if ( null === $current ) {
			return 'bring-back';
		}

		return $current->value === $entry->newValue ? null : 'restore';
	}

	/**
	 * Gives the address of the confirmation form for an entry.
	 *
	 * @param HistoryEntry $entry The entry.
	 * @param string       $offer `restore` or `bring-back`.
	 */
	public static function offerUrl( HistoryEntry $entry, string $offer ): string {
		return Page::url(
			array(
				'tab'   => 'history',
				'offer' => $offer,
				'entry' => $entry->id,
			)
		);
	}

	/**
	 * Gives a stored text as people read it.
	 *
	 * @param HistoryEntry $entry The entry.
	 * @param string|null  $text  The stored text, or null for none.
	 */
	private function shown( HistoryEntry $entry, ?string $text ): string {
		if ( null === $text ) {
			return self::NONE;
		}
		if ( '' === $text ) {
			return self::BLANK;
		}
		$source = $this->owner( $entry->source );

		return null === $source ? $text : $source->display( new ItemKey( $entry->source, $entry->item ), $entry->field, $text );
	}

	/**
	 * Gives the source that owns a history source.
	 *
	 * @param string $historySource The history's source column.
	 */
	private function owner( string $historySource ): ?Source {
		return ( $this->sources )()->owning( $historySource );
	}
}

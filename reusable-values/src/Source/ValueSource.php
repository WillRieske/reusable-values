<?php
/**
 * This plugin's own values as a source.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Source;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Shortcode\ValueRenderer;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\ValueStore;

/**
 * The reusable values, listed in name order. Values have no number of their own, so an item's ID is its place in that order.
 */
final class ValueSource implements Source {

	/**
	 * Gives the address of a value's edit page, or null.
	 *
	 * @var \Closure(string):?string
	 */
	private readonly \Closure $editUrl;

	/**
	 * Creates the source.
	 *
	 * @param ValueStore               $store   The value store.
	 * @param callable(string):?string $editUrl Gives the address of a value's edit page, or null.
	 */
	public function __construct( private readonly ValueStore $store, callable $editUrl ) {
		$this->editUrl = $editUrl( ... );
	}

	/**
	 * {@inheritDoc}
	 */
	public function ids(): array {
		return array( 'value' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Reusable Values', 'reusable-values' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isVisible(): bool {
		return Access::canManage();
	}

	/**
	 * Gives the labels of the values that exist.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,string> The labels keyed by "value:name".
	 */
	public function titles( array $keys ): array {
		$all = $this->store->all();
		$out = array();
		foreach ( $keys as $key ) {
			if ( 'value' === $key->source && isset( $all[ $key->item ] ) ) {
				$out[ (string) $key ] = $all[ $key->item ]->label;
			}
		}
		return $out;
	}

	/**
	 * Gives the existing items with an ID above $afterId, in ID order.
	 *
	 * @param int    $afterId Only items after this ID; 0 starts from the beginning.
	 * @param int    $limit   How many items at most.
	 * @param string $search  Only values that match this text. A number matches the value's place in the list exactly; other text matches the name or the label, ignoring case.
	 * @return list<Item>
	 */
	public function items( int $afterId, int $limit, string $search = '' ): array {
		$items    = array();
		$position = 0;
		$search   = trim( $search );
		foreach ( $this->store->all() as $name => $stored ) {
			++$position;
			if ( $position <= $afterId ) {
				continue;
			}
			if ( '' !== $search && ! $this->matches( (string) $name, $stored->label, $position, $search ) ) {
				continue;
			}
			if ( count( $items ) >= $limit ) {
				break;
			}
			$items[] = new Item( ItemKey::value( (string) $name ), $stored->label, $position );
		}
		return $items;
	}

	/**
	 * Gives one existing item, or null when there is none.
	 *
	 * @param ItemKey $key The item.
	 */
	public function item( ItemKey $key ): ?Item {
		if ( 'value' !== $key->source ) {
			return null;
		}
		$position = 0;
		foreach ( $this->store->all() as $name => $stored ) {
			++$position;
			if ( (string) $name === $key->item ) {
				return new Item( $key, $stored->label, $position );
			}
		}
		return null;
	}

	/**
	 * Gives the stored values of the items, never from a cache. A missing item is left out.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,array<string,?string>> Keyed by "source:item".
	 */
	public function read( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$stored = 'value' === $key->source ? $this->store->find( $key->item ) : null;
			if ( null !== $stored ) {
				$out[ (string) $key ] = $stored->fields();
			}
		}
		return $out;
	}

	/**
	 * Gives the label of a history field.
	 *
	 * @param string $field The field's name.
	 */
	public function fieldLabel( string $field ): string {
		return match ( $field ) {
			'type'        => __( 'Type', 'reusable-values' ),
			'limits'      => __( 'Limits', 'reusable-values' ),
			'label'       => __( 'Label', 'reusable-values' ),
			'description' => __( 'Description', 'reusable-values' ),
			'value'       => __( 'Value', 'reusable-values' ),
			default       => $field,
		};
	}

	/**
	 * Gives a value as people read it.
	 *
	 * @param ItemKey $key   The item.
	 * @param string  $field The field's name.
	 * @param string  $value The stored text.
	 */
	public function display( ItemKey $key, string $field, string $value ): string {
		if ( 'value' !== $field ) {
			return $value;
		}
		$type = $this->store->find( $key->item )?->typeOrNull();
		return null === $type ? $value : ValueRenderer::plain( $type, $value );
	}

	/**
	 * Gives the address of the item's edit page, or null when it has none.
	 *
	 * @param ItemKey $key The item.
	 */
	public function editUrl( ItemKey $key ): ?string {
		return ( $this->editUrl )( $key->item );
	}

	/**
	 * Tells whether a value matches a search.
	 *
	 * @param string $name     The value's name.
	 * @param string $label    The value's label.
	 * @param int    $position The value's place in the list.
	 * @param string $search   The search text.
	 */
	private function matches( string $name, string $label, int $position, string $search ): bool {
		if ( 1 === preg_match( '/\A[0-9]{1,18}\z/', $search ) ) {
			return $position === (int) $search;
		}
		return false !== mb_stripos( $name, $search, 0, 'UTF-8' ) || false !== mb_stripos( $label, $search, 0, 'UTF-8' );
	}
}

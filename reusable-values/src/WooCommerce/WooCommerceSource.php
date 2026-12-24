<?php
/**
 * WooCommerce products, variations and coupons as a source.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\WooCommerce;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Source\Item;
use ReusableValues\Source\Source;
use ReusableValues\Store\Db;
use ReusableValues\Store\ItemKey;

/**
 * Reads the stored prices, dates, statuses and coupon settings straight from the database, so that no cache or filter changes what it sees.
 */
final class WooCommerceSource implements Source {

	/**
	 * The history fields of a product and a variation, in the order they are recorded.
	 */
	public const PRODUCT_FIELDS = array( 'current_price', 'regular_price', 'sale_price', 'sale_start', 'sale_end', 'status' );

	/**
	 * The history fields of a coupon.
	 */
	public const COUPON_FIELDS = array( 'discount_type', 'amount', 'expires', 'status' );

	/**
	 * The post type behind each history source.
	 */
	private const POST_TYPES = array(
		'product'   => 'product',
		'variation' => 'product_variation',
		'coupon'    => 'shop_coupon',
	);

	/**
	 * The meta key behind each price field.
	 */
	private const PRODUCT_META = array(
		'_price'                 => 'current_price',
		'_regular_price'         => 'regular_price',
		'_sale_price'            => 'sale_price',
		'_sale_price_dates_from' => 'sale_start',
		'_sale_price_dates_to'   => 'sale_end',
	);

	/**
	 * The meta key behind each coupon field. The old `expiry_date` is the fallback of `date_expires`.
	 */
	private const COUPON_META = array(
		'discount_type' => 'discount_type',
		'coupon_amount' => 'amount',
		'date_expires'  => 'expires',
		'expiry_date'   => 'expires',
	);

	/**
	 * The product types whose prices WooCommerce copies from their children.
	 */
	private const STATUS_ONLY_TYPES = array( 'variable', 'grouped' );

	/**
	 * How many items one query asks about at most.
	 */
	private const CHUNK = 200;

	/**
	 * Creates the source.
	 *
	 * @param Db    $db   The database.
	 * @param \wpdb $wpdb WordPress's database object, for the names of its tables.
	 */
	public function __construct(
		private readonly Db $db,
		private readonly \wpdb $wpdb
	) {
	}

	/**
	 * Gives the fields recorded for a history source.
	 *
	 * @param string $source `product`, `variation` or `coupon`.
	 * @return list<string>
	 */
	public static function fields( string $source ): array {
		return 'coupon' === $source ? self::COUPON_FIELDS : self::PRODUCT_FIELDS;
	}

	/**
	 * Gives the fields of an item that no longer exists: every field empty, and the status `deleted`.
	 *
	 * @param string $source `product`, `variation` or `coupon`.
	 * @return array<string,?string>
	 */
	public static function goneFields( string $source ): array {
		$fields           = array_fill_keys( self::fields( $source ), null );
		$fields['status'] = Recorder::GONE;
		return $fields;
	}

	/**
	 * Gives the history source of a post type, or null for any other type.
	 *
	 * @param string $postType The post type.
	 */
	public static function sourceOf( string $postType ): ?string {
		$source = array_search( $postType, self::POST_TYPES, true );
		return false === $source ? null : $source;
	}

	/**
	 * {@inheritDoc}
	 */
	public function ids(): array {
		return array( 'product', 'variation', 'coupon' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'WooCommerce', 'reusable-values' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isVisible(): bool {
		return Access::canManage() && current_user_can( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own permission.
	}

	/**
	 * Gives the existing items with an ID above $afterId, in ID order.
	 *
	 * @param int    $afterId Only items after this ID; 0 starts from the beginning.
	 * @param int    $limit   How many items at most.
	 * @param string $search  Only items that match this text. A number matches the item's ID exactly; other text matches the title anywhere, and `%` and `_` stand for themselves.
	 * @return list<Item>
	 */
	public function items( int $afterId, int $limit, string $search = '' ): array {
		$search = trim( $search );
		$match  = '';
		$args   = array( $this->wpdb->posts, max( 0, $afterId ) );
		if ( 1 === preg_match( '/^[0-9]{1,18}$/', $search ) ) {
			$match  = ' AND ID = %d';
			$args[] = (int) $search;
		} elseif ( '' !== $search ) {
			$match  = ' AND post_title LIKE %s';
			$args[] = '%' . $this->wpdb->esc_like( $search ) . '%';
		}
		$args[] = max( 1, $limit );
		$rows   = $this->db->rows(
			"SELECT ID AS id, post_type AS type, post_title AS title FROM %i WHERE ID > %d AND post_type IN ( 'product', 'product_variation', 'shop_coupon' ) AND post_status <> 'auto-draft'" . $match . ' ORDER BY ID LIMIT %d',
			...$args
		);
		return $this->itemsOf( $rows );
	}

	/**
	 * Gives one existing item, or null when there is none.
	 *
	 * @param ItemKey $key The item.
	 */
	public function item( ItemKey $key ): ?Item {
		$type = self::POST_TYPES[ $key->source ] ?? null;
		if ( null === $type || 1 !== preg_match( '/^[1-9][0-9]*$/', $key->item ) ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT ID AS id, post_type AS type, post_title AS title FROM %i WHERE ID = %d AND post_type = %s',
			$this->wpdb->posts,
			(int) $key->item,
			$type
		);
		return $this->itemsOf( $rows )[0] ?? null;
	}

	/**
	 * Gives the titles of many products, variations and coupons, with one query for each 200 items.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,string> The titles keyed by "source:item".
	 */
	public function titles( array $keys ): array {
		$out = array();
		foreach ( array_chunk( $keys, self::CHUNK ) as $chunk ) {
			$wanted = array(); // Post ID => the keys that name it, which can differ in source.
			foreach ( $chunk as $key ) {
				if ( isset( self::POST_TYPES[ $key->source ] ) && 1 === preg_match( '/^[1-9][0-9]*$/', $key->item ) ) {
					$wanted[ (int) $key->item ][] = $key;
				}
			}
			if ( array() === $wanted ) {
				continue;
			}
			$ids  = array_keys( $wanted );
			$rows = $this->db->rows(
				'SELECT ID AS id, post_type AS type, post_title AS title FROM %i WHERE ID IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$this->wpdb->posts,
				...$ids
			);
			foreach ( $rows as $row ) {
				foreach ( $wanted[ (int) $row['id'] ] ?? array() as $key ) {
					if ( ( self::POST_TYPES[ $key->source ] ?? '' ) === $row['type'] ) {
						$out[ (string) $key ] = (string) $row['title'];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Gives the stored values of the items, never from a cache. A missing item is left out.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,array<string,?string>> Keyed by "source:item".
	 */
	public function read( array $keys ): array {
		$out = array();
		foreach ( array_chunk( $keys, self::CHUNK ) as $chunk ) {
			$out = array_merge( $out, $this->readChunk( $chunk ) );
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
			'current_price' => __( 'Current price', 'reusable-values' ),
			'regular_price' => __( 'Regular price', 'reusable-values' ),
			'sale_price'    => __( 'Sale price', 'reusable-values' ),
			'sale_start'    => __( 'Sale starts', 'reusable-values' ),
			'sale_end'      => __( 'Sale ends', 'reusable-values' ),
			'status'        => __( 'Status', 'reusable-values' ),
			'discount_type' => __( 'Discount type', 'reusable-values' ),
			'amount'        => __( 'Amount', 'reusable-values' ),
			'expires'       => __( 'Expires', 'reusable-values' ),
			default         => $field,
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
		if ( '' === $value ) {
			return $value;
		}
		switch ( $field ) {
			case 'sale_start':
			case 'sale_end':
			case 'expires':
				return ctype_digit( $value ) ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $value ) : $value;
			case 'status':
				if ( Recorder::GONE === $value ) {
					return __( 'Deleted', 'reusable-values' );
				}
				$status = get_post_status_object( $value );
				return null === $status ? $value : $status->label;
			case 'discount_type':
				return wc_get_coupon_types()[ $value ] ?? $value;
			default:
				return $value;
		}
	}

	/**
	 * Gives the address of the item's edit page, or null when it has none.
	 *
	 * @param ItemKey $key The item.
	 */
	public function editUrl( ItemKey $key ): ?string {
		$id = (int) $key->item;
		if ( 'variation' === $key->source ) {
			$id = (int) get_post_field( 'post_parent', $id );
		}
		return $id > 0 ? get_edit_post_link( $id, 'raw' ) : null;
	}

	/**
	 * Turns post rows into items.
	 *
	 * @param list<array<string,?string>> $rows Rows with id, type and title.
	 * @return list<Item>
	 */
	private function itemsOf( array $rows ): array {
		$items = array();
		foreach ( $rows as $row ) {
			$source = self::sourceOf( (string) $row['type'] );
			if ( null !== $source ) {
				$items[] = new Item( new ItemKey( $source, (string) $row['id'] ), (string) $row['title'], (int) $row['id'] );
			}
		}
		return $items;
	}

	/**
	 * Reads up to 200 items with one query for their posts and product types and one for their meta.
	 *
	 * @param list<ItemKey> $keys The items.
	 * @return array<string,array<string,?string>>
	 */
	private function readChunk( array $keys ): array {
		$wanted = array(); // Post ID => key.
		foreach ( $keys as $key ) {
			if ( isset( self::POST_TYPES[ $key->source ] ) && 1 === preg_match( '/^[1-9][0-9]*$/', $key->item ) ) {
				$wanted[ (int) $key->item ] = $key;
			}
		}
		if ( array() === $wanted ) {
			return array();
		}
		$ids       = array_keys( $wanted );
		$holders   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$posts     = $this->db->rows(
			"SELECT p.ID AS id, p.post_type AS type, p.post_status AS status, MIN( t.slug ) AS product_type FROM %i p LEFT JOIN %i tr ON tr.object_id = p.ID LEFT JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type' LEFT JOIN %i t ON t.term_id = tt.term_id WHERE p.ID IN ( {$holders} ) AND p.post_type IN ( 'product', 'product_variation', 'shop_coupon' ) GROUP BY p.ID, p.post_type, p.post_status",
			$this->wpdb->posts,
			$this->wpdb->term_relationships,
			$this->wpdb->term_taxonomy,
			$this->wpdb->terms,
			...$ids
		);
		$meta_keys = array_keys( self::PRODUCT_META + self::COUPON_META );
		$meta_rows = $this->db->rows(
			'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ( ' . $holders . ' ) AND meta_key IN ( ' . implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) ) . ' ) ORDER BY meta_id',
			$this->wpdb->postmeta,
			...$ids,
			...$meta_keys
		);
		$meta      = array();
		foreach ( $meta_rows as $row ) {
			$id  = (int) $row['post_id'];
			$key = (string) $row['meta_key'];
			if ( ! isset( $meta[ $id ][ $key ] ) ) { // The lowest meta_id comes first and wins.
				$meta[ $id ][ $key ] = (string) $row['meta_value'];
			}
		}
		$out = array();
		foreach ( $posts as $post ) {
			$id  = (int) $post['id'];
			$key = $wanted[ $id ] ?? null;
			if ( null === $key || ( self::POST_TYPES[ $key->source ] ?? '' ) !== $post['type'] ) {
				continue;
			}
			$out[ (string) $key ] = 'coupon' === $key->source
				? $this->couponFields( (string) $post['status'], $meta[ $id ] ?? array() )
				: $this->productFields( (string) $post['status'], 'product' === $key->source ? (string) $post['product_type'] : '', $meta[ $id ] ?? array() );
		}
		return $out;
	}

	/**
	 * Gives the fields of a product or a variation.
	 *
	 * @param string               $status      The post status.
	 * @param string               $productType The product type's slug, or an empty string.
	 * @param array<string,string> $meta        The item's meta values by key.
	 * @return array<string,?string>
	 */
	private function productFields( string $status, string $productType, array $meta ): array {
		$fields = array_fill_keys( self::PRODUCT_FIELDS, null );
		if ( ! in_array( $productType, self::STATUS_ONLY_TYPES, true ) ) {
			foreach ( self::PRODUCT_META as $meta_key => $field ) {
				$fields[ $field ] = $meta[ $meta_key ] ?? '';
			}
		}
		$fields['status'] = $status;
		return $fields;
	}

	/**
	 * Gives the fields of a coupon.
	 *
	 * @param string               $status The post status.
	 * @param array<string,string> $meta   The coupon's meta values by key.
	 * @return array<string,?string>
	 */
	private function couponFields( string $status, array $meta ): array {
		$expires = array_key_exists( 'date_expires', $meta ) ? $meta['date_expires'] : ( $meta['expiry_date'] ?? '' );
		return array(
			'discount_type' => $meta['discount_type'] ?? '',
			'amount'        => $meta['coupon_amount'] ?? '',
			'expires'       => $this->timestamp( $expires ),
			'status'        => $status,
		);
	}

	/**
	 * Turns a stored expiry into the timestamp WooCommerce would save for it.
	 *
	 * WooCommerce reads an old `expiry_date` such as `2026-12-31` as a date in the site's time zone, and saves a timestamp.
	 * Reading it the same way means a later save of the coupon is not a false change.
	 *
	 * @param string $stored The stored text.
	 */
	private function timestamp( string $stored ): string {
		if ( '0000-00-00 00:00:00' === $stored ) {
			return '';
		}
		if ( '' === $stored || is_numeric( $stored ) ) {
			return $stored;
		}
		try {
			return (string) wc_string_to_datetime( $stored )->getTimestamp();
		} catch ( \Throwable ) {
			return $stored;
		}
	}
}

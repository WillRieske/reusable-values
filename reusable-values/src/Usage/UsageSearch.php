<?php
/**
 * The search for where a value is used.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Usage;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ShortcodeText;
use ReusableValues\Core\Type;
use ReusableValues\Store\Db;
use ReusableValues\Store\ValueStore;

/**
 * Finds the content, widgets and formatted values that hold a value's shortcode.
 */
final class UsageSearch {

	/**
	 * How many posts one query reads.
	 */
	private const BATCH = 200;

	/**
	 * The post types besides the public ones that can hold the shortcode.
	 */
	private const EXTRA_TYPES = array( 'wp_block', 'wp_template', 'wp_template_part' );

	/**
	 * The statuses of the posts that count. Trashed posts, auto-drafts and revisions do not.
	 */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Creates the search.
	 *
	 * @param ValueStore $store The value store.
	 * @param Db         $db    The database, for the queries.
	 * @param \wpdb      $wpdb  WordPress's database object, used only for the posts table's name and `esc_like()`.
	 */
	public function __construct(
		private readonly ValueStore $store,
		private readonly Db $db,
		private readonly \wpdb $wpdb
	) {
	}

	/**
	 * Lists where a value is used: posts, then widgets, then other formatted values.
	 *
	 * @param string $name The value's name.
	 * @return list<UsageHit>
	 * @throws \ReusableValues\Store\DbError When a query fails.
	 */
	public function find( string $name ): array {
		return array_merge( $this->inPosts( $name ), $this->inWidgets( $name ), $this->inValues( $name ) );
	}

	/**
	 * Finds the posts that hold the shortcode, reading 200 at a time in ID order.
	 *
	 * @param string $name The value's name.
	 * @return list<UsageHit>
	 */
	private function inPosts( string $name ): array {
		$types = array_values( array_unique( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), self::EXTRA_TYPES ) ) );
		// A pattern in the source: the SQL below only narrows the rows, and ShortcodeText decides.
		$like = '%' . $this->wpdb->esc_like( '[' . ShortcodeText::TAG ) . '%';
		$sql  = 'SELECT ID, post_title, post_type, post_status, post_content, post_excerpt FROM %i WHERE post_type IN ('
			. implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN ('
			. implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) )
			. ') AND ( post_content LIKE %s OR post_excerpt LIKE %s ) AND ID > %d ORDER BY ID LIMIT ' . self::BATCH;

		$hits  = array();
		$after = 0;
		do {
			$rows = $this->db->rows( $sql, $this->wpdb->posts, ...$types, ...self::STATUSES, ...array( $like, $like, $after ) );
			foreach ( $rows as $row ) {
				$after = (int) $row['ID'];
				if ( ! $this->uses( $name, (string) $row['post_content'] ) && ! $this->uses( $name, (string) $row['post_excerpt'] ) ) {
					continue;
				}
				$title  = $this->plain( (string) $row['post_title'] );
				$hits[] = new UsageHit(
					'content',
					'' === $title ? __( '(no title)', 'reusable-values' ) : $title,
					$this->postDetail( (string) $row['post_type'], (string) $row['post_status'] ),
					$this->editUrl( $after, (string) $row['post_type'] )
				);
			}
			$more = count( $rows ) >= self::BATCH;
		} while ( $more );
		return $hits;
	}

	/**
	 * Finds the text and block widgets that hold the shortcode, in sidebars or not. Custom HTML widgets never show a value.
	 *
	 * @param string $name The value's name.
	 * @return list<UsageHit>
	 */
	private function inWidgets( string $name ): array {
		$active = array();
		foreach ( wp_get_sidebars_widgets() as $sidebar => $ids ) {
			// WordPress also parks the widgets of a vanished sidebar in `orphaned_widgets_N`, which no page shows.
			if ( 'wp_inactive_widgets' !== $sidebar && ! str_starts_with( (string) $sidebar, 'orphaned_widgets' ) && is_array( $ids ) ) {
				$active = array_merge( $active, array_map( 'strval', $ids ) );
			}
		}

		$hits = array();
		foreach ( array(
			'widget_text'  => array( 'text', 'text', __( 'Text widget', 'reusable-values' ) ),
			'widget_block' => array( 'block', 'content', __( 'Block widget', 'reusable-values' ) ),
		) as $option => list( $base, $key, $label ) ) {
			$instances = get_option( $option, array() );
			foreach ( is_array( $instances ) ? $instances : array() as $number => $instance ) {
				if ( ! is_int( $number ) || ! is_array( $instance ) || ! is_string( $instance[ $key ] ?? null ) || ! $this->uses( $name, $instance[ $key ] ) ) {
					continue;
				}
				$title  = is_string( $instance['title'] ?? null ) ? $this->plain( $instance['title'] ) : '';
				$hits[] = new UsageHit(
					'widget',
					'' === $title ? __( '(no title)', 'reusable-values' ) : $title,
					in_array( $base . '-' . $number, $active, true )
						? $label
						/* translators: %s: the kind of widget, such as "Text widget". */
						: sprintf( __( '%s, inactive', 'reusable-values' ), $label ),
					admin_url( 'widgets.php' )
				);
			}
		}
		return $hits;
	}

	/**
	 * Finds the other formatted values that include the value.
	 *
	 * @param string $name The value's name.
	 * @return list<UsageHit>
	 * @throws \ReusableValues\Store\DbError When the values cannot be read: a list without them would let a deletion pass.
	 */
	private function inValues( string $name ): array {
		$hits = array();
		foreach ( $this->store->readAllOrFail() as $other => $stored ) {
			if ( strval( $other ) === $name || Type::FormattedText->value !== $stored->type || ! $this->uses( $name, $stored->value ) ) {
				continue;
			}
			$hits[] = new UsageHit( 'value', '' === $stored->label ? strval( $other ) : $stored->label, __( 'Formatted value', 'reusable-values' ), null, strval( $other ) );
		}
		return $hits;
	}

	/**
	 * Tells whether the text's shortcodes name the value.
	 *
	 * @param string $name The value's name.
	 * @param string $text The text.
	 */
	private function uses( string $name, string $text ): bool {
		return in_array( $name, ShortcodeText::names( $text ), true );
	}

	/**
	 * Turns a title into plain text.
	 *
	 * @param string $title The title as stored.
	 */
	private function plain( string $title ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Gives the address of a post's edit screen. Templates and template parts open in the site editor, which has no such address.
	 *
	 * The address is built here and not by `get_edit_post_link()`, which answers null unless the current user may edit that post.
	 *
	 * @param int    $id   The post's ID.
	 * @param string $type The post type.
	 */
	private function editUrl( int $id, string $type ): ?string {
		return in_array( $type, array( 'wp_template', 'wp_template_part' ), true ) ? null : admin_url( 'post.php?post=' . $id . '&action=edit' );
	}

	/**
	 * Describes a post by its type and status, such as "Page, Draft".
	 *
	 * @param string $type   The post type.
	 * @param string $status The post status.
	 */
	private function postDetail( string $type, string $status ): string {
		$type_object   = get_post_type_object( $type );
		$status_object = get_post_status_object( $status );
		return sprintf(
			/* translators: 1: the post type, such as "Page". 2: the status, such as "Draft". */
			__( '%1$s, %2$s', 'reusable-values' ),
			null === $type_object ? $type : $type_object->labels->singular_name,
			null === $status_object ? $status : $status_object->label
		);
	}
}

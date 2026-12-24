<?php
/**
 * WordPress's personal data export and erasure, and the suggested privacy-policy text.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Admin\EntryView;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;

/**
 * Gives a person the history entries that carry their ID and display name, and says that an erasure request keeps them as an audit record.
 *
 * The export does not look at who asks: WordPress runs it from a request that a manager approved, and the entries belong to the person named by the address.
 */
final class Privacy {

	/**
	 * The key both lists use, and the export's group.
	 */
	public const KEY = 'reusable-values';

	/**
	 * How many entries one page of the export holds.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Creates the handler.
	 *
	 * @param History   $history The history.
	 * @param EntryView $view    Turns an entry into text. A coupon is always "Coupon" and its number there, never its code.
	 */
	public function __construct(
		private readonly History $history,
		private readonly EntryView $view
	) {
	}

	/**
	 * Adds the exporter and the eraser to WordPress's lists, and the suggested text to the privacy-policy guide.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'addExporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'addEraser' ) );
		// The function does nothing useful before admin_init.
		add_action( 'admin_init', array( $this, 'addPolicyText' ) );
	}

	/**
	 * Adds the exporter to the list.
	 *
	 * @param mixed $exporters The exporters other plugins registered.
	 * @return array<string,mixed>
	 */
	public function addExporter( mixed $exporters ): array {
		$list              = is_array( $exporters ) ? $exporters : array();
		$list[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Reusable Values history', 'reusable-values' ),
			'callback'               => array( $this, 'export' ),
		);

		return $list;
	}

	/**
	 * Adds the eraser to the list.
	 *
	 * @param mixed $erasers The erasers other plugins registered.
	 * @return array<string,mixed>
	 */
	public function addEraser( mixed $erasers ): array {
		$list              = is_array( $erasers ) ? $erasers : array();
		$list[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Reusable Values history', 'reusable-values' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $list;
	}

	/**
	 * Gives one page of a person's entries, newest first.
	 *
	 * The history can only be read from the newest entry on, with no offset, so page N reads N pages and keeps the last.
	 *
	 * @param string $email The person's address.
	 * @param int    $page  The page, counted from 1.
	 * @return array{data:list<array{group_id:string,group_label:string,item_id:string,data:list<array{name:string,value:string}>}>,done:bool}
	 * @throws DbError When the history cannot be read. WordPress then shows that the export failed.
	 */
	public function export( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( false === $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$query   = new HistoryQuery( userId: $user->ID );
		$before  = PHP_INT_MAX;
		$entries = array();
		try {
			$last = max( 1, $page );
			for ( $step = 1; $step <= $last; $step++ ) {
				$entries = $this->history->page( $query, self::PAGE_SIZE, $before );
				if ( array() === $entries ) {
					break;
				}
				$before = $entries[ count( $entries ) - 1 ]->id;
			}
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			throw $e;
		}
		$this->view->preload( array_map( static fn( HistoryEntry $entry ): ItemKey => new ItemKey( $entry->source, $entry->item ), $entries ) );
		$data = array();
		foreach ( $entries as $entry ) {
			$data[] = array(
				'group_id'    => self::KEY,
				'group_label' => __( 'Reusable Values history', 'reusable-values' ),
				'item_id'     => self::KEY . '-' . $entry->id,
				'data'        => $this->pairs( $entry ),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $entries ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Says that the entries are kept. It never removes anything: the history is permanent.
	 *
	 * @param string $email The person's address.
	 * @param int    $page  The page, counted from 1. It is not used, because nothing is removed.
	 * @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool}
	 */
	public function erase( string $email, int $page = 1 ): array {
		unset( $page );
		$user = get_user_by( 'email', $email );
		try {
			$has = false !== $user && array() !== $this->history->page( new HistoryQuery( userId: $user->ID ), 1 );
		} catch ( DbError $e ) {
			// The eraser changes nothing, so a read failure must not stop the other plugins' erasers.
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );

			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'The history could not be read, so entries may have been kept.', 'reusable-values' ) ),
				'done'           => true,
			);
		}

		return array(
			'items_removed'  => false,
			'items_retained' => $has,
			'messages'       => array(
				$has
					? __( 'Reusable Values keeps its history of changes as a permanent audit record, so the entries that carry this person\'s name were kept.', 'reusable-values' )
					: __( 'Reusable Values found no history entries for an account with this address.', 'reusable-values' ),
			),
			'done'           => true,
		);
	}

	/**
	 * Gives the suggested privacy-policy text to WordPress's privacy guide.
	 */
	public function addPolicyText(): void {
		wp_add_privacy_policy_content( 'Reusable Values', wp_kses_post( wpautop( self::policyText() ) ) );
	}

	/**
	 * Gives the text a site can add to its privacy policy.
	 */
	public static function policyText(): string {
		return '<strong class="privacy-policy-tutorial">' . __( 'Suggested text:', 'reusable-values' ) . '</strong> '
			. __( 'Reusable Values keeps a permanent history of every change to the values it manages, and to WooCommerce prices and coupons when WooCommerce is active. Each entry records what changed, when, the reason typed, and the ID and display name of the staff member who made the change. The display name is saved as text, so the entry still names the person after their account is deleted. Entries are kept for as long as the site uses the plugin, as an audit record, so an erasure request cannot remove them. They are included in a personal data export. Entries of an account that was deleted cannot be found by its email address, because the history does not store one. The plugin collects nothing from visitors.', 'reusable-values' );
	}

	/**
	 * Gives the name and value pairs of one entry.
	 *
	 * @param HistoryEntry $entry The entry.
	 * @return list<array{name:string,value:string}>
	 */
	private function pairs( HistoryEntry $entry ): array {
		$cells = array(
			array( __( 'Time (UTC)', 'reusable-values' ), $this->view->utcText( $entry ) ),
			array( __( 'Source', 'reusable-values' ), EntryView::sourceLabel( $entry->source ) ),
			array( __( 'Item', 'reusable-values' ), $this->view->itemLabel( $entry->source, $entry->item ) ),
			array( __( 'Field', 'reusable-values' ), $this->view->fieldLabel( $entry ) ),
			array( __( 'Old value', 'reusable-values' ), $this->view->oldText( $entry ) ),
			array( __( 'New value', 'reusable-values' ), $this->view->newText( $entry ) ),
			array( __( 'Change', 'reusable-values' ), EntryView::typeLabel( $entry->type ) ),
			array( __( 'Route', 'reusable-values' ), EntryView::routeLabel( $entry->route ) ),
			array( __( 'Reason', 'reusable-values' ), $this->view->reason( $entry ) ),
			array( __( 'Name saved with the entry', 'reusable-values' ), $entry->userName ),
		);
		// WordPress runs the export through wp_kses(), which strips tags, so the text is escaped to arrive as it was stored. esc_html() would leave a stored `&amp;` alone, and the reader would see `&`.
		$pairs = array();
		foreach ( $cells as list( $name, $value ) ) {
			$pairs[] = array(
				'name'  => $name,
				'value' => htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', true ),
			);
		}

		return $pairs;
	}
}

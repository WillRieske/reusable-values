<?php
/**
 * The store tab: the live values of products, variations and coupons.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Log;
use ReusableValues\Source\Item;
use ReusableValues\Source\Source;
use ReusableValues\Store\DbError;

/**
 * Lists a source's items with the values it reads from the database now. It changes nothing: prices and coupons are edited in the store software.
 *
 * The tab takes the source and does not know what is behind it, so only the source calls the store software.
 */
final class WooCommerceTab implements Tab {

	/**
	 * How many items a page shows.
	 */
	public const PER_PAGE = 100;

	/**
	 * Gives the source, or null while the store software is not active.
	 *
	 * @var \Closure():?Source
	 */
	private \Closure $source;

	/**
	 * Gives the time the last whole check finished, or null.
	 *
	 * @var \Closure():?int
	 */
	private \Closure $finishedAt;

	/**
	 * Creates the tab.
	 *
	 * @param callable():?Source $source     Gives the source, or null. It is a function because the source is built after the plugin starts.
	 * @param callable():?int    $finishedAt Gives the time the last whole check finished, or null when none has.
	 */
	public function __construct( callable $source, callable $finishedAt ) {
		$this->source     = \Closure::fromCallable( $source );
		$this->finishedAt = \Closure::fromCallable( $finishedAt );
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'woocommerce';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return ( $this->source )()?->title() ?? __( 'Store', 'reusable-values' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isVisible(): bool {
		return ( $this->source )()?->isVisible() ?? false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function actions(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function handle(): void {
	}

	/**
	 * Prints the search, the list of items with their values, and the links to the other pages.
	 */
	public function render(): void {
		$source = ( $this->source )();
		if ( null === $source || ! $source->isVisible() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- These only choose what to show.
		$find  = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$after = isset( $_GET['after'] ) && is_string( $_GET['after'] ) && 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/', $_GET['after'] ) ? (int) $_GET['after'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->printChecked();
		$this->printSearch( $find );
		try {
			$items = $source->items( $after, self::PER_PAGE + 1, $find );
			$more  = count( $items ) > self::PER_PAGE;
			$items = array_slice( $items, 0, self::PER_PAGE );
			$keys  = array_map( static fn( Item $item ) => $item->key, $items );
			$read  = $source->read( $keys );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'The list could not be read. Try again, and check the database if it keeps happening.', 'reusable-values' ) );
			return;
		}
		if ( array() === $items ) {
			printf( '<p class="rv-empty">%s</p>', esc_html( '' === $find && 0 === $after ? __( 'There are no products or coupons yet.', 'reusable-values' ) : __( 'Nothing matches.', 'reusable-values' ) ) );
			$this->printPager( $find, $after, null );
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped rv-store"><caption class="screen-reader-text">' . esc_html__( 'Products, variations and coupons with their current values', 'reusable-values' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Name', 'reusable-values' ), __( 'Kind', 'reusable-values' ), __( 'Current values', 'reusable-values' ) ) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$this->printRow( $source, $item, $read[ (string) $item->key ] ?? array() );
		}
		echo '</tbody></table>';
		$this->printPager( $find, $after, $more ? $items[ count( $items ) - 1 ]->id : null );
	}

	/**
	 * Prints when the last whole check finished.
	 */
	private function printChecked(): void {
		$time = ( $this->finishedAt )();
		if ( null === $time ) {
			printf( '<p class="rv-checked">%s</p>', esc_html__( 'The check for changes the history has not seen has not finished yet. It runs when this page is opened.', 'reusable-values' ) );
			return;
		}
		printf(
			'<p class="rv-checked">%s</p>',
			/* translators: %s: a date and time. */
			esc_html( sprintf( __( 'The last check for changes the history has not seen finished %s.', 'reusable-values' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ) )
		);
	}

	/**
	 * Prints the search form.
	 *
	 * @param string $find The search text.
	 */
	private function printSearch( string $find ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="search-form rv-search">';
		printf( '<input type="hidden" name="page" value="%1$s"><input type="hidden" name="tab" value="%2$s">', esc_attr( Page::SLUG ), esc_attr( $this->slug() ) );
		printf( '<label class="screen-reader-text" for="rv-store-search">%s</label>', esc_html__( 'Search by name or number', 'reusable-values' ) );
		printf( '<input type="search" id="rv-store-search" name="s" value="%s"> ', reusable_values_escape_text( $find ) );
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Search by name or number', 'reusable-values' ) );
		echo '</form>';
	}

	/**
	 * Prints one row.
	 *
	 * @param Source                $source The source.
	 * @param Item                  $item   The item.
	 * @param array<string,?string> $fields Its stored values.
	 */
	private function printRow( Source $source, Item $item, array $fields ): void {
		$url   = $source->editUrl( $item->key );
		$label = '' === trim( $item->label ) ? EntryView::sourceLabel( $item->key->source ) . ' ' . $item->key->item : $item->label;
		printf( '<tr data-item="%s"><th scope="row">', esc_attr( (string) $item->key ) );
		echo null === $url ? esc_html( $label ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both parts are escaped.
		printf( '<br><span class="description">%s</span></th>', esc_html( '#' . $item->key->item ) );
		printf( '<td>%s</td><td><dl class="rv-fields">', esc_html( EntryView::sourceLabel( $item->key->source ) ) );
		foreach ( $fields as $field => $value ) {
			if ( null === $value ) {
				continue;
			}
			printf(
				'<dt>%1$s</dt><dd>%2$s</dd>',
				esc_html( $source->fieldLabel( (string) $field ) ),
				esc_html( '' === $value ? EntryView::BLANK : $source->display( $item->key, (string) $field, $value ) )
			);
		}
		echo '</dl></td></tr>';
	}

	/**
	 * Prints the First page and Next links.
	 *
	 * @param string   $find  The search text.
	 * @param int      $after The ID this page started after.
	 * @param int|null $next  The ID the next page starts after, or null on the last page.
	 */
	private function printPager( string $find, int $after, ?int $next ): void {
		if ( 0 === $after && null === $next ) {
			return;
		}
		$base = array( 'tab' => $this->slug() );
		if ( '' !== $find ) {
			$base['s'] = $find;
		}
		echo '<p class="rv-pager">';
		if ( $after > 0 ) {
			printf( '<a class="button rv-first" href="%1$s">%2$s</a> ', esc_url( Page::url( $base ) ), esc_html__( 'First page', 'reusable-values' ) );
		}
		if ( null !== $next ) {
			printf( '<a class="button rv-next" href="%1$s">%2$s</a>', esc_url( Page::url( array_merge( $base, array( 'after' => $next ) ) ) ), esc_html__( 'Next', 'reusable-values' ) );
		}
		echo '</p>';
	}
}

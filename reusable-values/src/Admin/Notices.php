<?php
/**
 * The notices that managers see on every admin page.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Core\ChangeType;
use ReusableValues\Messages;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryQuery;

/**
 * Says what needs a manager's attention: values that cannot be used, values changed directly in the database, values that plugin code registered badly, and the check that waits for the page to be opened.
 */
final class Notices {

	/**
	 * The option that holds the highest outside change a manager has dismissed.
	 */
	public const SEEN_OPTION = 'reusable_values_outside_seen';

	/**
	 * How many outside changes the notice looks at.
	 */
	private const LOOK_AT = 100;

	/**
	 * Gives name to problem code, from `Reader::problems()`.
	 *
	 * @var \Closure():array<string,string>
	 */
	private \Closure $problems;

	/**
	 * Gives name to failure code, from `Sync::failures()`.
	 *
	 * @var \Closure():array<string,string>
	 */
	private \Closure $failures;

	/**
	 * Tells whether the check of the store's prices waits for someone to open the page.
	 *
	 * @var \Closure():bool
	 */
	private \Closure $catchUpNeeded;

	/**
	 * Creates the notices.
	 *
	 * @param callable():array<string,string> $problems      Gives name to problem code: damaged, missing or type_mismatch.
	 * @param callable():array<string,string> $failures      Gives name to registration failure: type_differs_from_deleted, type_fixed or not_saved.
	 * @param History                         $history       The history, for the outside changes.
	 * @param callable():bool                 $catchUpNeeded Gives true only when the check has not finished and the current person may run it.
	 */
	public function __construct( callable $problems, callable $failures, private readonly History $history, callable $catchUpNeeded ) {
		$this->problems      = \Closure::fromCallable( $problems );
		$this->failures      = \Closure::fromCallable( $failures );
		$this->catchUpNeeded = \Closure::fromCallable( $catchUpNeeded );
	}

	/**
	 * Hooks the notices and the dismiss link.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'dismiss' ) );
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Handles the dismiss link: it remembers the highest outside change that was shown, and goes back to the page.
	 */
	public function dismiss(): void {
		if ( ! isset( $_GET['rv_dismiss'] ) || ! Access::canManage() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The token is checked next.
			return;
		}
		check_admin_referer( 'reusable-values-dismiss' );
		$id = is_string( $_GET['rv_dismiss'] ) ? absint( wp_unslash( $_GET['rv_dismiss'] ) ) : 0;
		update_option( self::SEEN_OPTION, $id, false );
		wp_safe_redirect( Page::url() );
		exit;
	}

	/**
	 * Prints the notices, if the person can manage values and there is something to say.
	 */
	public function render(): void {
		if ( ! Access::canManage() ) {
			return;
		}
		$problems = ( $this->problems )();
		$this->printProblems( $problems );
		$this->printOutsideChanges();
		$this->printFailures( ( $this->failures )(), $problems );
		// On the page itself the check is running, so "has not run yet" would be wrong and the link would point here.
		if ( ! Page::isCurrentScreen() && ( $this->catchUpNeeded )() ) {
			printf(
				'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'The first check of the store\'s prices and coupons has not run yet. It runs when the Reusable Values page is opened.', 'reusable-values' ),
				esc_url( Page::url() ),
				esc_html__( 'Open Reusable Values', 'reusable-values' )
			);
		}
	}

	/**
	 * Prints the values that cannot be used, each with what is wrong.
	 *
	 * @param array<string,string> $problems Name to problem code.
	 */
	private function printProblems( array $problems ): void {
		if ( array() === $problems ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Some reusable values cannot be used.', 'reusable-values' ) . '</strong></p><ul>';
		foreach ( $problems as $name => $code ) {
			printf( '<li>%1$s: %2$s</li>', $this->link( (string) $name ), esc_html( Messages::text( $code ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes.
		}
		echo '</ul></div>';
	}

	/**
	 * Prints the values that were changed directly in the database since the last dismissal, with the link that dismisses them.
	 */
	private function printOutsideChanges(): void {
		try {
			$entries = $this->history->page( new HistoryQuery( array( 'value' ), null, array( ChangeType::OutsideChange ) ), self::LOOK_AT );
		} catch ( DbError ) {
			return;
		}
		$seen    = (int) get_option( self::SEEN_OPTION, 0 );
		$names   = array();
		$highest = 0;
		foreach ( $entries as $entry ) {
			if ( $entry->id <= $seen ) {
				continue;
			}
			$highest               = max( $highest, $entry->id );
			$names[ $entry->item ] = true;
		}
		if ( array() === $names ) {
			return;
		}
		$links = array_map( fn( string $name ): string => $this->link( $name ), array_map( 'strval', array_keys( $names ) ) );
		printf(
			'<div class="notice notice-warning"><p>%1$s %2$s</p><p><a class="rv-dismiss" href="%3$s">%4$s</a></p></div>',
			esc_html__( 'These values were changed directly in the database, not through the Reusable Values page:', 'reusable-values' ),
			implode( ', ', $links ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes.
			esc_url(
				Page::url(
					array(
						'rv_dismiss' => $highest,
						'_wpnonce'   => wp_create_nonce( 'reusable-values-dismiss' ),
					)
				)
			),
			esc_html__( 'Dismiss', 'reusable-values' )
		);
	}

	/**
	 * Prints the values that plugin code registered but that could not be created or updated.
	 *
	 * A type conflict that is already shown as a problem for the same name is not shown again.
	 *
	 * @param array<string,string> $failures Name to failure code.
	 * @param array<string,string> $problems Name to problem code.
	 */
	private function printFailures( array $failures, array $problems ): void {
		$lines = array();
		foreach ( $failures as $name => $code ) {
			$name = (string) $name;
			if ( 'type_fixed' === $code && 'type_mismatch' === ( $problems[ $name ] ?? '' ) ) {
				continue;
			}
			$lines[] = $this->failureText( $name, $code );
		}
		if ( array() === $lines ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Some values that plugin code registered could not be set up.', 'reusable-values' ) . '</strong></p><ul>';
		foreach ( $lines as $line ) {
			echo '<li>' . $line . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- failureText() escapes.
		}
		echo '</ul></div>';
	}

	/**
	 * Gives the escaped sentence for one registration failure.
	 *
	 * @param string $name The value's name.
	 * @param string $code The failure code.
	 */
	private function failureText( string $name, string $code ): string {
		$sentence = match ( $code ) {
			/* translators: %s: the name of a value. */
			'type_differs_from_deleted' => __( 'Plugin code registers "%s" with a type that differs from a deleted value of the same name, so the value was not created.', 'reusable-values' ),
			/* translators: %s: the name of a value. */
			'type_fixed'                => __( 'Plugin code registers "%s" with a different type than the stored value has, so its settings were not updated.', 'reusable-values' ),
			/* translators: %s: the name of a value. */
			default                     => __( 'Plugin code registers "%s", but it could not be saved. Check that the database is working.', 'reusable-values' ),
		};

		return sprintf( esc_html( $sentence ), $this->link( $name ) );
	}

	/**
	 * Gives a link to a value's edit screen, escaped.
	 *
	 * @param string $name The value's name.
	 */
	private function link( string $name ): string {
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( Page::url( array( 'edit' => $name ) ) ), esc_html( $name ) );
	}
}

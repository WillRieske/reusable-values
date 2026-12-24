<?php
/**
 * The History tab: the filtered list of every change, the CSV download, and the forms that restore a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;
use ReusableValues\Log;
use ReusableValues\Messages;
use ReusableValues\RouteDetector;
use ReusableValues\Source\Sources;
use ReusableValues\Store\Actor;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\Outcome;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;

/**
 * Shows the entries of the sources the person may see, and nothing else, whatever the address says.
 */
final class HistoryTab implements Tab {

	/**
	 * How many entries a page shows.
	 */
	public const PER_PAGE = 50;

	/**
	 * How many items the item choice lists at most.
	 */
	private const ITEM_CHOICES = 200;

	/**
	 * The field that tells the CSV request from a request to look at the page.
	 */
	private const CSV_FIELD = 'rv_csv';

	/**
	 * The action of the CSV link's token.
	 */
	public const CSV_NONCE = 'reusable-values-history-csv';

	/**
	 * The address arguments the tab reads, which the tests send hostile text in.
	 *
	 * @var list<string>
	 */
	public const ARGUMENTS = array( 'source', 'item', 'type', 'user', 'from', 'to', 'group', 'before', 'offer', 'entry' );

	/**
	 * Gives the sources of history.
	 *
	 * @var \Closure():Sources
	 */
	private \Closure $sources;

	/**
	 * Ends the request after the CSV is sent.
	 *
	 * @var \Closure():void
	 */
	private \Closure $finish;

	/**
	 * Sends one header line.
	 *
	 * @var \Closure(string):void
	 */
	private \Closure $sendHeader;

	/**
	 * How many output buffers were open when the tab was made. Only the ones opened after that are cleared before the CSV.
	 *
	 * @var int
	 */
	private int $baseLevel;

	/**
	 * A restore that was refused, so that {@see self::render()} can show the form again with the reason.
	 *
	 * @var array{offer:string,entry:HistoryEntry,outcome:?Outcome,reason:string}|null
	 */
	private ?array $refused = null;

	/**
	 * Creates the tab.
	 *
	 * @param History                    $history    The history.
	 * @param ValueStore                 $store      The store, which restores values.
	 * @param callable():Sources         $sources    Gives the sources. It is a function because they are built after the plugin starts.
	 * @param EntryView                  $view       Turns an entry into text.
	 * @param HistoryCsv                 $csv        Writes the CSV file.
	 * @param RouteDetector              $detector   Tells how the request arrived.
	 * @param callable():void|null       $finish     Ends the request after the CSV. The default ends it with `exit`.
	 * @param callable(string):void|null $sendHeader Sends one header line. The default is PHP's `header()`.
	 */
	public function __construct(
		private readonly History $history,
		private readonly ValueStore $store,
		callable $sources,
		private readonly EntryView $view,
		private readonly HistoryCsv $csv,
		private readonly RouteDetector $detector,
		?callable $finish = null,
		?callable $sendHeader = null
	) {
		$this->sources    = \Closure::fromCallable( $sources );
		$this->baseLevel  = ob_get_level();
		$this->finish     = null === $finish
			? static function (): void {
				exit;
			}
			: \Closure::fromCallable( $finish );
		$this->sendHeader = null === $sendHeader
			? static function ( string $line ): void {
				header( $line );
			}
			: \Closure::fromCallable( $sendHeader );
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'history';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'History', 'reusable-values' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isVisible(): bool {
		return Access::canManage();
	}

	/**
	 * {@inheritDoc}
	 */
	public function actions(): array {
		return array( 'restore', 'bring-back' );
	}

	/**
	 * Gives what the filters of a request ask for, limited to the sources the person may see.
	 *
	 * The source list is never empty. A filter that asks for something the person may not see, such as a source or an item of a source they
	 * cannot see, gives null, which means no entries.
	 *
	 * @param array<string,string> $args The request's arguments, without slashes: source, item, type, user, from, to and group.
	 */
	public function queryFor( array $args ): ?HistoryQuery {
		$sources = $this->scope( $args );
		if ( null === $sources ) {
			return null;
		}
		$item   = null;
		$choice = $args['item'] ?? '';
		if ( '' !== $choice ) {
			$found = self::splitItem( $choice );
			if ( null === $found || ! in_array( $found->source, $sources, true ) ) {
				return null;
			}
			$sources = array( $found->source );
			$item    = $found->item;
		}
		$type  = ChangeType::tryFrom( $args['type'] ?? '' );
		$type  = ChangeType::Unknown === $type ? null : $type; // Unknown is for display only, and no filter chooses it.
		$user  = $args['user'] ?? '';
		$group = $args['group'] ?? '';

		return new HistoryQuery(
			$sources,
			$item,
			null === $type ? array() : array( $type ),
			1 === preg_match( '/\A[0-9]{1,18}\z/', $user ) ? (int) $user : null,
			self::bound( $args['from'] ?? '', false ),
			self::bound( $args['to'] ?? '', true ),
			1 === preg_match( '/\A[0-9]{1,18}\z/', $group ) ? (int) $group : null
		);
	}

	/**
	 * Handles a posted restore, or a request for the CSV file. Anything else is a request to look at the page, and changes nothing.
	 */
	public function handle(): void {
		$this->refused = null;
		$action        = $this->postedAction();
		if ( null !== $action ) {
			$this->restore( $action );
			return;
		}
		if ( isset( $_GET[ self::CSV_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only finds the request; the token is checked in download().
			$this->download();
		}
	}

	/**
	 * Prints the list with its filters, or the confirmation form of a restore.
	 */
	public function render(): void {
		$confirm = $this->confirmation();
		if ( null !== $confirm ) {
			$this->printConfirmation( $confirm['offer'], $confirm['entry'], $confirm['outcome'], $confirm['reason'] );
			return;
		}
		$args  = $this->requestArgs();
		$query = $this->queryFor( $args );
		$this->printFilters( $args );
		if ( null === $query ) {
			printf( '<p class="rv-empty">%s</p>', esc_html__( 'No entries match.', 'reusable-values' ) );
			return;
		}
		$before = self::beforeOf( $args );
		try {
			$entries = $this->history->page( $query, self::PER_PAGE + 1, $before );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'The history could not be read. Try again, and check the database if it keeps happening.', 'reusable-values' ) );
			return;
		}
		$more    = count( $entries ) > self::PER_PAGE;
		$entries = array_slice( $entries, 0, self::PER_PAGE );
		if ( array() === $entries ) {
			printf( '<p class="rv-empty">%s</p>', esc_html__( 'No entries match.', 'reusable-values' ) );
			$this->printPager( $args, null, $before );
			return;
		}
		$this->printTable( $entries );
		$this->printPager( $args, $more ? $entries[ count( $entries ) - 1 ]->id : null, $before );
	}

	/**
	 * Gives the posted action when it is one this tab handles.
	 */
	private function postedAction(): ?string {
		if ( ! isset( $_POST[ Page::ACTION_FIELD ] ) || ! is_string( $_POST[ Page::ACTION_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only finds which token to check.
			return null;
		}
		$action = sanitize_key( wp_unslash( $_POST[ Page::ACTION_FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.

		return in_array( $action, $this->actions(), true ) ? $action : null;
	}

	/**
	 * Restores or brings back a value from a posted form. A success redirects; a refusal is kept for {@see self::render()}.
	 *
	 * @param string $action `restore` or `bring-back`.
	 */
	private function restore( string $action ): void {
		if ( ! Access::canManage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'reusable-values' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'reusable-values-' . $action, '_wpnonce' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The token was checked just above.
		$id      = isset( $_POST['rv_entry'] ) && is_string( $_POST['rv_entry'] ) && 1 === preg_match( '/\A[0-9]{1,18}\z/', $_POST['rv_entry'] ) ? (int) $_POST['rv_entry'] : 0;
		$version = isset( $_POST['rv_version'] ) && is_string( $_POST['rv_version'] ) && 1 === preg_match( '/\A[0-9]{1,18}\z/', $_POST['rv_version'] ) ? (int) $_POST['rv_version'] : 0;
		$reason  = isset( $_POST['rv_reason'] ) && is_string( $_POST['rv_reason'] ) ? trim( wp_unslash( $_POST['rv_reason'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Kept as typed; it is escaped where it is printed.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		try {
			$entry = $this->history->entry( $id );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			$entry = null;
		}
		$offered = null === $entry ? null : EntryView::offer( $entry, $this->currentFor( $entry ) );
		if ( null === $entry || $offered !== $action ) {
			// The entry is gone, or the value changed since the form was made, so the offer no longer holds.
			$this->refused = array(
				'offer'   => $action,
				'entry'   => $entry ?? $this->missingEntry( $id ),
				'outcome' => Outcome::refused( array( 'form' => 'nothing_to_restore' ) ),
				'reason'  => $reason,
			);
			return;
		}
		$outcome = $this->store->restoreVersion( $entry->item, $entry->id, $version, Actor::current( $this->detector->route() ), $reason );
		if ( $outcome->saved ) {
			wp_safe_redirect(
				Page::url(
					array(
						'edit'   => $entry->item,
						'notice' => 'restore' === $action ? 'restored' : 'broughtback',
					)
				)
			);
			exit;
		}
		$this->refused = array(
			'offer'   => $action,
			'entry'   => $entry,
			'outcome' => $outcome,
			'reason'  => $reason,
		);
	}

	/**
	 * Sends the CSV file for the filters in the address, then ends the request.
	 */
	private function download(): void {
		if ( ! Access::canManage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'reusable-values' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CSV_NONCE );
		$query = $this->queryFor( $this->requestArgs() );

		// Nothing printed so far may end up in the file.
		while ( ob_get_level() > $this->baseLevel ) {
			ob_end_clean();
		}
		if ( ob_get_level() > 0 ) {
			ob_clean();
		}
		( $this->sendHeader )( 'Content-Type: text/csv; charset=utf-8' );
		( $this->sendHeader )( 'Content-Disposition: attachment; filename="reusable-values-history-' . gmdate( 'Ymd-His' ) . '.csv"' );
		( $this->sendHeader )( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		( $this->sendHeader )( 'X-Content-Type-Options: nosniff' );
		$out  = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response itself, not a file.
		$emit = static function ( string $text ) use ( $out ): void {
			if ( false !== $out ) {
				fwrite( $out, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The response itself, not a file.
			}
		};
		try {
			if ( null === $query ) {
				// A filter for what the person may not see: the file holds the header row and no entries.
				$this->csv->writeEmpty( $emit );
			} else {
				$this->csv->write( $query, $emit );
			}
		} catch ( DbError $e ) {
			Log::event( 'history_csv_failed', array( 'message' => $e->getMessage() ) );
			// The headers are gone, so the file ends with a line that says it is not whole.
			$this->csv->writeIncomplete( $emit );
		}
		if ( false !== $out ) {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The response itself, not a file.
		}
		( $this->finish )();
	}

	/**
	 * Gives the history sources the person may see: the IDs of every visible source.
	 *
	 * @return list<string>
	 */
	private function visibleIds(): array {
		$ids = array();
		foreach ( ( $this->sources )()->visible() as $source ) {
			array_push( $ids, ...$source->ids() );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Gives the sources the filters allow: the visible ones, narrowed by the posted source. Null means none.
	 *
	 * @param array<string,string> $args The request's arguments.
	 * @return list<string>|null
	 */
	private function scope( array $args ): ?array {
		$visible = $this->visibleIds();
		$picked  = $args['source'] ?? '';
		if ( '' !== $picked ) {
			$visible = array_values( array_intersect( $visible, array( $picked ) ) );
		}

		return array() === $visible ? null : $visible;
	}

	/**
	 * Splits a choice such as `product:123` into its item key.
	 *
	 * @param string $choice The choice.
	 */
	private static function splitItem( string $choice ): ?ItemKey {
		$parts = explode( ':', $choice, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return null;
		}

		return new ItemKey( $parts[0], $parts[1] );
	}

	/**
	 * Turns a day in the site's time zone into the UTC time of its first or last second.
	 *
	 * The day's own length counts, so a day with a clock change is converted correctly.
	 *
	 * @param string $day The day as "Y-m-d". Anything else gives null.
	 * @param bool   $end True for the last second of the day, false for the first.
	 */
	private static function bound( string $day, bool $end ): ?string {
		if ( 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $day ) ) {
			return null;
		}
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		if ( false === $start || $start->format( 'Y-m-d' ) !== $day ) {
			return null;
		}
		$utc = new \DateTimeZone( 'UTC' );
		if ( ! $end ) {
			return $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		}

		return $start->modify( '+1 day' )->setTimezone( $utc )->modify( '-1 second' )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Gives the ID the page starts below. A value that is not a plain number is ignored.
	 *
	 * @param array<string,string> $args The request's arguments.
	 */
	private static function beforeOf( array $args ): int {
		$text = $args['before'] ?? '';

		return 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/', $text ) ? (int) $text : PHP_INT_MAX;
	}

	/**
	 * Reads the request's arguments the tab uses, as plain text.
	 *
	 * @return array<string,string>
	 */
	private function requestArgs(): array {
		$args = array();
		foreach ( self::ARGUMENTS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- These only choose what to show, and the CSV link's token is checked before the file is made.
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$args[ $key ] = trim( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
			}
		}

		return $args;
	}

	/**
	 * Gives the restore form to show: after a refusal, or when the address asks for one the entry offers.
	 *
	 * @return array{offer:string,entry:HistoryEntry,outcome:?Outcome,reason:string}|null
	 */
	private function confirmation(): ?array {
		if ( null !== $this->refused ) {
			return $this->refused;
		}
		$args = $this->requestArgs();
		if ( ! isset( $args['offer'], $args['entry'] ) || ! in_array( $args['offer'], $this->actions(), true ) || 1 !== preg_match( '/\A[0-9]{1,18}\z/', $args['entry'] ) ) {
			return null;
		}
		try {
			$entry = $this->history->entry( (int) $args['entry'] );
		} catch ( DbError ) {
			$entry = null;
		}
		$offered = null === $entry ? null : EntryView::offer( $entry, $this->currentFor( $entry ) );
		if ( null === $entry || $offered !== $args['offer'] ) {
			return array(
				'offer'   => $args['offer'],
				'entry'   => $entry ?? $this->missingEntry( 0 ),
				'outcome' => Outcome::refused( array( 'form' => 'nothing_to_restore' ) ),
				'reason'  => '',
			);
		}

		return array(
			'offer'   => $args['offer'],
			'entry'   => $entry,
			'outcome' => null,
			'reason'  => '',
		);
	}

	/**
	 * Gives a stand-in entry for a request that names none that exists, so that the refusal can still be printed.
	 *
	 * @param int $id The ID that was asked for.
	 */
	private function missingEntry( int $id ): HistoryEntry {
		return new HistoryEntry( $id, 'value', '', 'value', null, null, ChangeType::Edit, null, '', gmdate( 'Y-m-d H:i:s' ), '', Route::Admin, null, null );
	}

	/**
	 * Prints the confirmation form of a restore, with the refusal if there was one.
	 *
	 * @param string       $offer   `restore` or `bring-back`.
	 * @param HistoryEntry $entry   The entry to restore.
	 * @param Outcome|null $outcome The refusal to show.
	 * @param string       $reason  The reason typed so far.
	 */
	private function printConfirmation( string $offer, HistoryEntry $entry, ?Outcome $outcome, string $reason ): void {
		$back = Page::url( array( 'tab' => 'history' ) );
		if ( null !== $outcome ) {
			printf( '<div class="notice notice-error" role="alert"><p>%s</p></div>', esc_html( $this->refusalText( $outcome ) ) );
		}
		$current = '' === $entry->item ? null : $this->store->find( $entry->item );
		if ( '' === $entry->item || EntryView::offer( $entry, $current ) !== $offer ) {
			// Nothing to confirm any more: the value changed since the link was made, or the entry offers nothing.
			printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( $back ), esc_html__( 'Back to the history', 'reusable-values' ) );
			return;
		}
		$restore = 'restore' === $offer;
		$version = $this->history->latestId( ItemKey::value( $entry->item ) );

		printf( '<h2>%s</h2>', esc_html( $restore ? __( 'Restore this value?', 'reusable-values' ) : __( 'Bring this value back?', 'reusable-values' ) ) );
		printf( '<form method="post" action="%s" class="rv-form rv-restore">', esc_url( Page::url( array( 'tab' => 'history' ) ) ) );
		wp_nonce_field( 'reusable-values-' . $offer, '_wpnonce', false );
		printf(
			'<input type="hidden" name="rv_action" value="%1$s"><input type="hidden" name="rv_entry" value="%2$d"><input type="hidden" name="rv_version" value="%3$d">',
			esc_attr( $offer ),
			(int) $entry->id,
			(int) $version
		);
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row">%1$s</th><td><code>%2$s</code></td></tr>', esc_html__( 'Value', 'reusable-values' ), esc_html( $entry->item ) );
		if ( null !== $current ) {
			printf( '<tr><th scope="row">%1$s</th><td class="rv-current-value">%2$s</td></tr>', esc_html__( 'Current value', 'reusable-values' ), reusable_values_escape_text( $this->view->currentText( $current ) ) );
		} else {
			printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html__( 'Current value', 'reusable-values' ), esc_html__( 'The value was deleted.', 'reusable-values' ) );
		}
		printf(
			'<tr><th scope="row">%1$s</th><td class="rv-restore-value">%2$s <span class="description">(%3$s)</span></td></tr>',
			esc_html__( 'Value to restore', 'reusable-values' ),
			reusable_values_escape_text( $this->view->newText( $entry ) ),
			esc_html( $this->view->whenText( $entry ) )
		);
		printf(
			'<tr><th scope="row"><label for="rv-restore-reason">%1$s</label></th><td><input type="text" id="rv-restore-reason" name="rv_reason" class="regular-text" value="%2$s"><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Reason', 'reusable-values' ),
			reusable_values_escape_text( $reason ),
			esc_html__( 'Optional. It is kept in the history with this change.', 'reusable-values' )
		);
		echo '</tbody></table>';
		printf(
			'<p><button type="submit" class="button button-primary">%1$s</button> <a class="button" href="%2$s">%3$s</a></p>',
			esc_html( $restore ? __( 'Restore this value', 'reusable-values' ) : __( 'Bring back', 'reusable-values' ) ),
			esc_url( $back ),
			esc_html__( 'Cancel', 'reusable-values' )
		);
		echo '</form>';
	}

	/**
	 * Gives the sentence for a refusal.
	 *
	 * @param Outcome $outcome The refusal.
	 */
	private function refusalText( Outcome $outcome ): string {
		$parts = array();
		foreach ( $outcome->errors as $error ) {
			if ( is_string( $error ) ) {
				$parts[] = Messages::text( $error, array( 'names' => implode( ' → ', $outcome->loop ) ) );
			} else {
				$parts[] = Messages::text( $error->error ?? 'not_saved', $error->params );
			}
		}

		return array() === $parts ? Messages::text( 'not_saved' ) : implode( ' ', array_values( array_unique( $parts ) ) );
	}

	/**
	 * Prints the filter form and the CSV link.
	 *
	 * @param array<string,string> $args The request's arguments.
	 */
	private function printFilters( array $args ): void {
		$scope = $this->scope( $args ) ?? array();

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="rv-filters">';
		printf( '<input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="history">', esc_attr( Page::SLUG ) );
		echo '<p>';
		$this->printSelect( 'source', __( 'Source', 'reusable-values' ), $this->sourceChoices(), $args['source'] ?? '' );
		$this->printSelect( 'item', __( 'Item', 'reusable-values' ), $this->itemChoices( $scope, $args['item'] ?? '' ), $args['item'] ?? '' );
		$types = array();
		foreach ( ChangeType::writable() as $type ) {
			$types[ $type->value ] = EntryView::typeLabel( $type );
		}
		$this->printSelect( 'type', __( 'Change', 'reusable-values' ), $types, $args['type'] ?? '' );
		$this->printSelect( 'user', __( 'User', 'reusable-values' ), $this->userChoices( $scope ), $args['user'] ?? '' );
		echo '</p><p>';
		printf(
			'<label>%1$s <input type="date" name="from" value="%2$s"></label> <label>%3$s <input type="date" name="to" value="%4$s"></label> ',
			esc_html__( 'From', 'reusable-values' ),
			esc_attr( $args['from'] ?? '' ),
			esc_html__( 'To', 'reusable-values' ),
			esc_attr( $args['to'] ?? '' )
		);
		if ( isset( $args['group'] ) && '' !== $args['group'] ) {
			printf( '<input type="hidden" name="group" value="%s">', esc_attr( $args['group'] ) );
		}
		printf( '<button type="submit" class="button">%s</button> ', esc_html__( 'Filter', 'reusable-values' ) );
		printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( Page::url( array( 'tab' => 'history' ) ) ), esc_html__( 'Clear filters', 'reusable-values' ) );
		printf(
			'<a class="button" href="%1$s">%2$s</a>',
			esc_url( wp_nonce_url( $this->link( $args, array( self::CSV_FIELD => '1' ), false ), self::CSV_NONCE ) ),
			esc_html__( 'Download CSV', 'reusable-values' )
		);
		echo '</p></form>';
		if ( isset( $args['group'] ) && '' !== $args['group'] ) {
			printf(
				'<p class="rv-group-note">%1$s <a href="%2$s">%3$s</a></p>',
				/* translators: %s: the number of the restore. */
				esc_html( sprintf( __( 'Showing the entries of restore number %s only.', 'reusable-values' ), $args['group'] ) ),
				esc_url( $this->link( $args, array(), false, array( 'group' ) ) ),
				esc_html__( 'Show every entry', 'reusable-values' )
			);
		}
	}

	/**
	 * Prints one choice list, with "All" first.
	 *
	 * @param string                   $name     The field's name.
	 * @param string                   $label    The label.
	 * @param array<int|string,string> $choices Value to text.
	 * @param string                   $selected The chosen value.
	 */
	private function printSelect( string $name, string $label, array $choices, string $selected ): void {
		printf( '<label>%1$s <select name="%2$s"><option value="">%3$s</option>', esc_html( $label ), esc_attr( $name ), esc_html__( 'All', 'reusable-values' ) );
		foreach ( $choices as $value => $text ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( $selected, (string) $value, false ), esc_html( $text ) );
		}
		echo '</select></label> ';
	}

	/**
	 * Gives the choices of the source filter: the visible sources only.
	 *
	 * @return array<string,string>
	 */
	private function sourceChoices(): array {
		$out = array();
		foreach ( $this->visibleIds() as $id ) {
			$out[ $id ] = EntryView::sourceLabel( $id );
		}

		return $out;
	}

	/**
	 * Gives the choices of the item filter: the items with the newest entries in the allowed sources, and the chosen item.
	 *
	 * @param list<string> $scope  The allowed sources.
	 * @param string       $chosen The item chosen now, as `source:item`.
	 * @return array<string,string>
	 */
	private function itemChoices( array $scope, string $chosen ): array {
		$out = array();
		try {
			$keys = $this->history->recentItems( $scope, self::ITEM_CHOICES );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			$keys = array();
		}
		$found = self::splitItem( $chosen );
		if ( null !== $found && in_array( $found->source, $scope, true ) ) {
			array_unshift( $keys, $found );
		}
		$this->view->preload( $keys );
		foreach ( $keys as $key ) {
			$out[ $key->source . ':' . $key->item ] = EntryView::sourceLabel( $key->source ) . ': ' . $this->view->itemLabel( $key->source, $key->item );
		}

		return $out;
	}

	/**
	 * Gives the choices of the user filter: the system, and every person with entries in the allowed sources, also people who were deleted since.
	 *
	 * @param list<string> $scope The allowed sources.
	 * @return array<int|string,string>
	 */
	private function userChoices( array $scope ): array {
		$out = array( '0' => __( 'System', 'reusable-values' ) );
		try {
			$users = array() === $scope ? array() : $this->history->users( $scope );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			$users = array();
		}
		foreach ( $users as $user ) {
			$name = '' === $user['name'] ? (string) $user['id'] : $user['name'];
			if ( false === get_userdata( $user['id'] ) ) {
				/* translators: %s: a person's name. */
				$name = sprintf( __( '%s (deleted)', 'reusable-values' ), $name );
			}
			$out[ (string) $user['id'] ] = $name;
		}

		return $out;
	}

	/**
	 * Gives an address of this tab with the filters of the request, with some changed.
	 *
	 * @param array<string,string> $args    The request's arguments.
	 * @param array<string,string> $set     Arguments to add or replace.
	 * @param bool                 $paging  Whether to keep the `before` argument.
	 * @param list<string>         $without Arguments to leave out.
	 */
	private function link( array $args, array $set, bool $paging, array $without = array() ): string {
		$keep = array( 'source', 'item', 'type', 'user', 'from', 'to', 'group' );
		if ( $paging ) {
			$keep[] = 'before';
		}
		$query = array( 'tab' => 'history' );
		foreach ( $keep as $key ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] && ! in_array( $key, $without, true ) ) {
				$query[ $key ] = $args[ $key ];
			}
		}

		return Page::url( array_merge( $query, $set ) );
	}

	/**
	 * Prints the Older and Newest links.
	 *
	 * @param array<string,string> $args   The request's arguments.
	 * @param int|null             $olderBefore The ID the next page starts below, or null when this is the last page.
	 * @param int                  $before The ID this page started below.
	 */
	private function printPager( array $args, ?int $olderBefore, int $before ): void {
		if ( null === $olderBefore && PHP_INT_MAX === $before ) {
			return;
		}
		echo '<p class="rv-pager">';
		if ( PHP_INT_MAX !== $before ) {
			printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( $this->link( $args, array(), false ) ), esc_html__( 'Newest', 'reusable-values' ) );
		}
		if ( null !== $olderBefore ) {
			printf( '<a class="button rv-older" href="%1$s">%2$s</a>', esc_url( $this->link( $args, array( 'before' => (string) $olderBefore ), false ) ), esc_html__( 'Older', 'reusable-values' ) );
		}
		echo '</p>';
	}

	/**
	 * Prints the table of entries.
	 *
	 * @param list<HistoryEntry> $entries The entries.
	 */
	private function printTable( array $entries ): void {
		echo '<table class="wp-list-table widefat fixed striped rv-history"><caption class="screen-reader-text">' . esc_html__( 'History of changes', 'reusable-values' ) . '</caption><thead><tr>';
		$headings = array(
			__( 'When', 'reusable-values' ),
			__( 'Item', 'reusable-values' ),
			__( 'Field', 'reusable-values' ),
			__( 'Old value', 'reusable-values' ),
			__( 'New value', 'reusable-values' ),
			__( 'Change', 'reusable-values' ),
			__( 'By', 'reusable-values' ),
			__( 'Reason', 'reusable-values' ),
			__( 'Actions', 'reusable-values' ),
		);
		foreach ( $headings as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';
		$this->view->preload( array_map( static fn( HistoryEntry $entry ): ItemKey => new ItemKey( $entry->source, $entry->item ), $entries ) );
		foreach ( $entries as $entry ) {
			$this->printRow( $entry );
		}
		echo '</tbody></table>';
	}

	/**
	 * Prints one row.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	private function printRow( HistoryEntry $entry ): void {
		$url = $this->view->itemUrl( $entry );
		printf( '<tr data-entry="%d">', (int) $entry->id );
		printf(
			'<td><time datetime="%1$s" title="%2$s">%3$s</time></td>',
			esc_attr( str_replace( ' ', 'T', $entry->createdAt ) . 'Z' ),
			esc_attr( $this->view->utcText( $entry ) . ' UTC' ),
			esc_html( $this->view->whenText( $entry ) )
		);
		$label = $this->view->itemLabel( $entry->source, $entry->item );
		printf(
			'<td><span class="rv-source">%1$s</span> %2$s</td>',
			esc_html( EntryView::sourceLabel( $entry->source ) ),
			null === $url ? esc_html( $label ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both parts are escaped.
		);
		printf( '<td>%s</td>', esc_html( $this->view->fieldLabel( $entry ) ) );
		printf( '<td>%s</td>', $this->cell( $entry->oldValue, $this->view->oldText( $entry ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cell() escapes.
		printf( '<td>%s</td>', $this->cell( $entry->newValue, $this->view->newText( $entry ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cell() escapes.
		echo '<td>' . esc_html( EntryView::typeLabel( $entry->type ) );
		if ( null !== $entry->restoreId ) {
			$name = null === $entry->restoreFile ? '' : ' (' . $entry->restoreFile . ')';
			printf(
				'<br><a class="rv-group-link" href="%1$s">%2$s</a>',
				esc_url(
					Page::url(
						array(
							'tab'   => 'history',
							'group' => $entry->restoreId,
						)
					)
				),
				/* translators: 1: the restore's number, 2: the backup file's name in brackets, or nothing. */
				esc_html( sprintf( __( 'Restore number %1$d%2$s', 'reusable-values' ), $entry->restoreId, $name ) )
			);
		}
		echo '</td>';
		printf( '<td>%1$s<br><span class="description">%2$s</span></td>', reusable_values_escape_text( $this->view->userLabel( $entry ) ), esc_html( EntryView::routeLabel( $entry->route ) ) );
		printf( '<td class="rv-reason">%s</td>', reusable_values_escape_text( $this->view->reason( $entry ) ) );
		echo '<td>';
		$offer = EntryView::offer( $entry, $this->currentFor( $entry ) );
		if ( null !== $offer ) {
			printf(
				'<a class="button rv-offer" href="%1$s">%2$s</a>',
				esc_url( EntryView::offerUrl( $entry, $offer ) ),
				esc_html( 'restore' === $offer ? __( 'Restore this value', 'reusable-values' ) : __( 'Bring back', 'reusable-values' ) )
			);
		}
		echo '</td></tr>';
	}

	/**
	 * Gives the HTML of an old or new value, with "none" and "blank" in a style that tells them from text.
	 *
	 * @param string|null $stored The stored text.
	 * @param string      $shown  The text to show.
	 */
	private function cell( ?string $stored, string $shown ): string {
		if ( null === $stored || '' === $stored ) {
			return '<em class="rv-none">' . reusable_values_escape_text( $shown ) . '</em>';
		}

		return reusable_values_escape_text( $shown );
	}

	/**
	 * Gives the value as stored now for an entry that can offer a restore, and null for every other entry, which needs no read.
	 *
	 * @param HistoryEntry $entry The entry.
	 */
	private function currentFor( HistoryEntry $entry ): ?StoredValue {
		return EntryView::holdsValue( $entry ) ? $this->store->find( $entry->item ) : null;
	}
}

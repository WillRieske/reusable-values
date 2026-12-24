<?php
/**
 * The Values tab: the list, and the screens for adding, editing and deleting a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Core\Type;
use ReusableValues\Log;
use ReusableValues\Messages;
use ReusableValues\Registry\Reader;
use ReusableValues\Registry\Registry;
use ReusableValues\RouteDetector;
use ReusableValues\Shortcode\ValueRenderer;
use ReusableValues\Store\Actor;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;
use ReusableValues\Store\Outcome;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;
use ReusableValues\Usage\UsageSearch;

/**
 * Handles the three posted forms (add, edit, delete) and prints the list and the forms.
 */
final class ValuesTab implements Tab {

	/**
	 * The longest value the list shows, in characters.
	 */
	private const SHORT = 100;

	/**
	 * How many entries the edit screen's own history shows.
	 */
	private const HISTORY_ROWS = 20;

	/**
	 * What the form showed after a refusal, so that {@see self::render()} can print it again.
	 *
	 * @var array{mode:string,typed:array<string,string>,outcome:Outcome}|null
	 */
	private ?array $refused = null;

	/**
	 * Creates the tab.
	 *
	 * @param ValueStore    $store    The store.
	 * @param Registry      $registry Tells which values are required.
	 * @param Reader        $reader   Reads values, and so finds the ones that cannot be used.
	 * @param History       $history  The history, for who changed a value last.
	 * @param UsageSearch   $usage    Finds where a value is used.
	 * @param ValueForm     $form     The form.
	 * @param RouteDetector $detector Tells how the request arrived.
	 * @param EntryView     $view     Turns history entries into text, for the value's own history.
	 */
	public function __construct(
		private readonly ValueStore $store,
		private readonly Registry $registry,
		private readonly Reader $reader,
		private readonly History $history,
		private readonly UsageSearch $usage,
		private readonly ValueForm $form,
		private readonly RouteDetector $detector,
		private readonly EntryView $view
	) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'values';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Values', 'reusable-values' );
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
		return array( 'add', 'edit', 'delete' );
	}

	/**
	 * Gives the name of the field that carries the token for an action.
	 *
	 * @param string $action The action: add, edit or delete.
	 */
	public static function nonceField( string $action ): string {
		return 'delete' === $action ? 'rv_delete_nonce' : '_wpnonce';
	}

	/**
	 * Handles a posted add, edit or delete. Anything else is a request to look at the page, and changes nothing.
	 *
	 * A refusal is kept for {@see self::render()}. A success redirects with a notice key.
	 */
	public function handle(): void {
		$this->refused = null;
		$action        = $this->postedAction();
		if ( null === $action ) {
			return;
		}
		if ( ! Access::canManage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'reusable-values' ), '', array( 'response' => 403 ) );
		}
		// The edit page holds two forms, so the delete window's token has its own name and the page has no repeated id.
		check_admin_referer( 'reusable-values-' . $action, self::nonceField( $action ) );

		// Every field is read by name. The store validates them, so nothing is sanitized here.
		$typed   = ValueForm::typedFromPost( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- The token was checked just above.
		$actor   = Actor::current( $this->detector->route() );
		$outcome = match ( $action ) {
			'add'    => $this->form->create( $typed, $actor ),
			'edit'   => $this->form->update( $typed, $actor ),
			default  => $this->store->delete( $typed['name'], (int) $typed['version'], fn(): array => $this->usedIn( $typed['name'] ), $actor, trim( $typed['reason'] ) ),
		};

		if ( $outcome->saved ) {
			$notice = match ( $action ) {
				'add'   => 'added',
				'edit'  => $outcome->changed ? 'saved' : 'unchanged',
				default => 'deleted',
			};
			wp_safe_redirect( Page::url( array( 'notice' => $notice ) ) );
			exit;
		}
		$this->refused = array(
			'mode'    => 'add' === $action ? 'add' : 'edit',
			'typed'   => 'delete' === $action ? ( null === $outcome->current ? $typed : ValueForm::typedFromStored( $outcome->current ) ) : $typed,
			'outcome' => $outcome,
		);
	}

	/**
	 * Prints the list, or the add or edit screen.
	 */
	public function render(): void {
		if ( null !== $this->refused ) {
			$this->screen( $this->refused['mode'], $this->refused['typed']['name'], $this->refused['typed']['type'], $this->refused['typed'], $this->refused['outcome'] );
			return;
		}
		$this->printNotice();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- These arguments only choose what to show.
		$edit = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ? sanitize_text_field( wp_unslash( $_GET['edit'] ) ) : null;
		$add  = isset( $_GET['add'] );
		$type = isset( $_GET['type'] ) && is_string( $_GET['type'] ) ? sanitize_text_field( wp_unslash( $_GET['type'] ) ) : '';
		$name = isset( $_GET['name'] ) && is_string( $_GET['name'] ) ? sanitize_text_field( wp_unslash( $_GET['name'] ) ) : '';
		$find = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null !== $edit ) {
			$this->screen( 'edit', $edit, '', array(), null );
		} elseif ( $add ) {
			$this->screen( 'add', $name, $type, array(), null );
		} else {
			$this->printList( $find );
		}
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
	 * Gives the titles of what uses a value, for the store's own check when it deletes.
	 *
	 * When the search fails, the answer is that something uses the value: a deletion is never allowed on a guess.
	 *
	 * @param string $name The value's name.
	 * @return list<string>
	 */
	private function usedIn( string $name ): array {
		try {
			return array_map( static fn( $hit ): string => $hit->title, $this->usage->find( $name ) );
		} catch ( DbError $e ) {
			Log::event( 'usage_failed', array( 'message' => $e->getMessage() ) );
			return array( __( 'The search failed.', 'reusable-values' ) );
		}
	}

	/**
	 * Prints the message for the `notice` argument, when it is one of ours.
	 */
	private function printNotice(): void {
		$key = isset( $_GET['notice'] ) && is_string( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message.
		$map = array(
			'added'       => array( 'success', __( 'The value was added.', 'reusable-values' ) ),
			'saved'       => array( 'success', __( 'The value was saved.', 'reusable-values' ) ),
			'deleted'     => array( 'success', __( 'The value was deleted. Its history is kept, and you can bring it back from there.', 'reusable-values' ) ),
			'restored'    => array( 'success', __( 'The earlier value was restored.', 'reusable-values' ) ),
			'broughtback' => array( 'success', __( 'The value was brought back.', 'reusable-values' ) ),
			'unchanged'   => array( 'info', __( 'Nothing was changed.', 'reusable-values' ) ),
		);
		if ( isset( $map[ $key ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $map[ $key ][0] ), esc_html( $map[ $key ][1] ) );
		}
	}

	/**
	 * Prints the notice for a read that failed. The cause is in the log.
	 */
	private function printReadError(): void {
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'The list could not be read. Try again, and check the database if it keeps happening.', 'reusable-values' ) );
	}

	/**
	 * Prints the add or the edit screen.
	 *
	 * @param string               $mode    `add` or `edit`.
	 * @param string               $name    The value's name.
	 * @param string               $type    The type's slug, for an add form.
	 * @param array<string,string> $typed   What to show, or an empty list to start from the stored value.
	 * @param Outcome|null         $outcome The refusal to show.
	 */
	private function screen( string $mode, string $name, string $type, array $typed, ?Outcome $outcome ): void {
		if ( 'add' === $mode ) {
			$this->printAdd( $name, $type, $typed, $outcome );
			return;
		}
		$stored = $this->store->find( $name );
		if ( null === $stored && $this->store->readFailed() ) {
			// A failed read says nothing about whether the value exists.
			$this->printReadError();
			return;
		}
		if ( null === $stored ) {
			printf( '<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>', esc_html( Messages::text( 'gone' ) ), esc_url( Page::url() ), esc_html__( 'Back to the values', 'reusable-values' ) );
			return;
		}
		// A form that was refused keeps the version it was opened with, so that a later save still notices what others saved since. After a conflict it takes the newer version.
		$opened        = (int) ( $typed['version'] ?? 0 );
		$conflict      = null !== $outcome && ( $outcome->errors['form'] ?? '' ) === 'changed_since';
		$version       = $opened > 0 && ! $conflict ? $opened : $stored->version; // The store keeps a value's version equal to its newest entry's ID.
		$typed         = array() === $typed ? ValueForm::typedFromStored( $stored ) : $typed;
		$typed['name'] = $stored->name;
		$typed['type'] = $stored->type;
		$required      = $this->registry->get( $stored->name );

		printf( '<h2>%s</h2>', reusable_values_escape_text( '' === $stored->label ? $stored->name : $stored->label ) );
		$this->form->render( 'edit', $typed, $outcome, $stored, $version, $required );
		$this->printShortcode( $stored->name );
		$this->printUsage( $stored, $version, null !== $required );
		$this->printHistory( $stored );
	}

	/**
	 * Prints the add screen: the first step asks for a name and a type, and the second shows the fields of that type.
	 *
	 * @param string               $name    The name typed so far.
	 * @param string               $type    The chosen type's slug.
	 * @param array<string,string> $typed   What to show after a refusal.
	 * @param Outcome|null         $outcome The refusal to show.
	 */
	private function printAdd( string $name, string $type, array $typed, ?Outcome $outcome ): void {
		echo '<h2>' . esc_html__( 'Add a value', 'reusable-values' ) . '</h2>';
		if ( null === Type::tryFrom( $type ) ) {
			$this->printTypeStep( $name, $type, $outcome );
			return;
		}
		if ( array() === $typed ) {
			$typed         = array_fill_keys( ValueForm::FIELDS, '' );
			$typed['name'] = $name;
			$typed['type'] = $type;
		}
		$this->form->render( 'add', $typed, $outcome, null, 0, null );
	}

	/**
	 * Prints the first step of adding: the name, the type, and a button that loads the fields. Nothing is submitted until the button is chosen.
	 *
	 * @param string       $name    The name typed so far.
	 * @param string       $type    The type chosen so far, which may be unknown.
	 * @param Outcome|null $outcome The refusal to show.
	 */
	private function printTypeStep( string $name, string $type, ?Outcome $outcome ): void {
		$error = null !== $outcome && isset( $outcome->errors['type'] ) && is_string( $outcome->errors['type'] ) ? Messages::text( $outcome->errors['type'] ) : '';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" id="rv-type-form" class="rv-form">';
		printf( '<input type="hidden" name="page" value="%s"><input type="hidden" name="add" value="1">', esc_attr( Page::SLUG ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="rv-name">%1$s</label></th><td><input type="text" id="rv-name" name="name" value="%2$s" class="regular-text" maxlength="64" autocapitalize="none" autocomplete="off" spellcheck="false" aria-describedby="rv-name-help"><p class="description" id="rv-name-help">%3$s</p></td></tr>',
			esc_html__( 'Name', 'reusable-values' ),
			esc_attr( $name ),
			esc_html__( 'Lowercase letters, digits and hyphens, starting with a letter. It goes in the shortcode, and it cannot be changed later.', 'reusable-values' )
		);
		echo '<tr><th scope="row"><label for="rv-type">' . esc_html__( 'Type', 'reusable-values' ) . '</label></th><td><select id="rv-type" name="type" aria-describedby="rv-type-error">';
		foreach ( ValueForm::typeChoices() as $slug => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $slug ), selected( $type, $slug, false ), esc_html( $label ) );
		}
		printf( '</select><p class="rv-error" id="rv-type-error">%s</p></td></tr>', esc_html( $error ) );
		echo '</tbody></table>';
		printf( '<p><button type="submit" class="button button-primary">%s</button> <a class="button" href="%s">%s</a></p>', esc_html__( 'Show fields', 'reusable-values' ), esc_url( Page::url() ), esc_html__( 'Cancel', 'reusable-values' ) );
		echo '</form>';
	}

	/**
	 * Prints the list of values, filtered by the search.
	 *
	 * @param string $find The search text, or an empty text for every value.
	 */
	private function printList( string $find ): void {
		// One read, which fails loudly: an empty answer after a failed read must not pass for a site without values.
		try {
			$all = $this->store->readAllOrFail();
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			$this->printReadError();
			return;
		}
		// The names come from the rows: PHP turns a digit-only array key into an integer.
		$values = array_values( $all );
		foreach ( $values as $stored ) {
			$this->reader->stored( $stored->name );
		}
		if ( '' !== $find ) {
			$values = array_values( array_filter( $values, fn( StoredValue $stored ): bool => $this->matches( $stored, $find ) ) );
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="search-form rv-search">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( Page::SLUG ) );
		printf( '<label class="screen-reader-text" for="rv-search">%s</label>', esc_html__( 'Search values', 'reusable-values' ) );
		printf( '<input type="search" id="rv-search" name="s" value="%s"> ', reusable_values_escape_text( $find ) );
		printf( '<button type="submit" class="button">%s</button> ', esc_html__( 'Search values', 'reusable-values' ) );
		printf( '<a class="button button-primary page-title-action" href="%s">%s</a>', esc_url( Page::url( array( 'add' => '1' ) ) ), esc_html__( 'Add value', 'reusable-values' ) );
		echo '</form>';

		if ( array() === $all ) {
			printf( '<p class="rv-empty">%s</p>', esc_html__( 'There are no values yet. Choose Add value, give the value a name and a type, and type what it should show. Then copy its shortcode into a page.', 'reusable-values' ) );
			return;
		}
		if ( array() === $values ) {
			printf( '<p class="rv-empty">%s</p>', esc_html__( 'No value matches that search.', 'reusable-values' ) );
			return;
		}

		$entries = $this->history->latestEntryOf( array_map( fn( StoredValue $stored ): ItemKey => ItemKey::value( $stored->name ), $values ) );
		echo '<table class="wp-list-table widefat fixed striped rv-values"><caption class="screen-reader-text">' . esc_html__( 'Reusable values', 'reusable-values' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Label', 'reusable-values' ), __( 'Value', 'reusable-values' ), __( 'Type', 'reusable-values' ), __( 'Last changed', 'reusable-values' ), __( 'Copy shortcode', 'reusable-values' ) ) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $values as $stored ) {
			$this->printRow( $stored, $entries[ 'value:' . $stored->name ] ?? null );
		}
		echo '</tbody></table>';
	}

	/**
	 * Prints one row of the list.
	 *
	 * @param StoredValue       $stored The value.
	 * @param HistoryEntry|null $entry  Its latest history entry.
	 */
	private function printRow( StoredValue $stored, ?HistoryEntry $entry ): void {
		$name    = $stored->name;
		$problem = $this->reader->problems()[ $name ] ?? null;
		$type    = $stored->typeOrNull();

		printf( '<tr data-name="%s">', esc_attr( $name ) );
		printf(
			'<th scope="row" class="column-label"><a class="rv-edit-link" href="%1$s">%2$s</a>',
			esc_url( Page::url( array( 'edit' => $name ) ) ),
			reusable_values_escape_text( '' === $stored->label ? $name : $stored->label )
		);
		if ( null !== $this->registry->get( $name ) ) {
			printf( ' <span class="rv-tag rv-tag-required">%s</span>', esc_html__( 'Required', 'reusable-values' ) );
		}
		if ( null !== $problem ) {
			printf( ' <span class="rv-tag rv-tag-problem" title="%1$s">%2$s</span>', esc_attr( Messages::text( $problem ) ), esc_html__( 'Problem', 'reusable-values' ) );
		}
		printf( '<br><code class="rv-name">%s</code></th>', esc_html( $name ) );

		$text = null === $type ? $stored->value : ValueRenderer::plain( $type, $stored->value );
		if ( mb_strlen( $text, 'UTF-8' ) > self::SHORT ) {
			$text = mb_substr( $text, 0, self::SHORT, 'UTF-8' ) . '…';
		}
		printf( '<td>%s</td>', reusable_values_escape_text( $text ) );
		printf( '<td>%s</td>', reusable_values_escape_text( null === $type ? $stored->type : ValueForm::typeLabel( $type ) ) );
		echo '<td>' . $this->changedText( $entry ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		printf(
			'<td><button type="button" class="button rv-copy" data-shortcode="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></button></td>',
			esc_attr( '[reusable_value name="' . $name . '"]' ),
			esc_html__( 'Copy shortcode', 'reusable-values' ),
			esc_html( $name )
		);
		echo '</tr>';
	}

	/**
	 * Gives the HTML for the time and the person of a value's latest change.
	 *
	 * @param HistoryEntry|null $entry The latest entry.
	 */
	private function changedText( ?HistoryEntry $entry ): string {
		if ( null === $entry ) {
			return esc_html__( 'Not recorded', 'reusable-values' );
		}
		$time = strtotime( $entry->createdAt . ' UTC' );
		$when = false === $time ? $entry->createdAt : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
		$who  = '' === $entry->userName ? __( 'unknown', 'reusable-values' ) : $entry->userName;

		return sprintf(
			/* translators: 1: the date and time, 2: the person's name. */
			esc_html__( '%1$s by %2$s', 'reusable-values' ),
			'<time datetime="' . esc_attr( str_replace( ' ', 'T', $entry->createdAt ) . 'Z' ) . '">' . esc_html( (string) $when ) . '</time>',
			reusable_values_escape_text( $who )
		);
	}

	/**
	 * Tells whether a value matches a search, by label, name or shown value, ignoring case.
	 *
	 * @param StoredValue $stored The value.
	 * @param string      $find   The search text.
	 */
	private function matches( StoredValue $stored, string $find ): bool {
		$type = $stored->typeOrNull();
		$text = null === $type ? $stored->value : ValueRenderer::plain( $type, $stored->value );
		foreach ( array( $stored->label, $stored->name, $text ) as $haystack ) {
			if ( false !== mb_stripos( $haystack, $find, 0, 'UTF-8' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prints the shortcode and its copy button.
	 *
	 * @param string $name The value's name.
	 */
	private function printShortcode( string $name ): void {
		$shortcode = '[reusable_value name="' . $name . '"]';
		printf(
			'<p class="rv-shortcode">%1$s <code>%2$s</code> <button type="button" class="button rv-copy" data-shortcode="%3$s">%4$s</button></p>',
			esc_html__( 'Shortcode:', 'reusable-values' ),
			esc_html( $shortcode ),
			esc_attr( $shortcode ),
			esc_html__( 'Copy shortcode', 'reusable-values' )
		);
	}

	/**
	 * Prints the value's own history: its latest entries, with the restore buttons, and a link to the whole history.
	 *
	 * @param StoredValue $stored The value.
	 */
	private function printHistory( StoredValue $stored ): void {
		echo '<section class="rv-history-section"><h2>' . esc_html__( 'History of this value', 'reusable-values' ) . '</h2>';
		try {
			$entries = $this->history->page( new HistoryQuery( array( 'value' ), $stored->name ), self::HISTORY_ROWS );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			printf( '<p>%s</p></section>', esc_html__( 'The history could not be read.', 'reusable-values' ) );
			return;
		}
		if ( array() === $entries ) {
			printf( '<p>%s</p></section>', esc_html__( 'Nothing is recorded for this value yet.', 'reusable-values' ) );
			return;
		}
		echo '<table class="wp-list-table widefat fixed striped rv-value-history"><caption class="screen-reader-text">' . esc_html__( 'History of this value', 'reusable-values' ) . '</caption><thead><tr>';
		foreach ( array( __( 'When', 'reusable-values' ), __( 'Field', 'reusable-values' ), __( 'Old value', 'reusable-values' ), __( 'New value', 'reusable-values' ), __( 'Change', 'reusable-values' ), __( 'By', 'reusable-values' ), __( 'Reason', 'reusable-values' ), __( 'Actions', 'reusable-values' ) ) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			$offer = EntryView::offer( $entry, $stored );
			printf(
				'<tr data-entry="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>',
				(int) $entry->id,
				esc_html( $this->view->whenText( $entry ) ),
				esc_html( $this->view->fieldLabel( $entry ) ),
				reusable_values_escape_text( $this->view->oldText( $entry ) ),
				reusable_values_escape_text( $this->view->newText( $entry ) ),
				esc_html( EntryView::typeLabel( $entry->type ) ),
				reusable_values_escape_text( $this->view->userLabel( $entry ) ),
				reusable_values_escape_text( $this->view->reason( $entry ) )
			);
			if ( null !== $offer ) {
				printf( '<a class="button rv-offer" href="%1$s">%2$s</a>', esc_url( EntryView::offerUrl( $entry, $offer ) ), esc_html( 'restore' === $offer ? __( 'Restore this value', 'reusable-values' ) : __( 'Bring back', 'reusable-values' ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		printf(
			'<p><a href="%1$s">%2$s</a></p></section>',
			esc_url(
				Page::url(
					array(
						'tab'  => 'history',
						'item' => 'value:' . $stored->name,
					)
				)
			),
			esc_html__( 'See the whole history of this value', 'reusable-values' )
		);
	}

	/**
	 * Prints where the value is used, the Delete button, and the confirmation window.
	 *
	 * @param StoredValue $stored   The value.
	 * @param int         $version  The version the delete form carries.
	 * @param bool        $required Whether plugin code requires the value.
	 */
	private function printUsage( StoredValue $stored, int $version, bool $required ): void {
		$type  = $stored->typeOrNull();
		$shown = null === $type ? $stored->value : ValueRenderer::plain( $type, $stored->value );
		$limit = Help::searchLimits();

		echo '<section class="rv-usage-section"><h2>' . esc_html__( 'Where it is used', 'reusable-values' ) . '</h2>';
		printf( '<div id="rv-usage" data-name="%s" aria-live="polite">', esc_attr( $stored->name ) );
		printf( '<p class="rv-usage-status" id="rv-usage-status">%s</p><ul id="rv-usage-list"></ul>', esc_html__( 'Searching for where this value is used…', 'reusable-values' ) );
		printf( '<p><button type="button" class="button" id="rv-usage-retry" hidden>%s</button></p>', esc_html__( 'Try again', 'reusable-values' ) );
		echo '</div>';
		printf( '<p class="description" id="rv-usage-limits">%s</p>', esc_html( $limit ) );

		$reason = $required
			? __( 'Delete is disabled. Plugin code depends on this value.', 'reusable-values' )
			: __( 'Delete is disabled until the search has finished.', 'reusable-values' );
		printf(
			'<p><button type="button" class="button button-link-delete" id="rv-delete" data-required="%1$s" disabled aria-describedby="rv-delete-reason">%2$s</button> <span id="rv-delete-reason" data-in-use="%3$s">%4$s</span></p>',
			$required ? '1' : '0',
			esc_html__( 'Delete', 'reusable-values' ),
			esc_attr__( 'Delete is disabled while the list above is not empty.', 'reusable-values' ),
			esc_html( $reason )
		);
		echo '</section>';
		if ( $required ) {
			return;
		}

		printf( '<dialog id="rv-delete-dialog" aria-labelledby="rv-delete-title" aria-describedby="rv-delete-text"><form method="post" action="%s">', esc_url( Page::url( array( 'edit' => $stored->name ) ) ) );
		wp_nonce_field( 'reusable-values-delete', self::nonceField( 'delete' ), false );
		printf( '<input type="hidden" name="rv_action" value="delete"><input type="hidden" name="rv_name" value="%1$s"><input type="hidden" name="rv_version" value="%2$d">', esc_attr( $stored->name ), (int) $version );
		printf( '<h2 id="rv-delete-title">%s</h2><div id="rv-delete-text">', esc_html__( 'Delete this value?', 'reusable-values' ) );
		printf(
			'<p><strong>%1$s</strong> <code>%2$s</code></p><p>%3$s <span class="rv-delete-current">%4$s</span></p>',
			reusable_values_escape_text( '' === $stored->label ? $stored->name : $stored->label ),
			esc_html( $stored->name ),
			esc_html__( 'Current value:', 'reusable-values' ),
			reusable_values_escape_text( $shown )
		);
		printf( '<p>%s</p>', esc_html__( 'Its history is kept, and you can bring the value back from there.', 'reusable-values' ) );
		echo '<ul id="rv-delete-usage-list"></ul>';
		printf( '<p class="description">%s</p></div>', esc_html( $limit ) );
		printf( '<p><label for="rv-delete-reason-text">%s</label> <input type="text" id="rv-delete-reason-text" name="rv_reason" class="regular-text"></p>', esc_html__( 'Reason (optional)', 'reusable-values' ) );
		printf(
			'<p><button type="submit" class="button button-primary">%1$s</button> <button type="button" class="button" id="rv-delete-cancel" autofocus>%2$s</button></p>',
			esc_html__( 'Delete value', 'reusable-values' ),
			esc_html__( 'Cancel', 'reusable-values' )
		);
		echo '</form></dialog>';
	}
}

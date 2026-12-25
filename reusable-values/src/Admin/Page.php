<?php
/**
 * The plugin's admin page: the menu item, the tabs, the help and the scripts.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Messages;

/**
 * Holds the tabs, finds the one a request is for, and prints the frame around it.
 */
final class Page {

	/**
	 * The page's slug, which is the `page` value in its address.
	 */
	public const SLUG = 'reusable-values';

	/**
	 * The field that carries a posted action.
	 */
	public const ACTION_FIELD = 'rv_action';

	/**
	 * The tabs, in the order they are shown.
	 *
	 * @var list<Tab>
	 */
	private array $tabs;

	/**
	 * The page's hook suffix, once the menu item is added.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * The step that runs before a tab handles a request.
	 *
	 * @var \Closure():void
	 */
	private \Closure $prepare;

	/**
	 * Gives the reason the tables are not ready, or null when they are.
	 *
	 * @var \Closure():?string
	 */
	private \Closure $problem;

	/**
	 * Creates the page.
	 *
	 * @param Tab ...$tabs The tabs, in order.
	 */
	public function __construct( Tab ...$tabs ) {
		$this->tabs    = array_values( $tabs );
		$this->prepare = static function (): void {};
		$this->problem = static fn(): ?string => null;
	}

	/**
	 * Gives every tab, visible or not.
	 *
	 * @return list<Tab>
	 */
	public function tabs(): array {
		return $this->tabs;
	}

	/**
	 * Gives the address of the page.
	 *
	 * @param array<string,int|string> $args Query arguments. Their values are encoded here.
	 */
	public static function url( array $args = array() ): string {
		$query = array( 'page' => self::SLUG );
		foreach ( $args as $key => $value ) {
			$query[ $key ] = rawurlencode( (string) $value );
		}

		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * Gives the page the steps that belong to the plugin and not to a tab.
	 *
	 * @param callable():void    $prepare Runs first on every load of the page: it creates the tables if needed and records outside changes.
	 * @param callable():?string $problem Gives the reason the tables are not ready, or null when they are.
	 */
	public function setup( callable $prepare, callable $problem ): void {
		$this->prepare = \Closure::fromCallable( $prepare );
		$this->problem = \Closure::fromCallable( $problem );
	}

	/**
	 * Tells whether the admin screen being shown is this page.
	 */
	public static function isCurrentScreen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return null !== $screen && 'toplevel_page_' . self::SLUG === $screen->id;
	}

	/**
	 * Hooks the menu item and the scripts.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Adds the top-level menu item, and runs {@see self::handle()} when the page loads.
	 */
	public function addMenu(): void {
		$hook       = add_menu_page(
			__( 'Reusable Values', 'reusable-values' ),
			__( 'Reusable Values', 'reusable-values' ),
			Access::MANAGE,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-editor-quote'
		);
		$this->hook = $hook;
		add_action( 'load-' . $hook, array( $this, 'handle' ) );
	}

	/**
	 * Loads the page's scripts and styles, on this page only.
	 *
	 * @param string $hook The hook suffix of the admin page being loaded.
	 */
	public function assets( string $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		$base    = plugins_url( 'assets/', (string) constant( 'REUSABLE_VALUES_FILE' ) );
		$version = (string) constant( 'REUSABLE_VALUES_VERSION' );
		wp_enqueue_style( 'reusable-values-admin', $base . 'admin.css', array(), $version );
		// A page that cannot save anything has no forms, and the catch-up check starts only where this script is queued.
		if ( null !== ( $this->problem )() ) {
			return;
		}
		wp_enqueue_script( 'reusable-values-validation', $base . 'validation.js', array(), $version, true );
		wp_enqueue_script( 'reusable-values-admin', $base . 'admin.js', array( 'reusable-values-validation', 'wp-a11y' ), $version, true );
		wp_localize_script( 'reusable-values-admin', 'reusableValuesAdmin', self::scriptData() );
	}

	/**
	 * Runs when the page loads, before anything is printed.
	 *
	 * It stops people without the permission, adds the help, runs the setup step, and then lets the tab handle a posted action.
	 */
	public function handle(): void {
		if ( ! Access::canManage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'reusable-values' ), '', array( 'response' => 403 ) );
		}
		$this->addHelp();
		( $this->prepare )();
		if ( null !== ( $this->problem )() ) {
			return;
		}
		$tab = $this->postedTab() ?? $this->current();
		if ( null !== $tab ) {
			$tab->handle();
		}
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		echo '<div class="wrap rv-admin">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Reusable Values', 'reusable-values' ) . '</h1> ';
		echo '<a class="rv-help-link" href="#contextual-help-link">' . esc_html__( 'How reusable values work', 'reusable-values' ) . '</a>';
		echo '<hr class="wp-header-end">';
		echo '<p class="rv-intro">' . esc_html__( 'Text and numbers used in more than one place. Change them here and they change everywhere.', 'reusable-values' ) . '</p>';

		$problem = ( $this->problem )();
		if ( null !== $problem ) {
			echo '<div class="notice notice-error" role="alert"><p><strong>' . esc_html__( 'Reusable Values cannot save anything right now.', 'reusable-values' ) . '</strong> ' . esc_html( $problem ) . '</p></div></div>';
			return;
		}

		$tab = $this->current();
		$this->printTabs( $tab );
		if ( null !== $tab ) {
			$tab->render();
		}
		echo '</div>';
	}

	/**
	 * Gives the tab the request is for: the one the `tab` argument names, or the first visible tab.
	 */
	private function current(): ?Tab {
		$visible = array_values( array_filter( $this->tabs, static fn( Tab $tab ): bool => $tab->isVisible() ) );
		$wanted  = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing what to show changes nothing.
		foreach ( $visible as $tab ) {
			if ( $tab->slug() === $wanted ) {
				return $tab;
			}
		}

		return $visible[0] ?? null;
	}

	/**
	 * Gives the posted action when it is one of the given actions, and null for any other request.
	 *
	 * It only finds which token a tab has to check. It checks nothing itself.
	 *
	 * @param list<string> $actions The actions a tab handles.
	 */
	public static function postedAction( array $actions ): ?string {
		if ( ! isset( $_POST[ self::ACTION_FIELD ] ) || ! is_string( $_POST[ self::ACTION_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only finds which token to check.
			return null;
		}
		$action = sanitize_key( wp_unslash( $_POST[ self::ACTION_FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.

		return in_array( $action, $actions, true ) ? $action : null;
	}

	/**
	 * Gives the visible tab that lists the posted action, or null when no action is posted.
	 */
	private function postedTab(): ?Tab {
		if ( ! isset( $_POST[ self::ACTION_FIELD ] ) || ! is_string( $_POST[ self::ACTION_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The action only finds the tab. The tab checks the token before it does anything.
			return null;
		}
		$action = sanitize_key( wp_unslash( $_POST[ self::ACTION_FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
		foreach ( $this->tabs as $tab ) {
			if ( $tab->isVisible() && in_array( $action, $tab->actions(), true ) ) {
				return $tab;
			}
		}

		return null;
	}

	/**
	 * Prints the tab strip when more than one tab is visible.
	 *
	 * @param Tab|null $current The tab being shown.
	 */
	private function printTabs( ?Tab $current ): void {
		$visible = array_values( array_filter( $this->tabs, static fn( Tab $tab ): bool => $tab->isVisible() ) );
		if ( count( $visible ) < 2 ) {
			return;
		}
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Reusable Values sections', 'reusable-values' ) . '">';
		foreach ( $visible as $tab ) {
			$is_current = null !== $current && $current->slug() === $tab->slug();
			printf(
				'<a class="nav-tab%1$s" href="%2$s"%3$s>%4$s</a>',
				$is_current ? ' nav-tab-active' : '',
				esc_url( self::url( array( 'tab' => $tab->slug() ) ) ),
				$is_current ? ' aria-current="page"' : '',
				esc_html( $tab->title() )
			);
		}
		echo '</nav>';
	}

	/**
	 * Adds one help tab for each section of the help.
	 */
	private function addHelp(): void {
		$screen = get_current_screen();
		if ( null === $screen ) {
			return;
		}
		foreach ( Help::sections() as $slug => $section ) {
			$screen->add_help_tab(
				array(
					'id'      => 'reusable-values-' . $slug,
					'title'   => $section['title'],
					'content' => wp_kses_post( $section['html'] ),
				)
			);
		}
	}

	/**
	 * Gives what the page's script needs: where to ask, the token, the messages, and the words it prints.
	 *
	 * @return array<string,mixed>
	 */
	private static function scriptData(): array {
		return array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'action'   => UsageAjax::ACTION,
			'nonce'    => wp_create_nonce( UsageAjax::NONCE ),
			'messages' => Messages::templates(),
			'strings'  => array(
				/* translators: {fields}: the names of the empty fields, separated by commas. Leave {fields} as it is. */
				'needed'          => __( 'Still needed: {fields}.', 'reusable-values' ),
				/* translators: {fields}: the names of the fields to correct, separated by commas. Leave {fields} as it is. */
				'toCorrect'       => __( 'To correct: {fields}.', 'reusable-values' ),
				'separator'       => _x( ', ', 'between field names in a list', 'reusable-values' ),
				'name'            => _x( 'Name', 'field name in a list of fields', 'reusable-values' ),
				'value'           => _x( 'Value', 'field name in a list of fields', 'reusable-values' ),
				'limits'          => _x( 'Limits', 'field name in a list of fields', 'reusable-values' ),
				'label'           => _x( 'Label', 'field name in a list of fields', 'reusable-values' ),
				'description'     => _x( 'Description', 'field name in a list of fields', 'reusable-values' ),
				'copied'          => __( 'Copied', 'reusable-values' ),
				'copyFailed'      => __( 'Select the text and copy it yourself.', 'reusable-values' ),
				'searching'       => __( 'Searching for where this value is used…', 'reusable-values' ),
				'notUsed'         => __( 'Nothing uses this value.', 'reusable-values' ),
				'usedIn'          => __( 'This value is used in:', 'reusable-values' ),
				'searchFailed'    => __( 'The search for where this value is used failed.', 'reusable-values' ),
				'tryAgain'        => __( 'Try again', 'reusable-values' ),
				'deleteWaiting'   => __( 'Delete is disabled until the search has finished.', 'reusable-values' ),
				'deleteInUse'     => __( 'Delete is disabled while the list above is not empty.', 'reusable-values' ),
				'deleteRequired'  => __( 'Delete is disabled. Plugin code depends on this value.', 'reusable-values' ),
				'deleteFailed'    => __( 'Delete is disabled because the search failed.', 'reusable-values' ),
				'deleteAvailable' => __( 'Nothing uses this value, so it can be deleted.', 'reusable-values' ),
			),
		);
	}
}

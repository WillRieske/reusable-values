<?php
/**
 * Tests for the page frame: the tabs, the setup steps, the error state and the help.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\CatchUpAjax;
use ReusableValues\Admin\Help;
use ReusableValues\Admin\Page;
use ReusableValues\Admin\Tab;
use ReusableValues\Admin\UsageAjax;
use ReusableValues\Messages;
use ReusableValues\Plugin;
use ReusableValues\WooCommerce\CatchUpStep;

/**
 * Builds pages from small tabs, to see what the frame does without the real ones.
 */
final class PageTest extends AdminTestCase {

	/**
	 * Signs in a manager.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
	}

	// region url

	/**
	 * When arguments are given, url should build the page's address with them encoded.
	 *
	 * Method under test: {@see Page::url()}
	 */
	public function test_url_builds_the_address(): void {
		// Arrange & Act.
		$plain = Page::url();
		$edit  = Page::url( array( 'edit' => 'a b&c' ) );

		// Assert.
		$this->assertSame( admin_url( 'admin.php?page=reusable-values' ), $plain );
		$this->assertStringContainsString( 'edit=a%20b%26c', $edit );
	}

	// endregion url

	// region handle and render

	/**
	 * When the page is opened, it should show the heading, the intro line and a link to the help.
	 *
	 * Method under test: {@see Page::render()}
	 */
	public function test_the_page_shows_the_heading_the_line_and_the_help_link(): void {
		// Arrange & Act.
		$path = $this->xpath( $this->open( array() ) );

		// Assert.
		$this->assertSame( 'Reusable Values', $this->textAt( $path, '//h1' ) );
		$this->assertStringContainsString( 'Text and numbers used in more than one place. Change them here and they change everywhere.', (string) $this->textAt( $path, '//body' ) );
		$this->assertSame( 'How reusable values work', $this->textAt( $path, '//a[contains(@class,"rv-help-link")]' ) );
	}

	/**
	 * When the page is handled, it should add one help tab for each section of the help.
	 *
	 * Method under test: {@see Page::handle()}
	 */
	public function test_the_page_adds_the_help_tabs(): void {
		// Arrange & Act.
		$this->open( array() );

		// Assert.
		$screen = get_current_screen();
		$this->assertNotNull( $screen );
		$tabs = $screen->get_help_tabs();
		$this->assertCount( count( Help::TITLES ), $tabs );
		$this->assertSame( array_values( Help::TITLES ), array_column( $tabs, 'title' ) );
	}

	/**
	 * When the page runs, the setup step should run before the tab handles the request, and the tab renders last.
	 *
	 * Method under test: {@see Page::handle()}
	 */
	public function test_the_setup_runs_before_the_tab(): void {
		// Arrange.
		$log  = $this->newLog();
		$page = new Page( $this->tab( 'one', true, $log ) );
		$page->setup(
			static function () use ( $log ): void {
				$log[] = 'prepare';
			},
			static fn(): ?string => null
		);
		$_GET     = array( 'page' => 'reusable-values' );
		$_REQUEST = $_GET;

		// Act.
		$page->handle();
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();

		// Assert.
		$this->assertSame( array( 'prepare', 'handle:one', 'render:one' ), $log->getArrayCopy() );
		$this->assertStringContainsString( 'body one', $html );
	}

	/**
	 * When the tables are not ready, the page should show the reason and no tab.
	 *
	 * Method under test: {@see Page::render()}
	 */
	public function test_the_page_shows_an_error_and_no_forms_when_the_tables_are_not_ready(): void {
		// Arrange.
		$log  = $this->newLog();
		$page = new Page( $this->tab( 'one', true, $log ) );
		$page->setup( static function (): void {}, static fn(): string => 'The tables could not be created.' );
		$_GET     = array( 'page' => 'reusable-values' );
		$_REQUEST = $_GET;

		// Act.
		$page->handle();
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();

		// Assert.
		$this->assertSame( array(), $log->getArrayCopy(), 'No tab handles or renders.' );
		$this->assertStringContainsString( 'The tables could not be created.', $html );
		$path = $this->xpath( $html );
		$this->assertSame( 0, $this->countAt( $path, '//form' ) );
		$this->assertSame( 'alert', $this->attributeAt( $path, '//*[contains(@class,"notice-error")]', 'role' ) );
	}

	/**
	 * When a person without the permission opens the page, handle should stop the request.
	 *
	 * Method under test: {@see Page::handle()}
	 */
	public function test_a_visitor_is_stopped(): void {
		// Arrange.
		$this->asVisitor();

		// Act & Assert.
		$this->expectException( DieException::class );
		$this->open( array() );
	}

	/**
	 * When there are two visible tabs, the page should show the tab strip and pick the tab by its slug, and fall back to the first.
	 *
	 * Method under test: {@see Page::render()}
	 */
	public function test_the_page_picks_the_tab_by_slug(): void {
		// Arrange.
		$log  = $this->newLog();
		$page = new Page( $this->tab( 'one', true, $log ), $this->tab( 'two', true, $log ), $this->tab( 'hidden', false, $log ) );
		$page->setup( static function (): void {}, static fn(): ?string => null );
		$_GET     = array(
			'page' => 'reusable-values',
			'tab'  => 'two',
		);
		$_REQUEST = $_GET;

		// Act.
		ob_start();
		$page->render();
		$html     = (string) ob_get_clean();
		$_GET     = array(
			'page' => 'reusable-values',
			'tab'  => 'hidden',
		);
		$_REQUEST = $_GET;
		ob_start();
		$page->render();
		$fallback = (string) ob_get_clean();

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 2, $this->countAt( $path, '//nav//a' ), 'A hidden tab has no link.' );
		$this->assertSame( 'page', $this->attributeAt( $path, '//nav//a[normalize-space()="Tab two"]', 'aria-current' ) );
		$this->assertStringContainsString( 'body two', $html );
		$this->assertStringContainsString( 'body one', $fallback );
		$this->assertCount( 3, $page->tabs(), 'tabs() lists every tab, hidden ones too.' );
	}

	/**
	 * When a request posts an action that a tab lists, the page should give it to that tab, even when the query names another.
	 *
	 * Method under test: {@see Page::handle()}
	 */
	public function test_a_posted_action_goes_to_the_tab_that_lists_it(): void {
		// Arrange.
		$log  = $this->newLog();
		$page = new Page( $this->tab( 'one', true, $log ), $this->tab( 'two', true, $log, array( 'upload' ) ) );
		$page->setup( static function (): void {}, static fn(): ?string => null );
		$_GET     = array( 'page' => 'reusable-values' );
		$_POST    = array( 'rv_action' => 'upload' );
		$_REQUEST = array_merge( $_GET, $_POST );

		// Act.
		$page->handle();

		// Assert.
		$this->assertSame( array( 'handle:two' ), $log->getArrayCopy() );
	}

	// endregion handle and render

	// region plugin

	/**
	 * When the plugin starts, the page should hold the values tab first.
	 *
	 * Method under test: {@see Plugin::page()}
	 */
	public function test_the_plugin_builds_the_page_with_the_values_tab(): void {
		// Arrange & Act.
		$tabs = Plugin::page()->tabs();

		// Assert.
		$this->assertSame( 'values', $tabs[0]->slug() );
		$this->assertTrue( $tabs[0]->isVisible() );
		$this->assertContains( 'add', $tabs[0]->actions() );
		$this->assertContains( 'edit', $tabs[0]->actions() );
		$this->assertContains( 'delete', $tabs[0]->actions() );
	}

	// endregion plugin

	// region assets

	/**
	 * When WordPress loads the plugin's own page, assets should queue the style and both scripts, and give the script its token, messages and strings.
	 *
	 * Method under test: {@see Page::assets()}
	 */
	public function test_the_scripts_load_on_the_plugin_page_with_their_data(): void {
		// Arrange.
		$page = Plugin::page();
		$page->addMenu();
		$hook = 'toplevel_page_' . Page::SLUG;

		// Act.
		$page->assets( $hook );

		// Assert.
		try {
			$this->assertTrue( wp_style_is( 'reusable-values-admin', 'enqueued' ) );
			$this->assertTrue( wp_script_is( 'reusable-values-validation', 'enqueued' ) );
			$this->assertTrue( wp_script_is( 'reusable-values-admin', 'enqueued' ) );
			$this->assertContains( 'reusable-values-validation', wp_scripts()->registered['reusable-values-admin']->deps );
			$data = $this->scriptData();
			$this->assertEqualsCanonicalizing( array( 'ajaxUrl', 'action', 'nonce', 'messages', 'strings' ), array_keys( $data ) );
			$this->assertSame( admin_url( 'admin-ajax.php' ), $data['ajaxUrl'] );
			$this->assertSame( UsageAjax::ACTION, $data['action'] );
			$this->assertNotFalse( wp_verify_nonce( (string) $data['nonce'], UsageAjax::NONCE ) );
			$this->assertSame( Messages::templates(), $data['messages'] );
			$this->assertNotSame( array(), $data['strings'] );
		} finally {
			$this->unqueue();
		}
	}

	/**
	 * When WordPress loads any other admin page, assets should queue nothing.
	 *
	 * Method under test: {@see Page::assets()}
	 */
	public function test_no_script_loads_on_another_admin_page(): void {
		// Arrange.
		$page = Plugin::page();
		$page->addMenu();

		// Act.
		$page->assets( 'edit.php' );
		$page->assets( '' );

		// Assert.
		try {
			$this->assertFalse( wp_style_is( 'reusable-values-admin', 'enqueued' ) );
			$this->assertFalse( wp_script_is( 'reusable-values-validation', 'enqueued' ) );
			$this->assertFalse( wp_script_is( 'reusable-values-admin', 'enqueued' ) );
		} finally {
			$this->unqueue();
		}
	}

	/**
	 * When the tables are not ready, assets should queue no script, so that the catch-up check does not start on a page that cannot save anything.
	 *
	 * Method under test: {@see Page::assets()}
	 */
	public function test_no_script_loads_while_the_tables_are_not_ready(): void {
		// Arrange.
		$page = new Page( $this->tab( 'one', true, $this->newLog() ) );
		$page->setup( static function (): void {}, static fn(): string => 'The tables could not be created.' );
		$page->addMenu();
		$catch_up = new CatchUpAjax( static fn(): CatchUpStep => new CatchUpStep( '', 0, false ), static fn(): bool => true );

		// Act.
		$page->assets( 'toplevel_page_' . Page::SLUG );
		$catch_up->assets();

		// Assert.
		try {
			$this->assertFalse( wp_script_is( 'reusable-values-admin', 'enqueued' ) );
			$this->assertFalse( wp_script_is( 'reusable-values-catch-up', 'enqueued' ) );
		} finally {
			$this->unqueue();
			wp_dequeue_script( 'reusable-values-catch-up' );
			wp_deregister_script( 'reusable-values-catch-up' );
		}
	}

	// endregion assets

	/**
	 * Gives the data the page handed to its script, decoded.
	 *
	 * @return array<string,mixed>
	 */
	private function scriptData(): array {
		$text = (string) wp_scripts()->get_data( 'reusable-values-admin', 'data' );
		$this->assertSame( 1, preg_match( '/^var reusableValuesAdmin = (\{.*\});$/s', $text, $found ), 'The script carries its data.' );
		$data = json_decode( $found[1] ?? '', true );
		$this->assertIsArray( $data );

		/**
		 * The data is a JSON object, so its keys are strings.
		 *
		 * @var array<string,mixed> $data
		 */
		return $data;
	}

	/**
	 * Takes the plugin's style and scripts out of the queue, so that the next test starts clean.
	 */
	private function unqueue(): void {
		foreach ( array( 'reusable-values-admin', 'reusable-values-validation' ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		wp_dequeue_style( 'reusable-values-admin' );
		wp_deregister_style( 'reusable-values-admin' );
	}

	/**
	 * Gives an empty log for the small tabs.
	 *
	 * @return \ArrayObject<int,string>
	 */
	private function newLog(): \ArrayObject {
		return new \ArrayObject();
	}

	/**
	 * Builds a small tab that logs what it is asked and prints a line.
	 *
	 * @param string                   $slug    The slug.
	 * @param bool                     $visible Whether it is visible.
	 * @param \ArrayObject<int,string> $log Where the tab notes `handle:slug` and `render:slug`.
	 * @param list<string>             $actions The posted actions it handles.
	 */
	private function tab( string $slug, bool $visible, \ArrayObject $log, array $actions = array() ): Tab {
		return new class( $slug, $visible, $log, $actions ) implements Tab {
			/**
			 * Creates the tab.
			 *
			 * @param string                   $slug    The slug.
			 * @param bool                     $visible Whether it is visible.
			 * @param \ArrayObject<int,string> $log The shared log.
			 * @param list<string>             $actions The posted actions.
			 */
			public function __construct( private string $slug, private bool $visible, private \ArrayObject $log, private array $actions ) {
			}

			/**
			 * Gives the slug.
			 */
			public function slug(): string {
				return $this->slug;
			}

			/**
			 * Gives the title.
			 */
			public function title(): string {
				return 'Tab ' . $this->slug;
			}

			/**
			 * Tells whether the tab is visible.
			 */
			public function isVisible(): bool {
				return $this->visible;
			}

			/**
			 * Gives the posted actions.
			 *
			 * @return list<string>
			 */
			public function actions(): array {
				return $this->actions;
			}

			/**
			 * Notes the call.
			 */
			public function handle(): void {
				$this->log[] = 'handle:' . $this->slug;
			}

			/**
			 * Notes the call and prints a line.
			 */
			public function render(): void {
				$this->log[] = 'render:' . $this->slug;
				echo '<p>body ' . esc_html( $this->slug ) . '</p>';
			}
		};
	}
}

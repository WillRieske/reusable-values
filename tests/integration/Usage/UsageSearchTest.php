<?php
/**
 * Tests for the search that finds where a value is used.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Usage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\ChangeLog;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\DbError;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\Usage\UsageHit;
use ReusableValues\Usage\UsageSearch;
use ReusableValues\WpHtmlCleaner;

/**
 * Checks which posts, widgets and values the search lists for a value.
 */
final class UsageSearchTest extends IntegrationTestCase {

	/**
	 * The store.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The search under test.
	 *
	 * @var UsageSearch
	 */
	private UsageSearch $search;

	/**
	 * The widget options and sidebars the test changed, put back after it.
	 *
	 * @var array<string,mixed>
	 */
	private array $saved_options = array();

	/**
	 * Builds a store holding the value `processing-days` and a search over it.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$db           = new Db( $wpdb );
		$this->store  = new ValueStore( $db, new History( $db, new ChangeLog() ), new Schema( $db ), new Validator( new WpHtmlCleaner() ) );
		$this->search = new UsageSearch( $this->store, $db, $wpdb );
		$this->create( 'processing-days', Type::ShortText, '2 days' );
		foreach ( array( 'widget_text', 'widget_block', 'widget_custom_html', 'sidebars_widgets' ) as $option ) {
			$this->saved_options[ $option ] = get_option( $option, false );
		}
	}

	/**
	 * Puts the widget options back.
	 */
	protected function tearDown(): void {
		foreach ( $this->saved_options as $option => $value ) {
			if ( false === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		// Reset WordPress's in-memory copy of the sidebars, so later tests read the restored option.
		$GLOBALS['_wp_sidebars_widgets'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting WordPress's own cache is the point.
		parent::tearDown();
	}

	// region find in posts

	/**
	 * When a post of any listed status uses the value, find should list it with its type and status.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 *
	 * @param string $status  The post status.
	 * @param string $expects The status as people read it.
	 */
	#[DataProvider( 'provide_statuses' )]
	public function test_it_finds_a_page_in_each_listed_status( string $status, string $expects ): void {
		// Arrange.
		$id = $this->post( 'page', $status, '<p>Cook for [reusable_value name="processing-days"].</p>' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'content', $hits[0]->kind );
		$this->assertSame( 'Page, ' . $expects, $hits[0]->detail );
		$this->assertSame( 'Post ' . $id, $hits[0]->title );
		$this->assertNotNull( $hits[0]->url );
		$this->assertStringEndsWith( 'post.php?post=' . $id . '&action=edit', (string) $hits[0]->url );
	}

	/**
	 * Gives the statuses that count, and how people read them.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function provide_statuses(): array {
		return array(
			'published' => array( 'publish', 'Published' ),
			'draft'     => array( 'draft', 'Draft' ),
			'pending'   => array( 'pending', 'Pending' ),
			'private'   => array( 'private', 'Private' ),
			'scheduled' => array( 'future', 'Scheduled' ),
		);
	}

	/**
	 * When only a post's excerpt uses the value, find should list the post.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_finds_a_value_used_in_an_excerpt(): void {
		// Arrange.
		$id = $this->post( 'post', 'publish', 'Nothing here.', '[reusable_value name="processing-days"]' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'Post ' . $id, $hits[0]->title );
	}

	/**
	 * When a product, a synced pattern or a template part uses the value, find should list each.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	#[Group( 'woocommerce' )]
	public function test_it_finds_products_patterns_and_template_parts(): void {
		// Arrange.
		$text = '[reusable_value name="processing-days"]';
		$this->post( 'product', 'publish', $text );
		$this->post( 'wp_block', 'publish', $text );
		$this->post( 'wp_template_part', 'publish', $text );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 3, $hits );
		$this->assertSame( array( 'content' ), array_values( array_unique( array_map( static fn( UsageHit $hit ): string => $hit->kind, $hits ) ) ) );
	}

	/**
	 * When a synced pattern or a template part uses the value, find should list each. This one needs no store software.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_finds_patterns_and_template_parts(): void {
		// Arrange.
		$text = '[reusable_value name="processing-days"]';
		$this->post( 'wp_block', 'publish', $text );
		$this->post( 'wp_template_part', 'publish', $text );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 2, $hits );
		$this->assertSame( array( 'content' ), array_values( array_unique( array_map( static fn( UsageHit $hit ): string => $hit->kind, $hits ) ) ) );
	}

	/**
	 * When a template part or a template uses the value, find should list it without an edit link, because it has no post edit screen.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 *
	 * @param string $type The post type.
	 */
	#[DataProvider( 'provide_template_types' )]
	public function test_it_gives_no_link_for_templates( string $type ): void {
		// Arrange.
		$this->post( $type, 'publish', '[reusable_value name="processing-days"]' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'content', $hits[0]->kind );
		$this->assertNull( $hits[0]->url );
	}

	/**
	 * Gives the post types that have no edit link.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_template_types(): array {
		return array(
			'template part' => array( 'wp_template_part' ),
			'template'      => array( 'wp_template' ),
		);
	}

	/**
	 * When the block editor stored the quotes as a six-character escape, find should still list the post.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_finds_a_value_whose_quotes_the_block_editor_escaped(): void {
		// Arrange.
		$escaped = $this->escapedShortcode();
		$this->post( 'page', 'publish', $escaped );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
	}

	/**
	 * When another value's name only starts with this name, find should not list it.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_does_not_match_a_longer_name(): void {
		// Arrange.
		$this->post( 'page', 'publish', '[reusable_value name="processing-days-online"]' );

		// Act & Assert.
		$this->assertSame( array(), $this->search->find( 'processing-days' ) );
	}

	/**
	 * When the shortcode is escaped with a second pair of brackets, find should not list the post.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_ignores_an_escaped_shortcode(): void {
		// Arrange.
		$this->post( 'page', 'publish', '[[reusable_value name="processing-days"]]' );

		// Act & Assert.
		$this->assertSame( array(), $this->search->find( 'processing-days' ) );
	}

	/**
	 * When a post is in the trash or is a revision, find should not list it.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_ignores_trashed_posts_and_revisions(): void {
		// Arrange.
		$text = '[reusable_value name="processing-days"]';
		$this->post( 'page', 'trash', $text );
		$parent_id = $this->post( 'page', 'draft', 'No use here.' );
		$this->post( 'revision', 'inherit', $text, '', $parent_id );

		// Act & Assert.
		$this->assertSame( array(), $this->search->find( 'processing-days' ) );
	}

	/**
	 * When a post title holds markup, find should give the title as plain text.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_gives_titles_as_plain_text(): void {
		// Arrange.
		$this->post( 'page', 'publish', '[reusable_value name="processing-days"]', '', 0, '<b>Bold</b> <script>alert(1)</script>page' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertSame( 'Bold page', $hits[0]->title );
	}

	/**
	 * When a post has no title, find should call it "(no title)".
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_names_a_post_without_a_title(): void {
		// Arrange.
		$this->post( 'page', 'publish', '[reusable_value name="processing-days"]', '', 0, '' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertSame( '(no title)', $hits[0]->title );
	}

	/**
	 * When 201 posts use the value, find should read both batches and list all of them.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_reads_every_batch_of_posts(): void {
		// Arrange.
		$ids = array();
		for ( $i = 0; $i < 201; ++$i ) {
			$ids[] = $this->post( 'post', 'publish', '[reusable_value name="processing-days"]' );
		}

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 201, $hits );
		$this->assertSame( 'Post ' . end( $ids ), $hits[200]->title );
	}

	// endregion find in posts

	// region find in widgets

	/**
	 * When a text widget in a sidebar uses the value, find should list it as active.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_finds_an_active_text_widget(): void {
		// Arrange.
		$this->widgets(
			'widget_text',
			array(
				3 => array(
					'title' => 'Delivery',
					'text'  => '[reusable_value name="processing-days"]',
				),
			),
			array( 'sidebar-1' => array( 'text-3' ) )
		);

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'widget', $hits[0]->kind );
		$this->assertSame( 'Delivery', $hits[0]->title );
		$this->assertSame( 'Text widget', $hits[0]->detail );
	}

	/**
	 * When a block widget uses the value, find should list it.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_finds_a_block_widget(): void {
		// Arrange.
		$content = $this->escapedShortcode();
		$this->widgets( 'widget_block', array( 2 => array( 'content' => $content ) ), array( 'sidebar-1' => array( 'block-2' ) ) );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'widget', $hits[0]->kind );
		$this->assertSame( 'Block widget', $hits[0]->detail );
	}

	/**
	 * When a block widget is not in a sidebar, find should call it "Block widget, inactive".
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_labels_an_inactive_block_widget(): void {
		// Arrange.
		$this->widgets( 'widget_block', array( 2 => array( 'content' => $this->escapedShortcode() ) ), array( 'wp_inactive_widgets' => array( 'block-2' ) ) );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'Block widget, inactive', $hits[0]->detail );
	}

	/**
	 * When a text widget is only in the inactive widgets or in no sidebar, find should list it and say "inactive".
	 *
	 * Method under test: {@see UsageSearch::find()}
	 *
	 * @param array<string,list<string>> $sidebars Where the widgets sit.
	 */
	#[DataProvider( 'provide_inactive_placements' )]
	public function test_it_lists_an_inactive_widget_as_inactive( array $sidebars ): void {
		// Arrange.
		$this->widgets(
			'widget_text',
			array(
				3 => array(
					'title' => 'Delivery',
					'text'  => '[reusable_value name="processing-days"]',
				),
			),
			$sidebars
		);

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'Text widget, inactive', $hits[0]->detail );
	}

	/**
	 * Gives the placements that make a widget inactive.
	 *
	 * @return array<string,array{array<string,list<string>>}>
	 */
	public static function provide_inactive_placements(): array {
		return array(
			'inactive widgets only' => array( array( 'wp_inactive_widgets' => array( 'text-3' ) ) ),
			'no sidebar at all'     => array( array( 'sidebar-1' => array( 'text-9' ) ) ),
			'orphaned sidebar'      => array( array( 'orphaned_widgets_1' => array( 'text-3' ) ) ),
		);
	}

	/**
	 * When a widget has an empty title, find should call it "(no title)".
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_names_a_widget_without_a_title(): void {
		// Arrange.
		$this->widgets(
			'widget_text',
			array(
				3 => array(
					'title' => '',
					'text'  => '[reusable_value name="processing-days"]',
				),
			),
			array( 'sidebar-1' => array( 'text-3' ) )
		);

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertSame( '(no title)', $hits[0]->title );
	}

	/**
	 * When only a custom HTML widget holds the shortcode, find should not list it, because it never shows a value.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_does_not_search_custom_html_widgets(): void {
		// Arrange.
		$this->widgets(
			'widget_custom_html',
			array(
				4 => array(
					'title'   => 'Html',
					'content' => '[reusable_value name="processing-days"]',
				),
			),
			array( 'sidebar-1' => array( 'custom_html-4' ) )
		);

		// Act & Assert.
		$this->assertSame( array(), $this->search->find( 'processing-days' ) );
	}

	// endregion find in widgets

	// region find in values

	/**
	 * When another formatted value includes the value, find should list it once, even through a loop of two.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_lists_a_formatted_value_that_includes_it_once(): void {
		// Arrange.
		$this->create( 'intro', Type::FormattedText, '<p>Takes [reusable_value name="processing-days"] and [reusable_value name="processing-days"].</p>', 'Intro' );
		$this->setStoredValue( 'processing-days', '[reusable_value name="intro"]' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertCount( 1, $hits );
		$this->assertSame( 'value', $hits[0]->kind );
		$this->assertSame( 'Intro', $hits[0]->title );
		$this->assertSame( 'intro', $hits[0]->valueName, 'The edit link needs the name, which the label does not give.' );
	}

	/**
	 * When the values table cannot be read, find should fail, not give a list without the formatted values that include the value.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_fails_when_the_other_values_cannot_be_read(): void {
		// Arrange.
		$this->create( 'intro', Type::FormattedText, '<p>Takes [reusable_value name="processing-days"].</p>', 'Intro' );
		$this->store->forget();
		$table  = ( new Db( $GLOBALS['wpdb'] ) )->table( 'values' );
		$refuse = static function ( mixed $query ) use ( $table ): mixed {
			if ( is_string( $query ) && 1 === preg_match( '/^\s*SELECT .* FROM `' . preg_quote( $table, '/' ) . '`/s', $query ) ) {
				return 'SELECT * FROM rv_no_such_table';
			}
			return $query;
		};
		add_filter( 'query', $refuse );

		// Act & Assert.
		try {
			$this->expectException( DbError::class );
			$this->search->find( 'processing-days' );
		} finally {
			remove_filter( 'query', $refuse );
		}
	}

	/**
	 * When a formatted value that includes the value has a label with entity-like text, find should give the label as typed.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_gives_a_value_label_as_typed(): void {
		// Arrange.
		$this->create( 'intro', Type::FormattedText, '<p>Takes [reusable_value name="processing-days"].</p>', 'Tom &amp; Jo' );

		// Act.
		$hits = $this->search->find( 'processing-days' );

		// Assert.
		$this->assertSame( 'Tom &amp; Jo', $hits[0]->title );
	}

	/**
	 * When a damaged formatted value includes itself, find should not list it for itself.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_does_not_list_a_value_for_itself(): void {
		// Arrange.
		$this->create( 'intro', Type::FormattedText, '<p>Plain.</p>', 'Intro' );
		$this->setStoredValue( 'intro', '[reusable_value name="intro"]' );

		// Act & Assert.
		$this->assertSame( array(), $this->search->find( 'intro' ) );
	}

	/**
	 * When a short-text value holds the shortcode as literal text, find should not list it, because it shows inert text.
	 *
	 * Method under test: {@see UsageSearch::find()}
	 */
	public function test_it_does_not_search_short_text_values(): void {
		// Arrange.
		$this->create( 'note', Type::ShortText, '[reusable_value name="processing-days"]', 'Note' );

		// Act & Assert.
		$this->assertSame( array(), $this->search->find( 'processing-days' ) );
	}

	// endregion find in values

	/**
	 * Gives block-editor content whose shortcode has its quotes stored as the six-character escape.
	 */
	private function escapedShortcode(): string {
		$quote = chr( 92 ) . 'u0022';
		return '<!-- wp:shortcode -->[reusable_value name=' . $quote . 'processing-days' . $quote . ']<!-- /wp:shortcode -->';
	}

	/**
	 * Creates a value.
	 *
	 * @param string $name  The name.
	 * @param Type   $type  The type.
	 * @param string $value The value.
	 * @param string $label The label.
	 */
	private function create( string $name, Type $type, string $value, string $label = 'Label' ): void {
		$this->createValue( $name, $type, $value, $label, array(), 'Description.', $this->store, Actor::system( Route::Cli ) );
	}

	/**
	 * Sets a value's stored text directly, the way damaged data or a loop would come about.
	 *
	 * @param string $name  The name.
	 * @param string $value The text.
	 */
	private function setStoredValue( string $name, string $value ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => $value ), array( 'name' => $name ) );
		$this->store->forget();
	}

	/**
	 * Creates a post with exactly the given status.
	 *
	 * @param string      $type    The post type.
	 * @param string      $status  The status.
	 * @param string      $content The content.
	 * @param string      $excerpt The excerpt.
	 * @param int         $parent_id  The parent post, for a revision.
	 * @param string|null $title The title, or null for "Post" and the ID.
	 */
	private function post( string $type, string $status, string $content, string $excerpt = '', int $parent_id = 0, ?string $title = null ): int {
		global $wpdb;
		$id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_status'  => 'future' === $status ? 'draft' : $status,
				'post_title'   => 'placeholder',
				'post_content' => wp_slash( $content ),
				'post_excerpt' => wp_slash( $excerpt ),
				'post_parent'  => $parent_id,
			),
			true
		);
		$this->assertIsInt( $id );
		// Set the status and title directly: WordPress would change a past scheduled date, and filter the title.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status' => $status,
				'post_title'  => $title ?? 'Post ' . $id,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Stores a widget option and the sidebars that hold the widgets.
	 *
	 * @param string                          $option   The option name.
	 * @param array<int,array<string,string>> $widgets  The widget instances by number.
	 * @param array<string,list<string>>      $sidebars Sidebar => widget IDs.
	 */
	private function widgets( string $option, array $widgets, array $sidebars ): void {
		// A plus, not array_merge(), which would renumber the instances.
		update_option( $option, array( '_multiwidget' => 1 ) + $widgets );
		update_option( 'sidebars_widgets', array_merge( array( 'wp_inactive_widgets' => array() ), $sidebars, array( 'array_version' => 3 ) ) );
		// A front-end request reads WordPress's copy of the sidebars, which an earlier read may have filled.
		$GLOBALS['_wp_sidebars_widgets'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting WordPress's own cache is the point.
	}
}

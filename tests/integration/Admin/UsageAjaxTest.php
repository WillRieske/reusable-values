<?php
/**
 * Tests for the request that lists where a value is used.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\Page;
use ReusableValues\Admin\UsageAjax;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Store\DbError;
use ReusableValues\Usage\UsageHit;

/**
 * Sends requests to the handler with a recording sender, so nothing is printed or ended.
 */
final class UsageAjaxTest extends AdminTestCase {

	/**
	 * The answers the sender was given, as status and payload.
	 *
	 * @var list<array{int, array<string,mixed>}>
	 */
	private array $sent = array();

	/**
	 * The widget options as they were, to put back.
	 *
	 * @var array<string,mixed>
	 */
	private array $saved_options = array();

	/**
	 * Signs in a manager and keeps the widget options.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
		$this->sent = array();
		foreach ( array( 'widget_text', 'widget_block', 'sidebars_widgets' ) as $option ) {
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
		$GLOBALS['_wp_sidebars_widgets'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting WordPress's own cache is the point.
		parent::tearDown();
	}

	// region handle

	/**
	 * When a person without the permission asks, handle should answer 403 and not search.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_a_request_without_permission_is_refused(): void {
		// Arrange.
		$this->asRole( 'editor' );
		$searched = false;
		$ajax     = $this->ajax(
			static function () use ( &$searched ): array {
				$searched = true;
				return array();
			}
		);
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( 403, $this->sent[0][0] );
		$this->assertFalse( $searched );
	}

	/**
	 * When the token is missing or wrong, handle should answer 403 and not search.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_a_request_with_a_bad_token_is_refused(): void {
		// Arrange.
		$searched = 0;
		$ajax     = $this->ajax(
			static function () use ( &$searched ): array {
				++$searched;
				return array();
			}
		);

		// Act.
		$this->request( 'phone', 'nonsense123' );
		$ajax->handle();
		$this->request( 'phone', null );
		$ajax->handle();

		// Assert.
		$this->assertSame( array( 403, 403 ), array( $this->sent[0][0], $this->sent[1][0] ) );
		$this->assertSame( 0, $searched );
	}

	/**
	 * When the name is not a valid name, handle should answer 400.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_an_invalid_name_is_refused(): void {
		// Arrange.
		$ajax = $this->ajax( static fn(): array => array() );
		$this->request( 'Not A Name!', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( 400, $this->sent[0][0] );
	}

	/**
	 * When the search finds pages, handle should answer with each one's title, detail and edit address.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_it_lists_the_pages_that_use_the_value(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$id   = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Contact us',
				'post_content' => '<p>[reusable_value name="phone"]</p>',
			)
		);
		$ajax = new UsageAjax( static fn( string $name ): array => Plugin::usage()->find( $name ), $this->sender() );
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( 200, $this->sent[0][0] );
		$hits = $this->sent[0][1]['hits'];
		$this->assertCount( 1, $hits );
		$this->assertSame( 'Contact us', $hits[0]['title'] );
		$this->assertSame( 'Page, Published', $hits[0]['detail'] );
		$this->assertStringContainsString( 'post=' . $id, (string) $hits[0]['url'] );
	}

	/**
	 * When the search finds nothing, handle should answer with an empty list.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_it_gives_an_empty_list_when_nothing_uses_the_value(): void {
		// Arrange.
		$ajax = new UsageAjax( static fn( string $name ): array => Plugin::usage()->find( $name ), $this->sender() );
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( array( 200, array( 'hits' => array() ) ), $this->sent[0] );
	}

	/**
	 * When a value uses the value, handle should link it to that value's edit screen, and leave a template without a link.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_a_value_hit_links_to_its_edit_screen_and_a_template_has_no_link(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->createValue( 'intro', Type::FormattedText, '<p>Call [reusable_value name="phone"].</p>', 'Introduction' );
		wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_title'   => 'Home',
				'post_name'    => 'home',
				'post_content' => '[reusable_value name="phone"]',
			)
		);
		$ajax = new UsageAjax( static fn( string $name ): array => Plugin::usage()->find( $name ), $this->sender() );
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$hits = array();
		foreach ( $this->sent[0][1]['hits'] as $hit ) {
			$hits[ $hit['title'] ] = $hit;
		}
		$this->assertSame( Page::url( array( 'edit' => 'intro' ) ), $hits['Introduction']['url'] );
		$this->assertSame( 'value', $hits['Introduction']['kind'] );
		$this->assertArrayHasKey( 'Home', $hits );
		$this->assertNull( $hits['Home']['url'] );
	}

	/**
	 * When a widget outside every sidebar uses the value, handle should list it and say it is inactive.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_an_inactive_widget_is_listed_as_inactive(): void {
		// Arrange.
		update_option(
			'widget_text',
			array(
				'_multiwidget' => 1,
				3              => array(
					'title' => 'Old box',
					'text'  => '[reusable_value name="phone"]',
				),
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'wp_inactive_widgets' => array( 'text-3' ),
				'array_version'       => 3,
			)
		);
		$GLOBALS['_wp_sidebars_widgets'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting WordPress's own cache is the point.
		$ajax                            = new UsageAjax( static fn( string $name ): array => Plugin::usage()->find( $name ), $this->sender() );
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$hits = $this->sent[0][1]['hits'];
		$this->assertCount( 1, $hits );
		$this->assertSame( 'widget', $hits[0]['kind'] );
		$this->assertStringContainsString( 'inactive', $hits[0]['detail'] );
	}

	/**
	 * When the search fails, handle should answer 500 with a message, and not an empty list that would let the value be deleted.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_a_failed_search_is_an_error_and_not_an_empty_list(): void {
		// Arrange.
		$ajax = $this->ajax(
			static function (): array {
				throw new DbError( 'The query failed.' );
			}
		);
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( 500, $this->sent[0][0] );
		$this->assertArrayNotHasKey( 'hits', $this->sent[0][1] );
		$this->assertNotSame( '', (string) $this->sent[0][1]['message'] );
	}

	/**
	 * When a hit's title holds markup, handle should pass it as plain text, for the script to print as text.
	 *
	 * Method under test: {@see UsageAjax::handle()}
	 */
	public function test_titles_are_passed_as_text(): void {
		// Arrange.
		$ajax = $this->ajax( static fn(): array => array( new UsageHit( 'content', '<b>Bold</b>', 'Page, Published', null ) ) );
		$this->request( 'phone', wp_create_nonce( 'reusable-values-usage' ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( '<b>Bold</b>', $this->sent[0][1]['hits'][0]['title'] );
	}

	// endregion handle

	/**
	 * Builds the handler around a search.
	 *
	 * @param callable $find The search.
	 */
	private function ajax( callable $find ): UsageAjax {
		return new UsageAjax( $find, $this->sender() );
	}

	/**
	 * Gives a sender that records.
	 *
	 * @return callable(array<string,mixed>, int): void
	 */
	private function sender(): callable {
		return function ( array $payload, int $status ): void {
			$this->sent[] = array( $status, $payload );
		};
	}

	/**
	 * Sets the request variables.
	 *
	 * @param string      $name  The name.
	 * @param string|null $nonce The token, or null for none.
	 */
	private function request( string $name, ?string $nonce ): void {
		$_POST = array( 'name' => $name );
		if ( null !== $nonce ) {
			$_POST['nonce'] = $nonce;
		}
		$_POST    = wp_slash( $_POST );
		$_REQUEST = $_POST;
	}
}

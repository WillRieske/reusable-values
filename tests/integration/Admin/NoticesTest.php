<?php
/**
 * Tests for the notices that managers see on every admin page.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\Notices;
use ReusableValues\ChangeLog;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Messages;
use ReusableValues\Plugin;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Change;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;

// The tests change a value's row directly, as another plugin could.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Feeds the notices what the real objects would give, and reads what they print.
 */
final class NoticesTest extends AdminTestCase {

	/**
	 * The option that holds the highest outside change a manager has dismissed.
	 */
	private const SEEN = 'reusable_values_outside_seen';

	/**
	 * The history the notices read.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * Signs in a manager.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->asManager();
		$this->history = new History( new Db( $wpdb ), new ChangeLog() );
	}

	// region render

	/**
	 * When there is nothing to say, render should print nothing.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_prints_nothing_when_there_is_nothing_to_say(): void {
		// Arrange.
		$notices = $this->notices();

		// Act & Assert.
		$this->assertSame( '', $this->printed( $notices ) );
	}

	/**
	 * When a value has a problem, render should name it and say what is wrong, with the problem's own message.
	 *
	 * Method under test: {@see Notices::render()}
	 *
	 * @param string $code The problem code.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_problems' )]
	public function test_it_shows_a_problem( string $code ): void {
		// Arrange.
		$notices = $this->notices( array( 'phone' => $code ) );

		// Act.
		$html = $this->printed( $notices );

		// Assert.
		$this->assertStringContainsString( 'phone', $html );
		$this->assertStringContainsString( Messages::text( $code ), $html );
		$this->assertStringContainsString( 'edit=phone', $html );
	}

	/**
	 * When the code registers a value badly, render should show each of the three failure codes.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_shows_each_registration_failure(): void {
		// Arrange.
		$notices = $this->notices(
			array(),
			array(
				'first'  => 'type_differs_from_deleted',
				'second' => 'type_fixed',
				'third'  => 'not_saved',
			)
		);

		// Act.
		$path = $this->xpath( $this->printed( $notices ) );

		// Assert.
		foreach ( array( 'first', 'second', 'third' ) as $name ) {
			$this->assertSame( 1, $this->countAt( $path, '//*[contains(@class,"notice")][contains(.,"' . $name . '")]' ), 'There should be one notice line for ' . $name . '.' );
		}
		$text = (string) $this->textAt( $path, '//body' );
		$this->assertStringContainsString( 'deleted value', $text );
		$this->assertStringContainsString( 'different type', $text );
		$this->assertStringContainsString( 'could not be saved', $text );
	}

	/**
	 * When a failure and a problem report the same type conflict for a name, render should say it once.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_does_not_repeat_a_type_conflict(): void {
		// Arrange.
		$notices = $this->notices( array( 'phone' => 'type_mismatch' ), array( 'phone' => 'type_fixed' ) );

		// Act.
		$html = $this->printed( $notices );

		// Assert.
		$this->assertSame( 1, substr_count( $html, 'phone' ) - substr_count( $html, 'edit=phone' ) );
		$this->assertStringContainsString( Messages::text( 'type_mismatch' ), $html );
	}

	/**
	 * When another name has a type conflict that no problem reports, render should still show it.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_still_shows_a_type_conflict_for_another_name(): void {
		// Arrange.
		$notices = $this->notices(
			array( 'phone' => 'type_mismatch' ),
			array(
				'phone'  => 'type_fixed',
				'amount' => 'type_fixed',
			)
		);

		// Act.
		$html = $this->printed( $notices );

		// Assert.
		$this->assertStringContainsString( 'amount', $html );
	}

	/**
	 * When a name is a problem and also failed for another reason, render should show both.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_shows_a_different_failure_for_a_problem_name(): void {
		// Arrange.
		$notices = $this->notices( array( 'phone' => 'type_mismatch' ), array( 'phone' => 'not_saved' ) );

		// Act.
		$html = $this->printed( $notices );

		// Assert.
		$this->assertStringContainsString( 'could not be saved', $html );
		$this->assertStringContainsString( Messages::text( 'type_mismatch' ), $html );
	}

	/**
	 * When names or codes hold markup, render should print them only escaped.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_escapes_names(): void {
		// Arrange.
		$notices = $this->notices( array( '<script>alert(1)</script>' => 'damaged' ), array( '<img src=x onerror=alert(2)>' => 'not_saved' ) );

		// Act.
		$html = $this->printed( $notices );

		// Assert.
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	/**
	 * When the check of the store's prices needs the page opened, render should ask for it only when the callable says so.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_asks_to_open_the_page_for_the_check_only_when_needed(): void {
		// Arrange.
		set_current_screen( 'dashboard' );
		$needed = $this->notices( array(), array(), true );
		$not    = $this->notices( array(), array(), false );

		// Act.
		$asked = $this->printed( $needed );
		$quiet = $this->printed( $not );

		// Assert.
		$this->assertStringContainsString( 'page=reusable-values', $asked );
		$this->assertStringContainsString( 'Open', $asked );
		$this->assertSame( '', $quiet );
	}

	/**
	 * When the person is on the plugin's own page, where the check is running, render should not say that it has not run yet.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_it_does_not_ask_to_open_the_page_on_the_page_itself(): void {
		// Arrange.
		set_current_screen( 'toplevel_page_reusable-values' );
		$needed = $this->notices( array(), array(), true );

		// Act.
		$printed = $this->printed( $needed );

		// Assert.
		$this->assertSame( '', $printed );
	}

	/**
	 * When the person cannot manage values, render should print nothing at all.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_an_editor_sees_nothing(): void {
		// Arrange.
		$this->asRole( 'editor' );
		$notices = $this->notices( array( 'phone' => 'damaged' ), array( 'amount' => 'not_saved' ), true );

		// Act & Assert.
		$this->assertSame( '', $this->printed( $notices ) );
	}

	// endregion render

	// region outside changes and dismiss

	/**
	 * When a value was changed directly, render should name it with a dismiss link, and dismissing should hide it until the next change.
	 *
	 * Method under test: {@see Notices::dismiss()}
	 */
	public function test_outside_changes_are_shown_until_dismissed(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => '555 0999' ), array( 'name' => 'phone' ) );
		$changes = Plugin::store()->recordOutsideChanges( Actor::system( Route::Code ) );
		$this->assertNotSame( array(), $changes );
		$notices = $this->notices();

		// Act.
		$html = $this->printed( $notices );
		$path = $this->xpath( $html );
		$link = (string) $this->attributeAt( $path, '//a[contains(@class,"rv-dismiss")]', 'href' );
		parse_str( (string) wp_parse_url( html_entity_decode( $link ), PHP_URL_QUERY ), $query );
		$_GET     = wp_slash( $query );
		$_REQUEST = $_GET;
		try {
			$notices->dismiss();
			$this->fail( 'Dismissing did not redirect.' );
		} catch ( RedirectException ) {
			$this->addToAssertionCount( 1 );
		}
		$after = $this->printed( $notices );

		// Assert.
		$this->assertStringContainsString( 'phone', $html );
		$this->assertStringContainsString( 'changed directly', $html );
		$this->assertStringContainsString( '_wpnonce=', $link );
		$this->assertSame( $this->highest( $changes ), (int) get_option( self::SEEN ) );
		$this->assertSame( '', $after );
	}

	/**
	 * When the dismiss link has no valid token, dismiss should stop the request and keep the notice.
	 *
	 * Method under test: {@see Notices::dismiss()}
	 */
	public function test_dismissing_needs_a_token(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => '555 0999' ), array( 'name' => 'phone' ) );
		Plugin::store()->recordOutsideChanges( Actor::system( Route::Code ) );
		$notices  = $this->notices();
		$_GET     = array(
			'rv_dismiss' => '99999',
			'_wpnonce'   => 'nonsense123',
		);
		$_REQUEST = $_GET;

		// Act & Assert.
		try {
			$notices->dismiss();
			$this->fail( 'The request was not stopped.' );
		} catch ( DieException ) {
			$this->assertFalse( get_option( self::SEEN ) );
			$this->assertStringContainsString( 'phone', $this->printed( $notices ) );
		}
	}

	/**
	 * When there is no dismiss request, dismiss should do nothing.
	 *
	 * Method under test: {@see Notices::dismiss()}
	 */
	public function test_dismiss_does_nothing_without_a_request(): void {
		// Arrange.
		$_GET     = array();
		$_REQUEST = array();

		// Act.
		$this->notices()->dismiss();

		// Assert.
		$this->assertFalse( get_option( self::SEEN ) );
	}

	/**
	 * When a person who cannot manage values sends a dismiss request, dismiss should ignore it.
	 *
	 * Method under test: {@see Notices::dismiss()}
	 */
	public function test_an_editor_cannot_dismiss(): void {
		// Arrange.
		$this->asRole( 'editor' );
		$_GET     = array(
			'rv_dismiss' => '5',
			'_wpnonce'   => wp_create_nonce( 'reusable-values-dismiss' ),
		);
		$_REQUEST = $_GET;

		// Act.
		$this->notices()->dismiss();

		// Assert.
		$this->assertFalse( get_option( self::SEEN ) );
	}

	/**
	 * When a change is newer than the dismissed one, render should show only the new one.
	 *
	 * Method under test: {@see Notices::render()}
	 */
	public function test_a_newer_outside_change_shows_again(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->createValue( 'amount', Type::WholeNumber, '5', 'Amount' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => '555 0999' ), array( 'name' => 'phone' ) );
		$first = Plugin::store()->recordOutsideChanges( Actor::system( Route::Code ) );
		update_option( self::SEEN, $this->highest( $first ) );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => '6' ), array( 'name' => 'amount' ) );
		Plugin::store()->forget();
		Plugin::store()->recordOutsideChanges( Actor::system( Route::Code ) );

		// Act.
		$html = $this->printed( $this->notices() );

		// Assert.
		$this->assertStringContainsString( 'amount', $html );
		$this->assertStringNotContainsString( 'edit=phone', $html );
	}

	// endregion outside changes and dismiss

	/**
	 * Gives the problem codes the notices should show.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_problems(): array {
		return array(
			'damaged'       => array( 'damaged' ),
			'missing'       => array( 'missing' ),
			'type mismatch' => array( 'type_mismatch' ),
		);
	}

	/**
	 * Builds the notices around fixed answers.
	 *
	 * @param array<string,string> $problems    What `Reader::problems()` would give.
	 * @param array<string,string> $failures    What `Sync::failures()` would give.
	 * @param bool                 $catchUpNeed Whether the check needs the page opened.
	 */
	private function notices( array $problems = array(), array $failures = array(), bool $catchUpNeed = false ): Notices {
		return new Notices(
			static fn(): array => $problems,
			static fn(): array => $failures,
			$this->history,
			static fn(): bool => $catchUpNeed
		);
	}

	/**
	 * Gives what the notices print.
	 *
	 * @param Notices $notices The notices.
	 */
	private function printed( Notices $notices ): string {
		ob_start();
		$notices->render();

		return (string) ob_get_clean();
	}

	/**
	 * Gives the highest ID among changes.
	 *
	 * @param list<Change> $changes The changes.
	 */
	private function highest( array $changes ): int {
		return max( 0, ...array_map( static fn( Change $change ): int => $change->id, $changes ) );
	}
}

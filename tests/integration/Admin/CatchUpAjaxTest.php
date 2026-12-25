<?php
/**
 * Tests for the request that runs one batch of the catch-up check.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Admin\CatchUpAjax;
use ReusableValues\Plugin;
use ReusableValues\WooCommerce\CatchUp;
use ReusableValues\WooCommerce\CatchUpStep;

/**
 * Sends requests to the handler with a recording sender, so nothing is printed or ended.
 */
final class CatchUpAjaxTest extends AdminTestCase {

	use HistoryFixtures;

	/**
	 * The answers the sender was given, as status and payload.
	 *
	 * @var list<array{int, array<string,mixed>}>
	 */
	private array $sent = array();

	/**
	 * The cursors the batch function was given.
	 *
	 * @var list<string>
	 */
	private array $cursors = array();

	/**
	 * Signs in a manager.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
		$this->sent    = array();
		$this->cursors = array();
		$_POST         = array();
	}

	/**
	 * Removes the scripts the tests queued.
	 */
	protected function tearDown(): void {
		wp_dequeue_script( 'reusable-values-admin' );
		wp_deregister_script( 'reusable-values-admin' );
		wp_dequeue_script( 'reusable-values-catch-up' );
		wp_deregister_script( 'reusable-values-catch-up' );
		parent::tearDown();
	}

	// region handle

	/**
	 * When a person asks with the permission and the token, handle should answer with the next cursor, the number recorded and whether it failed.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	public function test_it_answers_with_next_recorded_and_failed(): void {
		// Arrange.
		$ajax = $this->ajax( new CatchUpStep( 'live:200', 3, false ) );
		$this->post( 'live:100' );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame(
			array(
				array(
					200,
					array(
						'next'     => 'live:200',
						'recorded' => 3,
						'failed'   => false,
					),
				),
			),
			$this->sent
		);
		$this->assertSame( array( 'live:100' ), $this->cursors );
	}

	/**
	 * When the batch failed, handle should say so and hand the cursor on unchanged.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	public function test_it_reports_a_failed_batch(): void {
		// Arrange.
		$ajax = $this->ajax( new CatchUpStep( 'live:0', 0, true ) );
		$this->post( '' );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertTrue( $this->sent[0][1]['failed'] );
		$this->assertSame( 'live:0', $this->sent[0][1]['next'] );
	}

	/**
	 * When a person lacks the plugin's permission, or the store's, handle should answer 403 and run nothing.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	public function test_it_needs_both_permissions(): void {
		// Arrange.
		$this->post( '' );
		$denied = $this->ajax( new CatchUpStep( '', 0, false ), false );
		$denied->handle();
		$this->asRole( 'editor' );
		$this->post( '' );
		$editor = $this->ajax( new CatchUpStep( '', 0, false ) );

		// Act.
		$editor->handle();

		// Assert.
		$this->assertSame( array( 403, 403 ), array_column( $this->sent, 0 ) );
		$this->assertSame( array(), $this->cursors );
	}

	/**
	 * When the token is wrong or missing, handle should answer 403 and run nothing.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	public function test_it_needs_the_token(): void {
		// Arrange.
		$ajax  = $this->ajax( new CatchUpStep( '', 0, false ) );
		$_POST = array( 'cursor' => '' );
		$ajax->handle();
		$_POST['nonce'] = 'abcdef1234';

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( array( 403, 403 ), array_column( $this->sent, 0 ) );
		$this->assertSame( array(), $this->cursors );
	}

	/**
	 * When the cursor is far longer than any cursor, handle should start from the beginning instead.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	public function test_a_cursor_that_is_too_long_starts_over(): void {
		// Arrange.
		$ajax = $this->ajax( new CatchUpStep( '', 0, false ) );
		$this->post( str_repeat( 'a', 500 ) );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( array( '' ), $this->cursors );
	}

	/**
	 * When the check throws, handle should answer 500 without the reason.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	public function test_an_error_gives_a_500(): void {
		// Arrange.
		$ajax = new CatchUpAjax(
			static function (): CatchUpStep {
				throw new \RuntimeException( 'secret detail' );
			},
			static fn(): bool => true,
			function ( array $payload, int $status ): void {
				$this->sent[] = array( $status, $payload );
			}
		);
		$this->post( '' );

		// Act.
		$ajax->handle();

		// Assert.
		$this->assertSame( 500, $this->sent[0][0] );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( $this->sent[0][1] ) );
	}

	/**
	 * When the real check runs through the handler to its end, the last answer should have no next cursor and the finished time should be set.
	 *
	 * Method under test: {@see CatchUpAjax::handle()}
	 */
	#[Group( 'woocommerce' )]
	public function test_the_real_check_runs_to_its_end(): void {
		// Arrange.
		$this->makeProduct( 'Widget', '10' );
		$catch_up = Plugin::catchUp();
		$this->assertNotNull( $catch_up );
		$ajax   = new CatchUpAjax(
			static fn( string $cursor ): CatchUpStep => $catch_up->batch( $cursor ),
			static fn(): bool => true,
			function ( array $payload, int $status ): void {
				$this->sent[] = array( $status, $payload );
			}
		);
		$cursor = '';

		// Act.
		for ( $i = 0; $i < 20; ++$i ) {
			$this->post( $cursor );
			$ajax->handle();
			$last   = $this->sent[ count( $this->sent ) - 1 ][1];
			$cursor = (string) $last['next'];
			if ( '' === $cursor || true === $last['failed'] ) {
				break;
			}
		}

		// Assert.
		$this->assertSame( '', $cursor );
		$this->assertFalse( $last['failed'] );
		$this->assertNotNull( $catch_up->finishedAt() );
	}

	// endregion handle

	// region assets

	/**
	 * When the page's script is queued and the person may see the store's data, assets should queue the catch-up script and hand over its data.
	 *
	 * Method under test: {@see CatchUpAjax::assets()}
	 */
	public function test_the_script_data_is_added_for_a_person_with_both_permissions(): void {
		// Arrange.
		wp_enqueue_script( 'reusable-values-admin', 'https://example.test/admin.js', array(), '1', true );
		$ajax = $this->ajax( new CatchUpStep( '', 0, false ) );

		// Act.
		$ajax->assets();

		// Assert.
		$this->assertTrue( wp_script_is( 'reusable-values-catch-up', 'enqueued' ) );
		$data = (string) wp_scripts()->get_data( 'reusable-values-admin', 'data' );
		$this->assertStringContainsString( 'reusableValuesCatchUpData', $data );
		$this->assertStringContainsString( CatchUpAjax::ACTION, $data );
	}

	/**
	 * When the person may not see the store's data, or the page's script is not queued, assets should add nothing.
	 *
	 * Method under test: {@see CatchUpAjax::assets()}
	 */
	public function test_no_script_data_without_the_permission_or_the_page(): void {
		// Arrange.
		$denied = $this->ajax( new CatchUpStep( '', 0, false ), false );
		$other  = $this->ajax( new CatchUpStep( '', 0, false ) );

		// Act.
		$other->assets();
		wp_enqueue_script( 'reusable-values-admin', 'https://example.test/admin.js', array(), '1', true );
		$denied->assets();

		// Assert.
		$this->assertFalse( wp_script_is( 'reusable-values-catch-up', 'enqueued' ) );
		$this->assertStringNotContainsString( 'reusableValuesCatchUpData', (string) wp_scripts()->get_data( 'reusable-values-admin', 'data' ) );
	}

	// endregion assets

	/**
	 * Makes a handler whose batch gives a step and whose sender records the answer.
	 *
	 * @param CatchUpStep $step    What the batch gives.
	 * @param bool        $allowed Whether the person has the store's permission.
	 */
	private function ajax( CatchUpStep $step, bool $allowed = true ): CatchUpAjax {
		return new CatchUpAjax(
			function ( string $cursor ) use ( $step ): CatchUpStep {
				$this->cursors[] = $cursor;
				return $step;
			},
			static fn(): bool => $allowed,
			function ( array $payload, int $status ): void {
				$this->sent[] = array( $status, $payload );
			}
		);
	}

	/**
	 * Sets a request with a genuine token and a cursor, as the page's script sends it.
	 *
	 * @param string $cursor The cursor.
	 */
	private function post( string $cursor ): void {
		$_POST = wp_slash(
			array(
				'nonce'  => wp_create_nonce( CatchUpAjax::NONCE ),
				'cursor' => $cursor,
			)
		);
	}
}

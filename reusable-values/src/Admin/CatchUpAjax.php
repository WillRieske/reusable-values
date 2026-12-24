<?php
/**
 * The request that runs one batch of the catch-up check.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Log;
use ReusableValues\WooCommerce\CatchUpStep;

/**
 * Answers the page script's request after a permission check, a token check and a cursor check, and hands the cursor on without choosing it.
 */
final class CatchUpAjax {

	/**
	 * The name of the request, which is the `action` value of an admin-ajax request.
	 */
	public const ACTION = 'reusable_values_catch_up';

	/**
	 * The action of the token the page's script sends.
	 */
	public const NONCE = 'reusable-values-catch-up';

	/**
	 * The longest cursor the check ever makes is far shorter than this. A longer text is not a cursor.
	 */
	private const MAX_CURSOR = 64;

	/**
	 * Runs one batch.
	 *
	 * @var \Closure(string):CatchUpStep
	 */
	private \Closure $batch;

	/**
	 * Tells whether the current person may see the store's data.
	 *
	 * @var \Closure():bool
	 */
	private \Closure $allowed;

	/**
	 * Sends the answer and ends the request.
	 *
	 * @var \Closure(array<string,mixed>,int):void
	 */
	private \Closure $send;

	/**
	 * Creates the handler.
	 *
	 * @param callable(string):CatchUpStep                $batch   Runs one batch from a cursor.
	 * @param callable():bool                             $allowed Tells whether the person has the permission for the store's data, on top of the plugin's own.
	 * @param callable(array<string,mixed>,int):void|null $send    Sends the answer, which is JSON with a status. The default is WordPress's own sender, which ends the request.
	 */
	public function __construct( callable $batch, callable $allowed, ?callable $send = null ) {
		$this->batch   = \Closure::fromCallable( $batch );
		$this->allowed = \Closure::fromCallable( $allowed );
		$this->send    = null === $send
			? static function ( array $payload, int $status ): void {
				wp_send_json( $payload, $status );
			}
			: \Closure::fromCallable( $send );
	}

	/**
	 * Hooks the request for signed-in people, and the script data for the admin page.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 20 );
	}

	/**
	 * Adds the catch-up script and its data to the plugin's page, when the person can see the store's data.
	 *
	 * The page's own script starts the check when this data is there.
	 */
	public function assets(): void {
		if ( ! wp_script_is( 'reusable-values-admin', 'enqueued' ) || ! Access::canManage() || ! ( $this->allowed )() ) {
			return;
		}
		$base    = plugins_url( 'assets/', (string) constant( 'REUSABLE_VALUES_FILE' ) );
		$version = (string) constant( 'REUSABLE_VALUES_VERSION' );
		wp_enqueue_script( 'reusable-values-catch-up', $base . 'catch-up.js', array(), $version, true );
		wp_localize_script(
			'reusable-values-admin',
			'reusableValuesCatchUpData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::ACTION,
				'nonce'   => wp_create_nonce( self::NONCE ),
				'strings' => array(
					'checking' => __( 'Checking the store for changes the history has not seen…', 'reusable-values' ),
					'failed'   => __( 'The check could not finish. Open the page again to retry.', 'reusable-values' ),
					'found'    => __( 'The check recorded changes the history had not seen.', 'reusable-values' ),
					'show'     => __( 'Show the new entries', 'reusable-values' ),
				),
			)
		);
	}

	/**
	 * Answers one request: the next cursor, how many items were recorded, and whether the batch failed.
	 */
	public function handle(): void {
		if ( ! Access::canManage() || ! ( $this->allowed )() ) {
			$this->fail( 403, __( 'You are not allowed to do this.', 'reusable-values' ) );
			return;
		}
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the check.
		if ( false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			$this->fail( 403, __( 'This page has expired. Reload it and try again.', 'reusable-values' ) );
			return;
		}
		$cursor = isset( $_POST['cursor'] ) && is_string( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just above.
		if ( strlen( $cursor ) > self::MAX_CURSOR ) {
			$cursor = '';
		}

		try {
			$step = ( $this->batch )( $cursor );
		} catch ( \Throwable $e ) {
			Log::event( 'catch_up_failed', array( 'message' => $e->getMessage() ) );
			$this->fail( 500, __( 'The check could not finish.', 'reusable-values' ) );
			return;
		}
		( $this->send )(
			array(
				'next'     => $step->next,
				'recorded' => $step->recorded,
				'failed'   => $step->failed,
			),
			200
		);
	}

	/**
	 * Sends an error.
	 *
	 * @param int    $status  The HTTP status.
	 * @param string $message What to tell the person.
	 */
	private function fail( int $status, string $message ): void {
		( $this->send )( array( 'message' => $message ), $status );
	}
}

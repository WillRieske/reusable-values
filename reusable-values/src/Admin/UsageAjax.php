<?php
/**
 * The request that lists where a value is used.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Core\Name;
use ReusableValues\Log;
use ReusableValues\Store\DbError;
use ReusableValues\Usage\UsageHit;

/**
 * Answers the edit screen's request after a permission check, a token check and a name check.
 */
final class UsageAjax {

	/**
	 * The name of the request, which is the `action` value of an admin-ajax request.
	 */
	public const ACTION = 'reusable_values_usage';

	/**
	 * The action of the token the page's script sends.
	 */
	public const NONCE = 'reusable-values-usage';

	/**
	 * Finds where a value is used.
	 *
	 * @var \Closure(string):list<UsageHit>
	 */
	private \Closure $find;

	/**
	 * Sends the answer and ends the request.
	 *
	 * @var \Closure(array<string,mixed>,int):void
	 */
	private \Closure $send;

	/**
	 * Creates the handler.
	 *
	 * @param callable(string):list<UsageHit>             $find The search. It may throw {@see DbError}.
	 * @param callable(array<string,mixed>,int):void|null $send Sends the answer, which is JSON with a status. The default is WordPress's own sender, which ends the request.
	 */
	public function __construct( callable $find, ?callable $send = null ) {
		$this->find = \Closure::fromCallable( $find );
		$this->send = null === $send
			? static function ( array $payload, int $status ): void {
				wp_send_json( $payload, $status );
			}
			: \Closure::fromCallable( $send );
	}

	/**
	 * Hooks the request for signed-in people.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Answers one request: the hits as a list, or an error with a status.
	 */
	public function handle(): void {
		if ( ! Access::canManage() ) {
			$this->fail( 403, __( 'You are not allowed to do this.', 'reusable-values' ) );
			return;
		}
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the check.
		if ( false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			$this->fail( 403, __( 'This page has expired. Reload it and try again.', 'reusable-values' ) );
			return;
		}
		$name = isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked just above, and Name::isValid() is the validation.
		if ( ! Name::isValid( $name ) ) {
			$this->fail( 400, __( 'That is not a value name.', 'reusable-values' ) );
			return;
		}

		try {
			$hits = ( $this->find )( $name );
		} catch ( DbError $e ) {
			Log::event( 'usage_failed', array( 'message' => $e->getMessage() ) );
			$this->fail( 500, __( 'The search for where this value is used failed.', 'reusable-values' ) );
			return;
		}

		$list = array();
		foreach ( $hits as $hit ) {
			$list[] = array(
				'kind'   => $hit->kind,
				'title'  => $hit->title,
				'detail' => $hit->detail,
				'url'    => $hit->url ?? ( 'value' === $hit->kind && null !== $hit->valueName ? Page::url( array( 'edit' => $hit->valueName ) ) : null ),
			);
		}
		( $this->send )( array( 'hits' => $list ), 200 );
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

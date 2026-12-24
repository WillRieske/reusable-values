<?php
/**
 * Who made a change.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Route;

/**
 * The user and the route of a change, as the history stores them.
 */
final class Actor {

	/**
	 * Creates an actor.
	 *
	 * @param int|null $userId   The user's ID, 0 for the system, or null when it is unknown.
	 * @param string   $userName The display name as text, so it survives the account's deletion.
	 * @param Route    $route    How the request arrived.
	 */
	public function __construct(
		public readonly ?int $userId,
		public readonly string $userName,
		public readonly Route $route
	) {
	}

	/**
	 * Gives the system as the actor: user 0, named "System".
	 *
	 * @param Route $route How the request arrived.
	 */
	public static function system( Route $route ): self {
		return new self( 0, 'System', $route );
	}

	/**
	 * Gives an unknown actor, for a change nobody can be named for.
	 *
	 * @param Route $route How the request arrived.
	 */
	public static function unknown( Route $route ): self {
		return new self( null, '', $route );
	}

	/**
	 * Gives the logged-in user, or the system when nobody is logged in.
	 *
	 * @param Route $route How the request arrived.
	 */
	public static function current( Route $route ): self {
		$id = get_current_user_id();
		if ( $id <= 0 ) {
			return self::system( $route );
		}
		// WordPress stores a display name entity-encoded ("Smith &amp; Sons"), so decode it to the text a person typed.
		$name = html_entity_decode( wp_get_current_user()->display_name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return new self( $id, $name, $route );
	}
}

<?php
/**
 * Who may manage values, and which requests may write on their own.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's permission and the rule for requests that may create required values.
 */
final class Access {

	/**
	 * The permission to manage values and their history.
	 */
	public const MANAGE = 'manage_reusable_values';

	/**
	 * Whether the current user may manage values.
	 */
	public static function canManage(): bool {
		return current_user_can( self::MANAGE );
	}

	/**
	 * Whether this request is an admin page opened by a manager, or a command-line request.
	 *
	 * WordPress's own is_admin() is also true for admin-ajax.php, which anyone can call, so a visitor's request never counts.
	 */
	public static function isAdminRequest(): bool {
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) {
			return true;
		}
		return is_admin() && ! wp_doing_ajax() && is_user_logged_in() && self::canManage();
	}
}

<?php
/**
 * The plugin's start-up.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Store\Db;
use ReusableValues\Store\Schema;

/**
 * Builds the plugin's objects once and registers their WordPress hooks.
 */
final class Plugin {

	/**
	 * The permission to manage values and their history.
	 */
	public const CAPABILITY = 'manage_reusable_values';

	/**
	 * Starts the plugin. Later tasks register the shortcodes and the admin page here.
	 *
	 * @param string $file The main plugin file, which WordPress needs for its activation hook.
	 */
	public static function boot( string $file ): void {
		global $wpdb;
		$schema     = new Schema( new Db( $wpdb ) );
		$change_log = new ChangeLog();
		( new RouteDetector() )->register();

		register_activation_hook(
			$file,
			static function () use ( $schema ): void {
				$schema->install();
				$role = get_role( 'administrator' );
				if ( null !== $role ) {
					$role->add_cap( self::CAPABILITY );
				}
			}
		);

		// admin-post.php and profile.php run admin_init for visitors and subscribers, and a visitor's request never writes.
		add_action(
			'admin_init',
			static function () use ( $schema ): void {
				if ( current_user_can( self::CAPABILITY ) || current_user_can( 'activate_plugins' ) ) {
					$schema->installIfNeeded();
				}
			},
			1
		);
		add_action( 'cli_init', array( $schema, 'installIfNeeded' ) );
		add_action( 'shutdown', array( $change_log, 'announce' ), 20 );
	}
}

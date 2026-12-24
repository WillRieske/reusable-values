<?php
/**
 * The plugin's start-up.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the plugin's objects once and registers their WordPress hooks.
 */
final class Plugin {

	/**
	 * Starts the plugin. Later tasks register the activation hook, the shortcodes and the admin page here.
	 *
	 * @param string $file The main plugin file, which WordPress needs for its activation hook.
	 */
	public static function boot( string $file ): void {
		unset( $file );
	}
}

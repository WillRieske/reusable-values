<?php
/**
 * Plugin Name:       Reusable Values
 * Description:       Text and numbers used in more than one place. Change them once and they change everywhere, with a permanent history.
 * Version:           0.1.1
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       reusable-values
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'REUSABLE_VALUES_FILE', __FILE__ );
define( 'REUSABLE_VALUES_VERSION', '0.1.1' );

// The plugin ships without Composer's autoloader: classes load from src/ by their namespace.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'ReusableValues\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/escape.php';

\ReusableValues\Plugin::boot( __FILE__ );

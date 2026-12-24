<?php
/**
 * Plugin Name: Register values for the tests
 * Description: A must-use plugin that registers the values a test stored in the option `reusable_values_test_registrations`, as a site plugin would.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_action(
	'reusable_values_init',
	static function (): void {
		$list = get_option( 'reusable_values_test_registrations', array() );
		if ( ! is_array( $list ) || ! function_exists( 'reusable_values_register' ) ) {
			return;
		}
		foreach ( $list as $name => $args ) {
			reusable_values_register( (string) $name, (array) $args );
		}
	}
);

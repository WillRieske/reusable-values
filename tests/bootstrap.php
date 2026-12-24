<?php
/**
 * Bootstrap for the unit and fitness suites: Composer's autoloader and two stand-ins.
 *
 * Neither suite loads WordPress, so neither can depend on it. A few plugin classes only print text through `__()`.
 * They are loaded here with a guard constant and a pass-through `__()`, so that the guard's `exit` cannot end the run
 * with status 0 and no failure.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

require dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, which the plugin's guard reads.
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Stands in for WordPress's translation function.
	 *
	 * @param string $text   The text.
	 * @param string $domain The text domain, which the stand-in ignores.
	 */
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- A stand-in for WordPress's own function, which takes a text domain.
		return $text;
	}
}

<?php
/**
 * Tests that the documents say what the plugin does and agree on its version.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reads the README, `readme.txt` and the plugin's main file as text. Loading the main file would end the run, because of its guard.
 */
final class DocsTest extends TestCase {

	/**
	 * Gives the root of the repository.
	 */
	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Gives a file's text, and fails the test when it is missing.
	 *
	 * @param string $path The path from the repository's root.
	 */
	private function read( string $path ): string {
		$this->assertFileExists( self::root() . '/' . $path, $path . ' must exist.' );
		$text = (string) file_get_contents( self::root() . '/' . $path );

		return $text;
	}

	// region README

	/**
	 * When the README is read, it should name each public function, each action and each shortcode.
	 *
	 * Rule under test: the README names every public function, action and shortcode of the plugin.
	 *
	 * @param string $pattern A regular expression that finds the name.
	 * @param string $label   What the pattern looks for.
	 */
	#[DataProvider( 'documented_names' )]
	public function test_the_readme_names_what_the_plugin_offers( string $pattern, string $label ): void {
		// Arrange.
		$readme = $this->read( 'README.md' );

		// Act.
		$found = preg_match( $pattern, $readme );

		// Assert.
		$this->assertSame( 1, $found, 'The README must name ' . $label . '.' );
	}

	/**
	 * Gives what the README must name.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function documented_names(): array {
		return array(
			'register function'   => array( '/reusable_values_register\(/', 'the function reusable_values_register()' ),
			'get function'        => array( '/reusable_values_get\(/', 'the function reusable_values_get()' ),
			'init action'         => array( '/\breusable_values_init\b/', 'the action reusable_values_init' ),
			'changed action'      => array( '/\breusable_values_changed\b/', 'the action reusable_values_changed' ),
			'value shortcode'     => array( '/\[reusable_value[\s\]]/', 'the shortcode [reusable_value]' ),
			'price shortcode'     => array( '/\[reusable_product_price[\s\]]/', 'the shortcode [reusable_product_price]' ),
			'discount shortcode'  => array( '/\[reusable_coupon_discount[\s\]]/', 'the shortcode [reusable_coupon_discount]' ),
			'fallback for absent' => array( '/function_exists\(/', 'the function_exists() check for a site that turns the plugin off' ),
		);
	}

	// endregion

	// region version

	/**
	 * When the three places that hold the version are read, they should give the same version.
	 *
	 * Rule under test: the plugin header, the version constant and the readme's stable tag name one version.
	 */
	public function test_the_version_is_the_same_in_every_place(): void {
		// Arrange.
		$readme = $this->read( 'reusable-values/readme.txt' );
		$main   = $this->read( 'reusable-values/reusable-values.php' );

		// Act.
		$tag      = preg_match( '/^Stable tag:\s*(\S+)\s*$/m', $readme, $stable );
		$header   = preg_match( '/^ \* Version:\s*(\S+)\s*$/m', $main, $head );
		$constant = preg_match( "/define\( 'REUSABLE_VALUES_VERSION', '([^']+)' \);/", $main, $defined );

		// Assert.
		$this->assertSame( 1, $tag, 'readme.txt needs a Stable tag line.' );
		$this->assertSame( 1, $header, 'The plugin file needs a Version line.' );
		$this->assertSame( 1, $constant, 'The plugin file needs the REUSABLE_VALUES_VERSION constant.' );
		$this->assertSame( $head[1], $stable[1] );
		$this->assertSame( $head[1], $defined[1] );
	}

	/**
	 * When readme.txt is read, it should start with the title line and hold the fields the plugin directory reads.
	 *
	 * Rule under test: readme.txt has the title line and the fields the plugin directory reads.
	 */
	public function test_readme_txt_has_the_fields_of_the_plugin_directory(): void {
		// Arrange.
		$readme = $this->read( 'reusable-values/readme.txt' );

		// Act & Assert.
		$this->assertMatchesRegularExpression( '/\A=== Reusable Values ===\n/', $readme );
		$this->assertMatchesRegularExpression( '/^Requires at least: 6\.8$/m', $readme );
		$this->assertMatchesRegularExpression( '/^Requires PHP: 8\.2$/m', $readme );
		$this->assertMatchesRegularExpression( '/^License: GPL-2\.0-or-later$/m', $readme );
	}

	// endregion
}

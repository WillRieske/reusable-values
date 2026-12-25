<?php
/**
 * Tests for finding shortcodes in text.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\ShortcodeText;

/**
 * Checks how the plugin's shortcode is found in page text and in stored content.
 */
final class ShortcodeTextTest extends TestCase {

	// region find

	/**
	 * When text holds one shortcode in a valid form, find should return its position and attributes.
	 *
	 * Method under test: {@see ShortcodeText::find()}
	 *
	 * @param string               $text  The text.
	 * @param array<string,string> $atts  The attributes expected.
	 * @param int                  $start The expected offset.
	 * @param int                  $size  The expected length.
	 */
	#[DataProvider( 'provide_single_matches' )]
	public function test_one_shortcode_is_found( string $text, array $atts, int $start, int $size ): void {
		// Arrange & Act.
		$actual = ShortcodeText::find( $text );

		// Assert.
		$this->assertSame(
			array(
				array(
					'offset' => $start,
					'length' => $size,
					'atts'   => $atts,
				),
			),
			$actual
		);
	}

	/**
	 * Gives texts with one shortcode.
	 *
	 * @return array<string,array{0:string,1:array<string,string>,2:int,3:int}>
	 */
	public static function provide_single_matches(): array {
		return array(
			'double quotes'             => array( '[reusable_value name="x"]', array( 'name' => 'x' ), 0, 25 ),
			'single quotes'             => array( "[reusable_value name='x']", array( 'name' => 'x' ), 0, 25 ),
			'no quotes'                 => array( '[reusable_value name=x]', array( 'name' => 'x' ), 0, 23 ),
			'extra spaces'              => array( '[reusable_value   name = "x"  ]', array( 'name' => 'x' ), 0, 31 ),
			'attributes in any order'   => array(
				'[reusable_value show="sale" name="x"]',
				array(
					'show' => 'sale',
					'name' => 'x',
				),
				0,
				37,
			),
			'attribute letter case'     => array( '[reusable_value NAME="x"]', array( 'name' => 'x' ), 0, 25 ),
			'self-closing'              => array( '[reusable_value/]', array(), 0, 17 ),
			'self-closing with name'    => array( '[reusable_value name="x"/]', array( 'name' => 'x' ), 0, 26 ),
			'no attributes'             => array( '[reusable_value]', array(), 0, 16 ),
			'no name attribute'         => array( '[reusable_value show="sale"]', array( 'show' => 'sale' ), 0, 28 ),
			'empty value'               => array( '[reusable_value name=""]', array( 'name' => '' ), 0, 24 ),
			'after text'                => array( 'Open [reusable_value name="x"] daily', array( 'name' => 'x' ), 5, 25 ),
			'a hyphen in the value'     => array( '[reusable_value name="processing-days"]', array( 'name' => 'processing-days' ), 0, 39 ),
			'the last attribute wins'   => array( '[reusable_value name="a" name="b"]', array( 'name' => 'b' ), 0, 34 ),
			'one extra opening bracket' => array( '[[reusable_value name="x"]', array( 'name' => 'x' ), 1, 25 ),
			'one extra closing bracket' => array( '[reusable_value name="x"]]', array( 'name' => 'x' ), 0, 25 ),
		);
	}

	/**
	 * When text holds something that only looks like the shortcode, find should return nothing.
	 *
	 * Method under test: {@see ShortcodeText::find()}
	 *
	 * @param string $text The text.
	 */
	#[DataProvider( 'provide_non_matches' )]
	public function test_lookalikes_are_not_found( string $text ): void {
		// Arrange & Act.
		$actual = ShortcodeText::find( $text );

		// Assert.
		$this->assertSame( array(), $actual );
	}

	/**
	 * Gives texts with no shortcode.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function provide_non_matches(): array {
		return array(
			'plural tag'           => array( '[reusable_values name="x"]' ),
			'longer tag'           => array( '[reusable_value_x]' ),
			'hyphenated tag'       => array( '[reusable_value-x name="x"]' ),
			'upper-case tag'       => array( '[Reusable_Value name="x"]' ),
			'escaped'              => array( '[[reusable_value name="x"]]' ),
			'escaped with no name' => array( '[[reusable_value]]' ),
			'not closed'           => array( '[reusable_value name="x"' ),
			'no text'              => array( '' ),
			'plain text'           => array( 'reusable_value name="x"' ),
		);
	}

	/**
	 * When text holds two shortcodes, find should return both, in order.
	 *
	 * Method under test: {@see ShortcodeText::find()}
	 */
	public function test_two_shortcodes_on_one_line_are_both_found(): void {
		// Arrange.
		$text = '[reusable_value name="a"] and [reusable_value name="b"]';

		// Act.
		$actual = ShortcodeText::find( $text );

		// Assert.
		$this->assertSame(
			array(
				array(
					'offset' => 0,
					'length' => 25,
					'atts'   => array( 'name' => 'a' ),
				),
				array(
					'offset' => 30,
					'length' => 25,
					'atts'   => array( 'name' => 'b' ),
				),
			),
			$actual
		);
	}

	/**
	 * When an escaped shortcode stands next to a real one, find should return only the real one.
	 *
	 * Method under test: {@see ShortcodeText::find()}
	 */
	public function test_an_escaped_shortcode_beside_a_real_one_is_skipped(): void {
		// Arrange.
		$text = '[[reusable_value name="a"]] [reusable_value name="b"]';

		// Act.
		$actual = ShortcodeText::find( $text );

		// Assert.
		$this->assertSame(
			array(
				array(
					'offset' => 28,
					'length' => 25,
					'atts'   => array( 'name' => 'b' ),
				),
			),
			$actual
		);
	}

	// endregion find

	// region names

	/**
	 * When a name is written with any quote the stored content may hold, names should read it as the plain name.
	 *
	 * Method under test: {@see ShortcodeText::names()}
	 *
	 * @param string $text The text holding one shortcode.
	 */
	#[DataProvider( 'provide_quoted_names' )]
	public function test_encoded_quotes_are_read( string $text ): void {
		// Arrange & Act.
		$actual = ShortcodeText::names( $text );

		// Assert.
		$this->assertSame( array( 'x' ), $actual );
	}

	/**
	 * Gives one shortcode for each way a quote can be stored.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function provide_quoted_names(): array {
		$escape = chr( 92 ) . 'u0022';
		return array(
			'plain double'            => array( '[reusable_value name="x"]' ),
			'plain single'            => array( "[reusable_value name='x']" ),
			'&quot;'                  => array( '[reusable_value name=&quot;x&quot;]' ),
			'&#34;'                   => array( '[reusable_value name=&#34;x&#34;]' ),
			'&#x22;'                  => array( '[reusable_value name=&#x22;x&#x22;]' ),
			'&#8220; and &#8221;'     => array( '[reusable_value name=&#8220;x&#8221;]' ),
			'&#8221; both ends'       => array( '[reusable_value name=&#8221;x&#8221;]' ),
			'&#8243;'                 => array( '[reusable_value name=&#8243;x&#8243;]' ),
			'curly double'            => array( "[reusable_value name=\xE2\x80\x9Cx\xE2\x80\x9D]" ),
			'curly double both right' => array( "[reusable_value name=\xE2\x80\x9Dx\xE2\x80\x9D]" ),
			'double prime'            => array( "[reusable_value name=\xE2\x80\xB3x\xE2\x80\xB3]" ),
			'&#039;'                  => array( '[reusable_value name=&#039;x&#039;]' ),
			'&#39;'                   => array( '[reusable_value name=&#39;x&#39;]' ),
			'&apos;'                  => array( '[reusable_value name=&apos;x&apos;]' ),
			'&#8216; and &#8217;'     => array( '[reusable_value name=&#8216;x&#8217;]' ),
			'curly single'            => array( "[reusable_value name=\xE2\x80\x98x\xE2\x80\x99]" ),
			'curly single both right' => array( "[reusable_value name=\xE2\x80\x99x\xE2\x80\x99]" ),
			'six-character escape'    => array( '[reusable_value name=' . $escape . 'x' . $escape . ']' ),
		);
	}

	/**
	 * When names run into each other as prefixes, names should keep them apart and list each once, in order of appearance.
	 *
	 * Method under test: {@see ShortcodeText::names()}
	 */
	public function test_names_are_unique_and_in_order(): void {
		// Arrange.
		$text = '[reusable_value name="processing-days-online"] [reusable_value name="processing-days"] '
			. '[reusable_value name="processing-days-online"] [reusable_value name="a"] [reusable_value name="processing-days"]';

		// Act.
		$actual = ShortcodeText::names( $text );

		// Assert.
		$this->assertSame( array( 'processing-days-online', 'processing-days', 'a' ), $actual );
	}

	/**
	 * When a name is all digits, names should still return it as text.
	 *
	 * Method under test: {@see ShortcodeText::names()}
	 */
	public function test_a_numeric_name_is_returned_as_text(): void {
		// Arrange & Act.
		$actual = ShortcodeText::names( '[reusable_value name="123"]' );

		// Assert.
		$this->assertSame( array( '123' ), $actual );
	}

	/**
	 * When a shortcode has no name or an empty one, or is escaped, names should leave it out.
	 *
	 * Method under test: {@see ShortcodeText::names()}
	 */
	public function test_shortcodes_without_a_usable_name_are_left_out(): void {
		// Arrange.
		$text = '[reusable_value] [reusable_value name=""] [reusable_value show="sale"] [[reusable_value name="z"]] [reusable_value name="k"]';

		// Act.
		$actual = ShortcodeText::names( $text );

		// Assert.
		$this->assertSame( array( 'k' ), $actual );
	}

	/**
	 * When the text has no shortcode, names should return an empty list.
	 *
	 * Method under test: {@see ShortcodeText::names()}
	 */
	public function test_no_text_gives_no_names(): void {
		$this->assertSame( array(), ShortcodeText::names( '' ) );
	}

	// endregion names
}

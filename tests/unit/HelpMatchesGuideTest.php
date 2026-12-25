<?php
/**
 * Tests that the page's help and the user guide stay in step.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReusableValues\Admin\Help;

/**
 * The help tab is the short version of the guide, so each section has a heading in the guide with the same title.
 */
final class HelpMatchesGuideTest extends TestCase {

	/**
	 * When the guide's second-level headings are read, they should be the help's section titles, in the same order.
	 *
	 * Method under test: {@see Help::TITLES}
	 */
	public function test_the_guide_has_a_heading_for_each_help_section(): void {
		// Arrange.
		$guide = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/user-guide.md' );
		preg_match_all( '/^## (.+?)\s*$/m', $guide, $found );

		// Act & Assert.
		$this->assertNotEmpty( Help::TITLES );
		$this->assertSame( array_values( Help::TITLES ), $found[1] );
	}

	/**
	 * When the sections are built, they should have the slugs and titles of the constant list, each with some text.
	 *
	 * Method under test: {@see Help::sections()}
	 */
	public function test_the_sections_match_the_titles(): void {
		// Arrange & Act.
		$sections = Help::sections();

		// Assert.
		$this->assertSame( array_keys( Help::TITLES ), array_keys( $sections ) );
		foreach ( $sections as $slug => $section ) {
			$this->assertSame( Help::TITLES[ $slug ], $section['title'] );
			$this->assertNotSame( '', trim( strip_tags( $section['html'] ) ) );
		}
	}

	/**
	 * When the sections are read, no section should mention old-style text widgets.
	 *
	 * Method under test: {@see Help::sections()}
	 */
	public function test_the_help_does_not_mention_old_style_text_widgets(): void {
		// Arrange & Act.
		$all = '';
		foreach ( Help::sections() as $section ) {
			$all .= ' ' . $section['html'];
		}

		// Assert.
		$this->assertStringNotContainsStringIgnoringCase( 'old-style', $all );
		$this->assertStringNotContainsStringIgnoringCase( 'legacy', $all );
	}

	/**
	 * When the help and the guide say who sees a coupon's code, they should say the same: a shortcode never shows it, and only the WooCommerce tab shows it, to people who can manage WooCommerce.
	 *
	 * Method under test: {@see Help::sections()}
	 */
	public function test_the_help_and_the_guide_agree_on_where_a_coupon_code_shows(): void {
		// Arrange.
		$guide = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/user-guide.md' ) );
		$help  = Help::sections()['woocommerce-prices-and-coupons']['html'];

		// Act & Assert.
		$this->assertStringContainsString( "A shortcode never shows a coupon's code. Only the WooCommerce tab shows it, to people who can manage WooCommerce.", $guide );
		$this->assertStringContainsString( "A shortcode never shows a coupon's code. Only this tab shows it, to people who can manage WooCommerce.", html_entity_decode( $help ) );
		$this->assertStringNotContainsString( 'code is never shown.', html_entity_decode( $help ) );
	}
}

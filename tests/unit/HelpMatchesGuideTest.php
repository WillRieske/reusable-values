<?php
/**
 * Tests that the page's help and the staff guide stay in step.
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
		$guide = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/staff-guide.md' );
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
}

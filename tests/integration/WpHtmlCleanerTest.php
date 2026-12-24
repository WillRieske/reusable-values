<?php
/**
 * Tests for the WordPress-backed HTML cleaner.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\WpHtmlCleaner;

/**
 * Checks what the cleaner keeps, what it removes, and that it tells a removal from a change of spelling.
 */
final class WpHtmlCleanerTest extends IntegrationTestCase {

	// region clean

	/**
	 * When the text holds only allowed tags, clean should keep them.
	 *
	 * Method under test: {@see WpHtmlCleaner::clean()}
	 */
	public function test_clean_keeps_the_allowed_tags(): void {
		// Arrange.
		$html = '<p>One <strong>two</strong> <b>b</b> <em>e</em> <i>i</i><br>x</p><ul><li>a</li></ul><ol><li>b</li></ol>';

		// Act & Assert.
		$this->assertSame( $html, ( new WpHtmlCleaner() )->clean( $html ) );
	}

	/**
	 * When a link has a disallowed protocol or attribute, clean should remove them and keep the allowed ones.
	 *
	 * Method under test: {@see WpHtmlCleaner::clean()}
	 */
	public function test_clean_keeps_only_allowed_link_parts(): void {
		// Arrange.
		$cleaner = new WpHtmlCleaner();

		// Act.
		$kept    = $cleaner->clean( '<a href="https://example.test/a" title="T" target="_blank" rel="noopener">x</a>' );
		$script  = $cleaner->clean( '<a href="javascript:alert(1)" onclick="x()" class="c">x</a>' );
		$mail    = $cleaner->clean( '<a href="mailto:a@example.test">m</a><a href="tel:555">t</a>' );
		$removed = $cleaner->clean( '<script>alert(1)</script><div>d</div>' );

		// Assert.
		$this->assertSame( '<a href="https://example.test/a" title="T" target="_blank" rel="noopener">x</a>', $kept );
		$this->assertStringNotContainsString( 'javascript', $script );
		$this->assertStringNotContainsString( 'onclick', $script );
		$this->assertStringNotContainsString( 'class', $script );
		$this->assertSame( '<a href="mailto:a@example.test">m</a><a href="tel:555">t</a>', $mail );
		$this->assertSame( 'alert(1)d', $removed );
	}

	/**
	 * When text is cleaned a second time, clean should change nothing, so a stored value stays storable.
	 *
	 * Method under test: {@see WpHtmlCleaner::clean()}
	 *
	 * @param string $html One sample.
	 */
	#[DataProvider( 'samples' )]
	public function test_clean_is_idempotent( string $html ): void {
		// Arrange.
		$cleaner = new WpHtmlCleaner();

		// Act.
		$once  = $cleaner->clean( $html );
		$twice = $cleaner->clean( $once );

		// Assert.
		$this->assertSame( $once, $twice );
	}

	// endregion clean

	// region removesAnything

	/**
	 * When the text holds only allowed markup, however it is spelled, removesAnything should say false.
	 *
	 * Method under test: {@see WpHtmlCleaner::removesAnything()}
	 *
	 * @param string $html The input.
	 */
	#[DataProvider( 'spellingOnly' )]
	public function test_removes_anything_ignores_changes_of_spelling( string $html ): void {
		// Arrange.
		$cleaner = new WpHtmlCleaner();

		// Act & Assert.
		$this->assertFalse( $cleaner->removesAnything( $html ) );
	}

	/**
	 * When tags, attributes, comments or text would be removed, removesAnything should say true.
	 *
	 * Method under test: {@see WpHtmlCleaner::removesAnything()}
	 *
	 * @param string $html The input.
	 */
	#[DataProvider( 'removals' )]
	public function test_removes_anything_detects_removals( string $html ): void {
		// Arrange.
		$cleaner = new WpHtmlCleaner();

		// Act & Assert.
		$this->assertTrue( $cleaner->removesAnything( $html ) );
	}

	// endregion removesAnything

	/**
	 * Gives inputs whose cleaned text differs only in spelling.
	 *
	 * @return array<string,array{string}>
	 */
	public static function spellingOnly(): array {
		return array(
			'plain text'                      => array( 'Hello' ),
			'allowed tags'                    => array( '<p>One <strong>two</strong></p>' ),
			'ampersand'                       => array( 'Tom & Jerry' ),
			'ampersand in a link'             => array( '<a href="https://example.test/?a=1&b=2">x</a>' ),
			'apostrophe in a title'           => array( '<a href="https://example.test/" title="it\'s">x</a>' ),
			'apostrophe entity'               => array( '<a href="https://example.test/" title="it&apos;s">x</a>' ),
			'single quoted attribute'         => array( "<a href='https://example.test/'>x</a>" ),
			'lone greater than'               => array( '<p>5 > 3</p>' ),
			'self-closing break'              => array( 'a<br />b' ),
			'named entity'                    => array( 'a&nbsp;b &copy;' ),
			'comment, which the filter keeps' => array( 'a<!-- note -->b' ),
			'attribute order'                 => array( '<a title="t" href="https://example.test/">x</a>' ),
		);
	}

	/**
	 * Gives inputs the cleaner would take something out of.
	 *
	 * @return array<string,array{string}>
	 */
	public static function removals(): array {
		return array(
			'script tag'        => array( '<script>alert(1)</script>' ),
			'div tag'           => array( '<div>d</div>' ),
			'class attribute'   => array( '<p class="c">x</p>' ),
			'onclick attribute' => array( '<a href="https://example.test/" onclick="x()">x</a>' ),
			'javascript link'   => array( '<a href="javascript:alert(1)">x</a>' ),
			'image'             => array( '<img src="https://example.test/a.png">' ),
			'style attribute'   => array( '<p style="color:red">x</p>' ),
			'unclosed title'    => array( 'Use the <title>' ),
			'unclosed iframe'   => array( 'Hi <iframe src="https://e.test/x">' ),
			'unclosed script'   => array( 'Hi <script>' ),
			'unclosed textarea' => array( 'Hi <textarea>' ),
		);
	}

	/**
	 * Gives samples for the idempotence check.
	 *
	 * @return array<string,array{string}>
	 */
	public static function samples(): array {
		$bases = array(
			'plain'    => 'Hello',
			'amp'      => 'Tom & Jerry &amp; Co &copy;',
			'gt'       => '<p>5 > 3 and 2 < 4</p>',
			'link'     => '<a href="https://example.test/?a=1&b=2" title="it\'s">x</a>',
			'single'   => "<a href='https://example.test/' target='_blank'>x</a>",
			'script'   => '<script>alert(1)</script>ok',
			'div'      => '<div class="c"><p>in</p></div>',
			'comment'  => 'a<!-- c -->b',
			'img'      => '<img src="x.png" onerror="y()">z',
			'js'       => '<a href="javascript:alert(1)">j</a>',
			'nested'   => '<ul><li><strong>a</strong><ul><li>b</li></ul></li></ul>',
			'br'       => 'a<br/>b<br />c<BR>d',
			'upper'    => '<P CLASS="x">Up</P>',
			'unclosed' => '<p>one<p>two<strong>three',
			'quote'    => '<p title="a&quot;b">q</p><a href="https://example.test/" title=\'a"b\'>q</a>',
			'entity'   => '&#60;b&#62; &lt;i&gt; &#x26; &bogus;',
			'mail'     => '<a href="mailto:a@example.test?subject=a b">m</a>',
			'tel'      => '<a href="tel:+1 555">t</a>',
			'nul'      => "a\x00b",
			'bracket'  => '[reusable_value name="a"] [x]',
		);
		$out   = array();
		foreach ( $bases as $name => $html ) {
			$out[ $name ]            = array( $html );
			$out[ $name . ' twice' ] = array( $html . $html );
		}
		$out['unicode'] = array( "caf\u{e9} \u{2014} \u{1F600}" );
		return $out;
	}
}

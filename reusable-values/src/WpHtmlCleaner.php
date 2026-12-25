<?php
/**
 * Cleans formatted text with WordPress's own HTML filter.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\HtmlCleaner;

/**
 * Keeps paragraphs, line breaks, bold, italic, lists and links, and removes everything else.
 */
final class WpHtmlCleaner implements HtmlCleaner {

	/**
	 * The link addresses that may stay.
	 */
	private const PROTOCOLS = array( 'http', 'https', 'mailto', 'tel' );

	/**
	 * Gives the text with every disallowed tag, attribute and link address removed.
	 *
	 * @param string $html The text.
	 */
	public function clean( string $html ): string {
		return wp_kses( $html, self::allowed(), self::PROTOCOLS );
	}

	/**
	 * Tells whether cleaning takes anything out.
	 *
	 * It compares what the two texts mean, token by token, so that a change of spelling alone does not count: `&` for
	 * `&amp;`, `'` for `&apos;`, another quote style, a lone `>` for `&gt;`, or `<br />` for `<br>`.
	 *
	 * @param string $html The text.
	 */
	public function removesAnything( string $html ): bool {
		return self::tokens( $html ) !== self::tokens( $this->clean( $html ) );
	}

	/**
	 * Gives the tags and attributes that stay.
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function allowed(): array {
		$tags = array();
		foreach ( array( 'p', 'br', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li' ) as $tag ) {
			$tags[ $tag ] = array();
		}
		$tags['a'] = array(
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		);
		return $tags;
	}

	/**
	 * Reads a text as tokens: for each tag its name, whether it closes and its decoded attributes, and for text its decoded content.
	 *
	 * Neighboring pieces of text are joined, because a lone `>` splits the text into two pieces in one spelling and not in the other.
	 *
	 * @param string $html The text.
	 * @return list<array<int|string,mixed>>
	 */
	private static function tokens( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$tokens    = array();
		while ( $processor->next_token() ) {
			$type = (string) $processor->get_token_type();
			if ( '#tag' === $type ) {
				$attributes = array();
				foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
					$attributes[ $name ] = $processor->get_attribute( $name );
				}
				ksort( $attributes );
				$tokens[] = array( '#tag', (string) $processor->get_tag(), $processor->is_tag_closer(), $attributes );
				continue;
			}
			$text = $processor->get_modifiable_text();
			$last = count( $tokens ) - 1;
			if ( '#text' === $type && $last >= 0 && '#text' === $tokens[ $last ][0] ) {
				$tokens[ $last ][1] .= $text;
				continue;
			}
			$tokens[] = array( $type, $text );
		}
		if ( $processor->paused_at_incomplete_token() ) {
			// The reader stops before a tag that never closes, such as a script or an iframe at the end. That text is lost, not kept.
			$tokens[] = array( '#incomplete' );
		}
		return $tokens;
	}
}

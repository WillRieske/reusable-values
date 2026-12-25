<?php
/**
 * Finding the plugin's shortcode in text.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Reads the plugin's shortcode out of page text and stored content, the way WordPress would, without WordPress.
 */
final class ShortcodeText {

	public const TAG = 'reusable_value';

	private const PATTERN   = '/(\[?)\[reusable_value(?![\w-])([^\]]*?)\/?\](\]?)/';
	private const ATTRIBUTE = '/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/';

	/**
	 * Quote spellings that stored content may hold in place of a double quote.
	 */
	private const DOUBLE_QUOTES = array( '&quot;', '&#34;', '&#x22;', '&#8220;', '&#8221;', '&#8243;', "\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\xB3" );

	/**
	 * Quote spellings that stored content may hold in place of a single quote.
	 */
	private const SINGLE_QUOTES = array( '&#039;', '&#39;', '&apos;', '&#8216;', '&#8217;', "\xE2\x80\x98", "\xE2\x80\x99" );

	/**
	 * Every use of the shortcode in the text, in order. Escaped ones, written with a second pair of brackets, are skipped.
	 *
	 * @param string $text The text to search.
	 * @return list<array{offset:int,length:int,atts:array<string,string>}> Where each one is, and its attributes with lower-case names.
	 */
	public static function find( string $text ): array {
		preg_match_all( self::PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$found = array();
		foreach ( $matches as $match ) {
			$open   = '' !== $match[1][0];
			$close  = '' !== $match[3][0];
			$offset = $match[0][1];
			$length = strlen( $match[0][0] );
			if ( $open && $close ) {
				continue;
			}
			if ( $open ) {
				++$offset;
				--$length;
			}
			if ( $close ) {
				--$length;
			}
			$found[] = array(
				'offset' => $offset,
				'length' => $length,
				'atts'   => self::attributes( $match[2][0] ),
			);
		}
		return $found;
	}

	/**
	 * The names the text uses, each once, in order of first use.
	 *
	 * Reads stored content too, where quotes may be encoded or curly.
	 *
	 * @param string $text The text to search.
	 * @return list<string>
	 */
	public static function names( string $text ): array {
		$plain = str_replace(
			self::SINGLE_QUOTES,
			"'",
			str_replace( array( ...self::DOUBLE_QUOTES, chr( 92 ) . 'u0022' ), '"', $text )
		);
		$names = array();
		foreach ( self::find( $plain ) as $shortcode ) {
			$name = $shortcode['atts']['name'] ?? '';
			if ( '' !== $name ) {
				$names[ $name ] = true;
			}
		}
		return array_map( 'strval', array_keys( $names ) );
	}

	/**
	 * Reads the attributes inside a shortcode's brackets.
	 *
	 * @param string $text The text after the tag.
	 * @return array<string,string> Lower-case name => value.
	 */
	private static function attributes( string $text ): array {
		preg_match_all( self::ATTRIBUTE, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$atts = array();
		foreach ( $matches as $match ) {
			$atts[ strtolower( $match[1] ) ] = $match[2] ?? $match[3] ?? $match[4] ?? '';
		}
		return $atts;
	}
}

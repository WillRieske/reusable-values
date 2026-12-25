<?php
/**
 * Turns a stored value into safe HTML.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Shortcode;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\HtmlCleaner;
use ReusableValues\Core\RangeBelow;
use ReusableValues\Core\ShortcodeText;
use ReusableValues\Core\Type;
use ReusableValues\Registry\ReadValue;
use ReusableValues\Registry\Reader;

/**
 * Escapes each type for its place in a page, applies `range_below` and `link`, and shows included values.
 */
final class ValueRenderer {

	/**
	 * The names being rendered now, outermost first. A repeat means the stored data holds a loop.
	 *
	 * @var list<string>
	 */
	private array $stack = array();

	/**
	 * Creates the renderer.
	 *
	 * @param Reader      $reader  Gives the stored text.
	 * @param HtmlCleaner $cleaner Cleans formatted text again before it is shown.
	 */
	public function __construct(
		private readonly Reader $reader,
		private readonly HtmlCleaner $cleaner
	) {
	}

	/**
	 * Gives the HTML for one use of the shortcode.
	 *
	 * @param string                  $name The value's name.
	 * @param array<int|string,mixed> $atts The shortcode's attributes: `link`, `text` and `range_below`.
	 * @return string Safe HTML. A problem gives nothing to visitors and a warning to managers.
	 */
	public function render( string $name, array $atts ): string {
		if ( '' === $name ) {
			return Warning::html( __( 'The shortcode needs a name, such as name="processing-days".', 'reusable-values' ) );
		}
		if ( in_array( $name, $this->stack, true ) ) {
			/* translators: %s: the name of a value. */
			return Warning::html( sprintf( __( 'The value "%s" includes itself, so it is not shown again here.', 'reusable-values' ), $name ) );
		}
		$value = $this->reader->stored( $name );
		if ( null === $value ) {
			/* translators: %s: the name of a value. */
			return Warning::html( sprintf( __( 'There is no value named "%s".', 'reusable-values' ), $name ) );
		}
		$this->stack[] = $name;
		try {
			return $this->show( $value, $atts );
		} finally {
			array_pop( $this->stack );
		}
	}

	/**
	 * Gives the text people see in tables and the history, such as `8–10` for a range.
	 *
	 * Callers escape the result with `reusable_values_escape_text()`.
	 *
	 * @param Type   $type   The value's type.
	 * @param string $stored The stored text.
	 */
	public static function plain( Type $type, string $stored ): string {
		if ( Type::NumberRange === $type ) {
			return self::rangeText( $stored );
		}
		if ( Type::FormattedText !== $type ) {
			return $stored;
		}
		$text = (string) preg_replace( '#<br\s*/?>|</p>|</li>#i', ' ', $stored );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Encodes square brackets as `&#x5B;` and `&#x5D;`, which core's `do_shortcode()` does not turn back into brackets, so no shortcode can run even if a page builder processes the output again and again.
	 *
	 * @param string $html Safe HTML.
	 */
	public static function withoutBrackets( string $html ): string {
		return str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), $html );
	}

	/**
	 * Gives the output for a value that was found.
	 *
	 * @param ReadValue               $value The value.
	 * @param array<int|string,mixed> $atts  The shortcode's attributes.
	 */
	private function show( ReadValue $value, array $atts ): string {
		$warning = '';
		$html    = null;
		if ( array_key_exists( 'range_below', $atts ) ) {
			$html = $this->rangeBelow( $value, (string) $atts['range_below'] );
			if ( null === $html ) {
				$warning = Warning::html( __( 'range_below needs a whole number value and a number of 1 or more that keeps the range at or above 1 and above the value\'s minimum. The plain value is shown instead.', 'reusable-values' ) );
			}
		}
		if ( null === $html ) {
			$html = match ( $value->type ) {
				Type::FormattedText => $this->formatted( $value->stored ),
				Type::Email         => $this->address( $value->stored, 'mailto:' . $value->stored, $atts ),
				Type::WebLink       => $this->address( $value->stored, $value->stored, $atts ),
				default             => self::withoutBrackets( reusable_values_escape_text( self::plain( $value->type, $value->stored ) ) ),
			};
		}

		return $html . $warning;
	}

	/**
	 * Gives the range that ends at the value, or null when it cannot be made.
	 *
	 * @param ReadValue $value The value.
	 * @param string    $below The text of the range_below attribute.
	 */
	private function rangeBelow( ReadValue $value, string $below ): ?string {
		if ( Type::WholeNumber !== $value->type ) {
			return null;
		}
		$range = RangeBelow::from( (int) $value->stored, $value->limits->min, $below );

		return null === $range ? null : esc_html( $range[0] . '–' . $range[1] );
	}

	/**
	 * Gives an email address or web link, as a link when the shortcode asks for one.
	 *
	 * @param string                  $shown The stored text, shown when `text` is empty.
	 * @param string                  $href  What the link points to.
	 * @param array<int|string,mixed> $atts  The shortcode's attributes.
	 */
	private function address( string $shown, string $href, array $atts ): string {
		// The text attribute is written in the page, where an entity stands for its character; the stored text is shown as typed.
		$safe = isset( $atts['text'] ) && is_string( $atts['text'] ) && '' !== $atts['text']
			? self::withoutBrackets( reusable_values_escape_text( html_entity_decode( $atts['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) )
			: self::withoutBrackets( reusable_values_escape_text( $shown ) );
		$link = isset( $atts['link'] ) && is_string( $atts['link'] ) && 'yes' === strtolower( $atts['link'] );
		$url  = $link ? esc_url( $href ) : '';
		if ( '' === $url ) {
			return $link ? $safe : self::withoutBrackets( reusable_values_escape_text( $shown ) );
		}

		return '<a href="' . self::withoutBrackets( $url ) . '">' . $safe . '</a>';
	}

	/**
	 * Gives formatted text with its included values shown and every other bracket encoded.
	 *
	 * @param string $stored The stored text.
	 */
	private function formatted( string $stored ): string {
		$html = wpautop( $this->cleaner->clean( $stored ) );
		if ( 1 === substr_count( $html, '<p>' ) && 1 === preg_match( '#^<p>(.*)</p>\s*$#s', $html, $match ) ) {
			$html = $match[1];
		}
		$out = '';
		foreach ( wp_html_split( $html ) as $piece ) {
			$out .= str_starts_with( $piece, '<' ) ? $piece : $this->withIncluded( $piece );
		}

		return self::withoutBrackets( $out );
	}

	/**
	 * Replaces each use of this plugin's shortcode in a piece of text with the value it shows.
	 *
	 * @param string $text Text outside any tag.
	 */
	private function withIncluded( string $text ): string {
		$found = ShortcodeText::find( $text );
		for ( $index = count( $found ) - 1; $index >= 0; --$index ) {
			$use  = $found[ $index ];
			$text = substr_replace( $text, $this->render( $use['atts']['name'] ?? '', $use['atts'] ), $use['offset'], $use['length'] );
		}

		return $text;
	}

	/**
	 * Gives a stored range such as `[8,10]` as `8–10`, or `10` when both ends are equal.
	 *
	 * @param string $stored The stored text.
	 */
	private static function rangeText( string $stored ): string {
		$ends = json_decode( $stored, true );
		if ( ! is_array( $ends ) || 2 !== count( $ends ) || ! isset( $ends[0], $ends[1] ) || ! is_int( $ends[0] ) || ! is_int( $ends[1] ) ) {
			return '';
		}

		return $ends[0] === $ends[1] ? (string) $ends[0] : $ends[0] . '–' . $ends[1];
	}
}

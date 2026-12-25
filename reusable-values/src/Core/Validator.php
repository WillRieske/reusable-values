<?php
/**
 * The rules for what a person may type as a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Checks typed input against a type and its limits. assets/validation.js repeats these rules.
 */
final class Validator {

	// The scheme may be in any letter case, because a phone keyboard capitalizes the start of a field. The stored text is never changed.
	private const WHOLE_NUMBER = '/^(0|-?[1-9][0-9]{0,14})$/D';
	private const STORED_RANGE = '/^\[(-?(?:0|[1-9][0-9]{0,14})),(-?(?:0|[1-9][0-9]{0,14}))\]$/D';
	private const EMAIL        = '/^[A-Za-z0-9.!#$%&\'*+\/=?^_\x60{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/D';
	private const WEB_LINK     = '/^https?:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?(?:[\/?#][A-Za-z0-9\-~+_.?#=!&;,\/:%@$|*\'()]*)?$/Di';

	/**
	 * Removes disallowed HTML from formatted text.
	 *
	 * @var HtmlCleaner
	 */
	private HtmlCleaner $cleaner;

	/**
	 * Builds a validator.
	 *
	 * @param HtmlCleaner $cleaner Removes disallowed HTML from formatted text.
	 */
	public function __construct( HtmlCleaner $cleaner ) {
		$this->cleaner = $cleaner;
	}

	/**
	 * Checks what a person typed.
	 *
	 * @param Type                     $type   The value's type.
	 * @param Limits                   $limits The value's limits.
	 * @param string|array<int,string> $input  What was typed. A range is two texts.
	 * @throws \InvalidArgumentException When a range gets one text, or another type gets two.
	 */
	public function check( Type $type, Limits $limits, string|array $input ): Validation {
		if ( ( Type::NumberRange === $type ) !== is_array( $input ) ) {
			throw new \InvalidArgumentException( 'A range takes two texts, and every other type takes one.' );
		}
		if ( is_array( $input ) && ( 2 !== count( $input ) || ! array_is_list( $input ) ) ) {
			throw new \InvalidArgumentException( 'A range takes exactly two texts.' );
		}

		$parts = array_map( self::trim( ... ), (array) $input );
		foreach ( $parts as $part ) {
			if ( ! mb_check_encoding( $part, 'UTF-8' ) ) {
				return Validation::refused( 'not_text' );
			}
			if ( '' === $part ) {
				return Validation::refused( 'blank' );
			}
		}

		return match ( $type ) {
			Type::WholeNumber   => $this->number( $parts[0], $limits ),
			Type::NumberRange   => $this->range( $parts[0], $parts[1] ?? '', $limits ),
			Type::ShortText     => $this->shortText( $parts[0], $limits ),
			Type::FormattedText => $this->formattedText( $parts[0], $limits ),
			Type::Email         => $this->matching( $parts[0], self::EMAIL, 254, 'email' ),
			Type::WebLink       => $this->webLink( $parts[0] ),
		};
	}

	/**
	 * Whether text read from storage is exactly what check() would store.
	 *
	 * @param Type   $type   The value's type.
	 * @param Limits $limits The value's limits.
	 * @param string $stored The stored text.
	 */
	public function isStorable( Type $type, Limits $limits, string $stored ): bool {
		if ( Type::NumberRange === $type ) {
			if ( 1 !== preg_match( self::STORED_RANGE, $stored, $found ) ) {
				return false;
			}
			$input = array( $found[1], $found[2] );
		} else {
			$input = $stored;
		}
		$result = $this->check( $type, $limits, $input );
		return $result->isValid() && $result->value === $stored;
	}

	/**
	 * Turns a PHP value into what a person would type.
	 *
	 * @param Type  $type  The value's type.
	 * @param mixed $value An integer, a list of two integers, or a string, to suit the type.
	 * @return string|array{0:string,1:string}
	 * @throws \InvalidArgumentException When the PHP type does not suit.
	 */
	public function fromNative( Type $type, mixed $value ): string|array {
		if ( Type::WholeNumber === $type && is_int( $value ) ) {
			return (string) $value;
		}
		if ( Type::NumberRange === $type && is_array( $value ) && array_is_list( $value ) && 2 === count( $value ) && is_int( $value[0] ) && is_int( $value[1] ) ) {
			return array( (string) $value[0], (string) $value[1] );
		}
		if ( ! $type->isNumeric() && is_string( $value ) ) {
			return $value;
		}
		throw new \InvalidArgumentException( 'The PHP value does not suit the type ' . $type->value . '.' );
	}

	/**
	 * Turns stored text into a PHP value.
	 *
	 * @param Type   $type   The value's type.
	 * @param string $stored The stored text.
	 * @return int|string|array{0:int,1:int}
	 * @throws \InvalidArgumentException When the stored number or range is damaged.
	 */
	public function toNative( Type $type, string $stored ): int|string|array {
		if ( Type::WholeNumber === $type ) {
			if ( 1 !== preg_match( self::WHOLE_NUMBER, $stored ) ) {
				throw new \InvalidArgumentException( 'The stored text is not a whole number.' );
			}
			return (int) $stored;
		}
		if ( Type::NumberRange === $type ) {
			if ( 1 !== preg_match( self::STORED_RANGE, $stored, $found ) ) {
				throw new \InvalidArgumentException( 'The stored text is not a range.' );
			}
			return array( (int) $found[1], (int) $found[2] );
		}
		return $stored;
	}

	/**
	 * Trims space, tab, carriage return, line feed and the no-break space from both ends. It works on invalid UTF-8.
	 *
	 * Public so that labels and descriptions are trimmed by the same rule as values.
	 *
	 * @param string $text What was typed.
	 */
	public static function trim( string $text ): string {
		return (string) preg_replace( '/^(?:[ \t\r\n]|\xc2\xa0)+|(?:[ \t\r\n]|\xc2\xa0)+$/D', '', $text );
	}

	/**
	 * Checks one whole number against the limits.
	 *
	 * @param string $text   The trimmed text.
	 * @param Limits $limits The limits.
	 */
	private function number( string $text, Limits $limits ): Validation {
		$number = $this->integer( $text, $limits );
		return $number instanceof Validation ? $number : Validation::accepted( (string) $number );
	}

	/**
	 * Checks a range: each side as a whole number, then the order.
	 *
	 * @param string $first  The trimmed first text.
	 * @param string $second The trimmed second text.
	 * @param Limits $limits The limits.
	 */
	private function range( string $first, string $second, Limits $limits ): Validation {
		$low = $this->integer( $first, $limits );
		if ( $low instanceof Validation ) {
			return $low;
		}
		$high = $this->integer( $second, $limits );
		if ( $high instanceof Validation ) {
			return $high;
		}
		return $low > $high ? Validation::refused( 'range_order' ) : Validation::accepted( '[' . $low . ',' . $high . ']' );
	}

	/**
	 * Reads a whole number and holds it to the limits.
	 *
	 * @param string $text   The trimmed text.
	 * @param Limits $limits The limits.
	 * @return int|Validation The number, or the refusal.
	 */
	private function integer( string $text, Limits $limits ): int|Validation {
		if ( 1 === preg_match( self::WHOLE_NUMBER, $text ) ) {
			$number = (int) $text;
			if ( ( null === $limits->min || $number >= $limits->min ) && ( null === $limits->max || $number <= $limits->max ) ) {
				return $number;
			}
		}
		$params = array();
		if ( null !== $limits->min ) {
			$params['min'] = $limits->min;
		}
		if ( null !== $limits->max ) {
			$params['max'] = $limits->max;
		}
		$code = match ( true ) {
			null !== $limits->min && null !== $limits->max => 'number_between',
			null !== $limits->min                          => 'number_min',
			null !== $limits->max                          => 'number_max',
			default                                        => 'number_any',
		};
		return Validation::refused( $code, $params );
	}

	/**
	 * Checks short text: one line, and not too long.
	 *
	 * @param string $text   The trimmed text.
	 * @param Limits $limits The limits.
	 */
	private function shortText( string $text, Limits $limits ): Validation {
		if ( 1 === preg_match( '/[\x00-\x1f\x7f\x{2028}\x{2029}]/u', $text ) ) {
			return Validation::refused( 'one_line' );
		}
		return $this->lengthChecked( $text, $limits->maxLength ?? 200 );
	}

	/**
	 * Checks formatted text: some visible text, nothing removed by cleaning, and not too long once cleaned.
	 *
	 * @param string $text   The trimmed text.
	 * @param Limits $limits The limits.
	 */
	private function formattedText( string $text, Limits $limits ): Validation {
		if ( '' === self::trim( html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8' ) ) ) {
			return Validation::refused( 'blank' );
		}
		$cleaned = self::trim( $this->cleaner->clean( $text ) );
		if ( $this->cleaner->removesAnything( $text ) ) {
			return Validation::refused( 'html_removed', array(), $cleaned );
		}
		return $this->lengthChecked( $cleaned, $limits->maxLength ?? 10000 );
	}

	/**
	 * Holds text to a length counted in Unicode code points.
	 *
	 * @param string $text   The text to store.
	 * @param int    $length The most code points allowed.
	 */
	private function lengthChecked( string $text, int $length ): Validation {
		if ( mb_strlen( $text, 'UTF-8' ) > $length ) {
			return Validation::refused( 'too_long', array( 'max_length' => $length ) );
		}
		return Validation::accepted( $text );
	}

	/**
	 * Checks text against a pattern and a length, both of which are in single-byte characters because the pattern allows no others.
	 *
	 * @param string $text    The trimmed text.
	 * @param string $pattern The pattern it must match.
	 * @param int    $longest The most characters allowed.
	 * @param string $error   The code to refuse with.
	 */
	private function matching( string $text, string $pattern, int $longest, string $error ): Validation {
		if ( 1 !== preg_match( $pattern, $text ) || strlen( $text ) > $longest ) {
			return Validation::refused( $error );
		}
		return Validation::accepted( $text );
	}

	/**
	 * Checks a web link: the pattern, then what esc_url() would change. It removes %0a and %0d and rewrites ;// to ://.
	 *
	 * @param string $text The trimmed text.
	 */
	private function webLink( string $text ): Validation {
		if ( 1 === preg_match( '/%0[ad]/i', $text ) || str_contains( $text, ';//' ) ) {
			return Validation::refused( 'web_link' );
		}
		return $this->matching( $text, self::WEB_LINK, 2000, 'web_link' );
	}
}

<?php
/**
 * The limits of a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * The smallest and largest number, or the longest text, that a value may hold.
 */
final class Limits {

	private const LARGEST = 999999999999999;
	private const NUMBER  = '/\A(?:0|-?[1-9][0-9]{0,14})\z/D';

	/**
	 * The lowest number allowed, or null for no minimum.
	 *
	 * @var int|null
	 */
	public readonly ?int $min;

	/**
	 * The highest number allowed, or null for no maximum.
	 *
	 * @var int|null
	 */
	public readonly ?int $max;

	/**
	 * The most characters allowed, or null for a type that has no length limit.
	 *
	 * @var int|null
	 */
	public readonly ?int $maxLength;

	/**
	 * Builds checked limits. Use {@see self::fromArray()}.
	 *
	 * @param int|null $min       The lowest number.
	 * @param int|null $max       The highest number.
	 * @param int|null $maxLength The most characters.
	 */
	private function __construct( ?int $min, ?int $max, ?int $maxLength ) {
		$this->min       = $min;
		$this->max       = $max;
		$this->maxLength = $maxLength;
	}

	/**
	 * Checks limits for a type. A missing `max_length` gets the type's default.
	 *
	 * @param Type                $type   The value's type.
	 * @param array<string,mixed> $limits Keys `min`, `max` or `max_length`.
	 * @throws InvalidLimits When a key or value cannot be used.
	 */
	public static function fromArray( Type $type, array $limits ): self {
		$allowed = $type->isNumeric() ? array( 'min', 'max' ) : ( $type->isText() ? array( 'max_length' ) : array() );
		foreach ( array_keys( $limits ) as $key ) {
			if ( ! in_array( (string) $key, $allowed, true ) ) {
				throw new InvalidLimits( 'limits_invalid', (string) $key );
			}
		}

		$min = array_key_exists( 'min', $limits ) ? self::number( $limits['min'], 'min' ) : null;
		$max = array_key_exists( 'max', $limits ) ? self::number( $limits['max'], 'max' ) : null;
		if ( null !== $min && null !== $max && $min > $max ) {
			throw new InvalidLimits( 'limits_order', 'min' );
		}

		$length = null;
		if ( $type->isText() ) {
			$largest = Type::ShortText === $type ? 1000 : 100000;
			$length  = array_key_exists( 'max_length', $limits )
				? self::number( $limits['max_length'], 'max_length' )
				: ( Type::ShortText === $type ? 200 : 10000 );
			if ( $length < 1 || $length > $largest ) {
				throw new InvalidLimits( 'limits_invalid', 'max_length' );
			}
		}

		return new self( $min, $max, $length );
	}

	/**
	 * Builds limits from what was typed in the form's limits inputs.
	 *
	 * Each input is trimmed with {@see Validator::trim()}, the rule that the browser's script repeats, and an input left blank means no limit. An input that
	 * the type has no use for is ignored.
	 *
	 * @param Type                 $type  The value's type.
	 * @param array<string,string> $typed What is typed, by `min`, `max` and `max_length`. A missing key counts as blank.
	 * @throws InvalidLimits When a typed limit cannot be used.
	 */
	public static function fromTyped( Type $type, array $typed ): self {
		$given = array();
		foreach ( $type->isNumeric() ? array( 'min', 'max' ) : ( $type->isText() ? array( 'max_length' ) : array() ) as $key ) {
			$text = Validator::trim( $typed[ $key ] ?? '' );
			if ( '' !== $text ) {
				$given[ $key ] = $text;
			}
		}

		return self::fromArray( $type, $given );
	}

	/**
	 * Reads limits from stored text. Null when the text is damaged, including the text `[]`.
	 *
	 * @param Type   $type The value's type.
	 * @param string $json The stored text.
	 */
	public static function fromJson( Type $type, string $json ): ?self {
		$decoded = json_decode( $json, false );
		if ( ! $decoded instanceof \stdClass ) {
			return null;
		}
		try {
			return self::fromArray( $type, (array) $decoded );
		} catch ( InvalidLimits ) {
			return null;
		}
	}

	/**
	 * Writes the limits as stored text: `{"min":0,"max":100}`, `{"max_length":200}` or exactly `{}`.
	 */
	public function toJson(): string {
		$parts = array();
		if ( null !== $this->min ) {
			$parts['min'] = $this->min;
		}
		if ( null !== $this->max ) {
			$parts['max'] = $this->max;
		}
		if ( null !== $this->maxLength ) {
			$parts['max_length'] = $this->maxLength;
		}
		return (string) json_encode( (object) $parts );
	}

	/**
	 * Whether both texts mean the same limits, whatever their form.
	 *
	 * @param string $a One stored text.
	 * @param string $b Another stored text.
	 */
	public static function sameMeaning( string $a, string $b ): bool {
		$left  = json_decode( $a, false );
		$right = json_decode( $b, false );
		if ( ! $left instanceof \stdClass || ! $right instanceof \stdClass ) {
			return $a === $b;
		}
		return self::normalized( $left ) === self::normalized( $right );
	}

	/**
	 * Turns canonical number text into integers and sorts the keys, so that equal meanings compare equal.
	 *
	 * @param \stdClass $limits The decoded limits.
	 * @return array<string,mixed>
	 */
	private static function normalized( \stdClass $limits ): array {
		$values = array();
		foreach ( (array) $limits as $key => $value ) {
			$values[ (string) $key ] = ( is_string( $value ) && 1 === preg_match( self::NUMBER, $value ) ) ? (int) $value : $value;
		}
		ksort( $values );
		return $values;
	}

	/**
	 * Reads an integer limit: an integer, or its canonical text, with at most 15 digits.
	 *
	 * @param mixed  $value The given value.
	 * @param string $field The limit's name, for the error.
	 * @throws InvalidLimits When the value is not usable.
	 */
	private static function number( mixed $value, string $field ): int {
		if ( is_string( $value ) && 1 === preg_match( self::NUMBER, $value ) ) {
			return (int) $value;
		}
		if ( is_int( $value ) && abs( $value ) <= self::LARGEST ) {
			return $value;
		}
		throw new InvalidLimits( 'limits_invalid', $field );
	}
}

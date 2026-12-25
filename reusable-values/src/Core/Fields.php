<?php
/**
 * The fields of a value, and the rule for finding which ones changed.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * A value's five fields, and the difference between two states.
 */
final class Fields {

	/**
	 * The five fields in write order. The value comes last, so replaying the history up to a value entry gives the whole state.
	 */
	public const ALL = array( 'type', 'limits', 'label', 'description', 'value' );

	/**
	 * The fields whose text differs between two states.
	 *
	 * Null and a missing key both mean none, and none differs from an empty string. Limits are compared by meaning.
	 *
	 * @param array<string,?string> $earlier The earlier state.
	 * @param array<string,?string> $later The later state.
	 * @return array<string,array{0:?string,1:?string}> Old and new text for each changed key. The keys in {@see self::ALL} come first, in write order. Other keys follow: first those of $later, in $later order, then those only in $earlier, in $earlier order.
	 */
	public static function changed( array $earlier, array $later ): array {
		$keys = array_unique( array( ...self::ALL, ...array_keys( $later ), ...array_keys( $earlier ) ) );
		$out  = array();
		foreach ( $keys as $key ) {
			$before = $earlier[ $key ] ?? null;
			$after  = $later[ $key ] ?? null;
			if ( ! self::same( $key, $before, $after ) ) {
				$out[ $key ] = array( $before, $after );
			}
		}
		return $out;
	}

	/**
	 * Whether two states of one field are the same.
	 *
	 * @param string  $key    The field.
	 * @param ?string $before The earlier text.
	 * @param ?string $after  The later text.
	 */
	private static function same( string $key, ?string $before, ?string $after ): bool {
		if ( 'limits' === $key && null !== $before && null !== $after ) {
			return Limits::sameMeaning( $before, $after );
		}
		return $before === $after;
	}
}

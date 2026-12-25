<?php
/**
 * The check for values that contain each other in a ring.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Finds loops in which values include one another.
 */
final class Inclusion {

	/**
	 * The loop that passes through the start, if there is one.
	 *
	 * @param array<string,list<string>> $includes Name => names it contains. Names without a row contain nothing.
	 * @param string                     $start    The name to start from.
	 * @return list<string>|null The loop, such as [a, b, a], or null when none passes through the start.
	 */
	public static function loopThrough( array $includes, string $start ): ?array {
		$visited = array();
		$parents = array();
		$stack   = array( $start );
		while ( array() !== $stack ) {
			$current = array_pop( $stack );
			foreach ( $includes[ $current ] ?? array() as $next ) {
				if ( $next === $start ) {
					return self::pathTo( $parents, $current, $start );
				}
				if ( isset( $visited[ $next ] ) ) {
					continue;
				}
				$visited[ $next ] = true;
				$parents[ $next ] = $current;
				$stack[]          = $next;
			}
		}
		return null;
	}

	/**
	 * Builds the loop from the start to the name that leads back to it, and back to the start.
	 *
	 * @param array<string,string> $parents Each reached name => the name it was reached from.
	 * @param string               $last    The name that includes the start.
	 * @param string               $start   The start.
	 * @return list<string>
	 */
	private static function pathTo( array $parents, string $last, string $start ): array {
		$tail = array();
		for ( $name = $last; $name !== $start; $name = $parents[ $name ] ) {
			$tail[] = $name;
		}
		return array( $start, ...array_reverse( $tail ), $start );
	}
}

<?php
/**
 * Tests for the inclusion loop check.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use ReusableValues\Core\Inclusion;

/**
 * Checks that loops of values that contain each other are found, and that nothing else is reported.
 */
final class InclusionTest extends TestCase {

	// region loopThrough

	/**
	 * When a value contains itself, loopThrough should return the loop from it back to it.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_a_value_that_contains_itself_is_a_loop(): void {
		// Arrange & Act.
		$actual = Inclusion::loopThrough( array( 'a' => array( 'a' ) ), 'a' );

		// Assert.
		$this->assertSame( array( 'a', 'a' ), $actual );
	}

	/**
	 * When three values contain each other in a ring, loopThrough should return the ring, starting and ending at the start.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_a_chain_of_three_is_a_loop(): void {
		// Arrange.
		$includes = array(
			'a' => array( 'b' ),
			'b' => array( 'c' ),
			'c' => array( 'a' ),
		);

		// Act.
		$actual = Inclusion::loopThrough( $includes, 'a' );

		// Assert.
		$this->assertSame( array( 'a', 'b', 'c', 'a' ), $actual );
	}

	/**
	 * When two values reach a third by different paths, loopThrough should return null, because that is no loop.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_a_diamond_is_not_a_loop(): void {
		// Arrange.
		$includes = array(
			'a' => array( 'b', 'c' ),
			'b' => array( 'd' ),
			'c' => array( 'd' ),
			'd' => array(),
		);

		// Act.
		$actual = Inclusion::loopThrough( $includes, 'a' );

		// Assert.
		$this->assertNull( $actual );
	}

	/**
	 * When a loop exists that does not pass through the start, loopThrough should return null.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_a_loop_elsewhere_is_not_reported(): void {
		// Arrange.
		$includes = array(
			'a' => array( 'b' ),
			'b' => array( 'c' ),
			'c' => array( 'b' ),
		);

		// Act.
		$actual = Inclusion::loopThrough( $includes, 'a' );

		// Assert.
		$this->assertNull( $actual );
	}

	/**
	 * When a value names others that do not exist, loopThrough should ignore them.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_names_that_do_not_exist_are_ignored(): void {
		// Arrange.
		$includes = array( 'a' => array( 'missing', 'b' ) );

		// Act.
		$actual = Inclusion::loopThrough( $includes, 'a' );

		// Assert.
		$this->assertNull( $actual );
	}

	/**
	 * When the start itself is not in the map, loopThrough should return null.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_an_unknown_start_is_not_a_loop(): void {
		$this->assertNull( Inclusion::loopThrough( array( 'a' => array( 'a' ) ), 'z' ) );
	}

	/**
	 * When a loop is reached through a side branch, loopThrough should return only the path of the loop.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_a_dead_end_branch_is_not_part_of_the_loop(): void {
		// Arrange.
		$includes = array(
			'a' => array( 'x', 'b' ),
			'x' => array( 'y' ),
			'b' => array( 'a' ),
		);

		// Act.
		$actual = Inclusion::loopThrough( $includes, 'a' );

		// Assert.
		$this->assertSame( array( 'a', 'b', 'a' ), $actual );
	}

	/**
	 * When random graphs are checked, loopThrough should agree with a plain reachability check, and every loop it returns should follow real edges.
	 *
	 * Method under test: {@see Inclusion::loopThrough()}
	 */
	public function test_it_agrees_with_reachability_on_random_graphs(): void {
		// Arrange.
		mt_srand( 20261224 );
		$loops = 0;

		// Act & Assert.
		for ( $round = 0; $round < 300; $round++ ) {
			$size  = mt_rand( 1, 12 );
			$names = array();
			for ( $i = 0; $i < $size; $i++ ) {
				$names[] = 'n' . $i;
			}
			$includes = array();
			foreach ( $names as $name ) {
				if ( 0 === mt_rand( 0, 5 ) ) {
					continue; // Some names have no row at all.
				}
				$includes[ $name ] = array();
				$count             = mt_rand( 0, 3 );
				for ( $k = 0; $k < $count; $k++ ) {
					// Aim one name past the end now and then, for a name that does not exist.
					$includes[ $name ][] = 'n' . mt_rand( 0, $size );
				}
			}
			foreach ( $names as $start ) {
				$loop = Inclusion::loopThrough( $includes, $start );
				$this->assertSame( self::reaches( $includes, $start ), null !== $loop, "Round $round, start $start." );
				if ( null === $loop ) {
					continue;
				}
				++$loops;
				$this->assertSame( $start, $loop[0] );
				$this->assertSame( $start, $loop[ count( $loop ) - 1 ] );
				$steps = count( $loop ) - 1;
				for ( $i = 0; $i < $steps; $i++ ) {
					$this->assertContains( $loop[ $i + 1 ], $includes[ $loop[ $i ] ] ?? array() );
				}
			}
		}
		$this->assertGreaterThan( 50, $loops, 'Too few loops were found to prove anything.' );
	}

	/**
	 * Tells whether a name can reach itself by at least one step, by a plain search.
	 *
	 * @param array<string,list<string>> $includes The graph.
	 * @param string                     $start    The name to start from.
	 */
	private static function reaches( array $includes, string $start ): bool {
		$seen  = array();
		$queue = $includes[ $start ] ?? array();
		while ( array() !== $queue ) {
			$next = array_shift( $queue );
			if ( $next === $start ) {
				return true;
			}
			if ( isset( $seen[ $next ] ) ) {
				continue;
			}
			$seen[ $next ] = true;
			foreach ( $includes[ $next ] ?? array() as $more ) {
				$queue[] = $more;
			}
		}
		return false;
	}

	// endregion loopThrough
}

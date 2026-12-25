<?php
/**
 * Tests for the range_below rule.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\RangeBelow;

/**
 * Checks when a whole number is shown as a range, and that a range is never backward.
 */
final class RangeBelowTest extends TestCase {

	// region from

	/**
	 * When the value, minimum and range_below allow a range, from should return its two ends.
	 *
	 * Method under test: {@see RangeBelow::from()}
	 *
	 * @param int      $value    The whole number.
	 * @param int|null $min      The value's minimum.
	 * @param string   $below    The range_below text.
	 * @param int      $expected The lower end; the upper end is the value.
	 */
	#[DataProvider( 'provide_ranges' )]
	public function test_a_range_is_returned( int $value, ?int $min, string $below, int $expected ): void {
		// Arrange & Act.
		$actual = RangeBelow::from( $value, $min, $below );

		// Assert.
		$this->assertSame( array( $expected, $value ), $actual );
	}

	/**
	 * Gives the inputs that make a range.
	 *
	 * @return array<string,array{0:int,1:?int,2:string,3:int}>
	 */
	public static function provide_ranges(): array {
		return array(
			'plain'                         => array( 10, null, '2', 8 ),
			'lower end exactly the minimum' => array( 10, 8, '2', 8 ),
			'lower end at one'              => array( 3, null, '2', 1 ),
			'minimum below the range'       => array( 10, -5, '2', 8 ),
			'fifteen digits'                => array( 999999999999999, null, '1', 999999999999998 ),
			'large step'                    => array( 100, null, '99', 1 ),
		);
	}

	/**
	 * When range_below, the value or the minimum rule a range out, from should return null.
	 *
	 * Method under test: {@see RangeBelow::from()}
	 *
	 * @param int      $value The whole number.
	 * @param int|null $min   The value's minimum.
	 * @param string   $below The range_below text.
	 */
	#[DataProvider( 'provide_refusals' )]
	public function test_null_when_a_range_is_not_possible( int $value, ?int $min, string $below ): void {
		// Arrange & Act.
		$actual = RangeBelow::from( $value, $min, $below );

		// Assert.
		$this->assertNull( $actual );
	}

	/**
	 * Gives the inputs that show the plain value.
	 *
	 * @return array<string,array{0:int,1:?int,2:string}>
	 */
	public static function provide_refusals(): array {
		return array(
			'zero'                    => array( 10, null, '0' ),
			'negative'                => array( 10, null, '-1' ),
			'decimal'                 => array( 10, null, '2.5' ),
			'word'                    => array( 10, null, 'two' ),
			'empty'                   => array( 10, null, '' ),
			'leading zero'            => array( 10, null, '02' ),
			'plus sign'               => array( 10, null, '+2' ),
			'spaces'                  => array( 10, null, ' 2' ),
			'trailing newline'        => array( 10, null, "2\n" ),
			'sixteen digits'          => array( 10, null, '1000000000000000' ),
			'lower end would be zero' => array( 2, null, '2' ),
			'lower end below zero'    => array( 1, null, '2' ),
			'negative value'          => array( -5, null, '1' ),
			'lower end below minimum' => array( 10, 9, '2' ),
		);
	}

	/**
	 * When random inputs are given, every range from should return should run from 1 or more up to the value.
	 *
	 * Method under test: {@see RangeBelow::from()}
	 */
	public function test_every_range_is_forward_and_starts_at_one_or_more(): void {
		// Arrange.
		mt_srand( 20261224 );
		$found = 0;

		// Act & Assert.
		for ( $attempt = 0; $attempt < 2000; $attempt++ ) {
			$value  = mt_rand( -5, 50 );
			$min    = 0 === mt_rand( 0, 2 ) ? null : mt_rand( -5, 50 );
			$below  = (string) mt_rand( -3, 60 );
			$result = RangeBelow::from( $value, $min, $below );
			if ( null === $result ) {
				continue;
			}
			++$found;
			$this->assertGreaterThanOrEqual( 1, $result[0] );
			$this->assertLessThan( $result[1], $result[0] );
			$this->assertSame( $value, $result[1] );
			if ( null !== $min ) {
				$this->assertGreaterThanOrEqual( $min, $result[0] );
			}
		}
		$this->assertGreaterThan( 100, $found, 'Too few ranges were made to prove anything.' );
	}

	// endregion from
}

<?php
/**
 * Tests for the rule that keeps a spreadsheet from running a cell as a formula.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\CsvCell;

/**
 * A cell that starts with a formula character gets a leading apostrophe, apart from plain negative numbers.
 */
final class CsvCellTest extends TestCase {

	// region safe

	/**
	 * When a cell could run as a formula, safe should put an apostrophe in front of it.
	 *
	 * Method under test: {@see CsvCell::safe()}
	 *
	 * @param string $text The cell text.
	 */
	#[DataProvider( 'provide_formula_cells' )]
	public function test_a_cell_that_could_run_is_neutralized( string $text ): void {
		// Arrange & Act.
		$actual = CsvCell::safe( $text );

		// Assert.
		$this->assertSame( "'" . $text, $actual );
	}

	/**
	 * Gives cells that a spreadsheet could run.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_formula_cells(): array {
		return array(
			'minus then a formula'      => array( '-5+2' ),
			'minus with a bare point'   => array( '-5.' ),
			'equals'                    => array( '=1+1' ),
			'plus'                      => array( '+5' ),
			'carriage return then more' => array( "\r=1" ),
			'number then a line break'  => array( "-5\n=cmd" ),
			'at sign'                   => array( '@SUM(A1)' ),
			'tab'                       => array( "\t=1" ),
			'line break'                => array( "\n=1" ),
			'minus alone'               => array( '-' ),
		);
	}

	/**
	 * When a cell is safe already, safe should give it back unchanged.
	 *
	 * Method under test: {@see CsvCell::safe()}
	 *
	 * @param string $text The cell text.
	 */
	#[DataProvider( 'provide_plain_cells' )]
	public function test_a_plain_cell_is_left_alone( string $text ): void {
		// Arrange & Act.
		$actual = CsvCell::safe( $text );

		// Assert.
		$this->assertSame( $text, $actual );
	}

	/**
	 * Gives cells that need no change.
	 *
	 * @return array<string,array{string}>
	 */
	public static function provide_plain_cells(): array {
		return array(
			'negative whole number'   => array( '-5' ),
			'negative decimal number' => array( '-5.25' ),
			'zero'                    => array( '0' ),
			'equals inside the text'  => array( 'a=b' ),
			'ordinary text'           => array( 'Phone number' ),
			'empty'                   => array( '' ),
		);
	}

	// endregion safe
}

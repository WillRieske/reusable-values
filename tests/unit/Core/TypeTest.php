<?php
/**
 * Tests for the value types.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\Type;

/**
 * Checks the stored names and the two groupings of the types.
 */
final class TypeTest extends TestCase {

	// region isNumeric and isText

	/**
	 * When a type is asked which group it is in, the methods should answer as the table says.
	 *
	 * Method under test: {@see Type::isNumeric()} and {@see Type::isText()}
	 *
	 * @param Type $type       The type.
	 * @param bool $is_numeric Whether it is a whole number or a range.
	 * @param bool $is_text    Whether it is short or formatted text.
	 */
	#[DataProvider( 'provide_groups' )]
	public function test_the_groups_match_the_table( Type $type, bool $is_numeric, bool $is_text ): void {
		// Arrange & Act.
		$actual = array( $type->isNumeric(), $type->isText() );

		// Assert.
		$this->assertSame( array( $is_numeric, $is_text ), $actual );
	}

	/**
	 * Gives each type with its groups.
	 *
	 * @return array<string,array{0:Type,1:bool,2:bool}>
	 */
	public static function provide_groups(): array {
		return array(
			'whole number'   => array( Type::WholeNumber, true, false ),
			'number range'   => array( Type::NumberRange, true, false ),
			'short text'     => array( Type::ShortText, false, true ),
			'formatted text' => array( Type::FormattedText, false, true ),
			'email'          => array( Type::Email, false, false ),
			'web link'       => array( Type::WebLink, false, false ),
		);
	}

	// endregion isNumeric and isText

	// region from

	/**
	 * When a stored name is turned back into a type, tryFrom should find each type and refuse an unknown name.
	 *
	 * Method under test: {@see Type::tryFrom()}
	 */
	public function test_the_stored_names_are_the_ones_the_spec_gives(): void {
		// Arrange.
		$names = array( 'whole-number', 'number-range', 'short-text', 'formatted-text', 'email', 'web-link' );

		// Act.
		$types = array_map( Type::from( ... ), $names );
		$wrong = array_map( Type::tryFrom( ... ), array( 'Whole Number', '' ) );

		// Assert.
		$this->assertSame( Type::cases(), $types );
		$this->assertSame( array( null, null ), $wrong );
	}

	// endregion from
}

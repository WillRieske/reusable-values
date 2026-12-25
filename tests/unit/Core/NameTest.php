<?php
/**
 * Tests for value names.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\Name;

/**
 * Checks the name rule against the examples shared with the JavaScript tests.
 */
final class NameTest extends TestCase {

	// region isValid

	/**
	 * When a name is checked, isValid should agree with the shared examples file.
	 *
	 * Method under test: {@see Name::isValid()}
	 *
	 * @param string $name  The name to check.
	 * @param bool   $valid Whether it should be accepted.
	 */
	#[DataProvider( 'provide_names' )]
	public function test_names_match_the_shared_examples( string $name, bool $valid ): void {
		// Arrange & Act.
		$actual = Name::isValid( $name );

		// Assert.
		$this->assertSame( $valid, $actual );
	}

	/**
	 * Gives every row of the shared examples.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function provide_names(): array {
		$rows = json_decode( (string) file_get_contents( __DIR__ . '/../../examples/names.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data = array();
		foreach ( $rows as $index => $row ) {
			$data[ $index . ': ' . json_encode( $row['name'] ) ] = array( $row['name'], $row['valid'] );
		}
		return $data;
	}

	// endregion isValid
}

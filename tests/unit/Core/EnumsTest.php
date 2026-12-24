<?php
/**
 * Tests for the change types and routes.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Route;

/**
 * Pins the stored codes of the two enums, which the database and the history file depend on.
 */
final class EnumsTest extends TestCase {

	// region ChangeType

	/**
	 * When the change types are listed, they should be exactly the twelve codes of the spec's table, each equal to its name.
	 *
	 * Method under test: {@see ChangeType::cases()}
	 */
	public function test_change_types_are_the_twelve_codes(): void {
		// Arrange.
		$expected = array(
			'Create',
			'Edit',
			'Delete',
			'RestoreVersion',
			'RestoreBackup',
			'Register',
			'RegistrationUpdate',
			'OutsideChange',
			'Upgrade',
			'WooCommerce',
			'WooCommerceCatchUp',
			'WooCommerceBaseline',
		);

		// Act.
		$names  = array_map( static fn ( ChangeType $item ): string => $item->name, ChangeType::cases() );
		$values = array_map( static fn ( ChangeType $item ): string => $item->value, ChangeType::cases() );

		// Assert.
		$this->assertSame( $expected, $names );
		$this->assertSame( $expected, $values );
	}

	// endregion ChangeType

	// region Route

	/**
	 * When the routes are listed, they should be exactly the five of the spec, with lower-case values.
	 *
	 * Method under test: {@see Route::cases()}
	 */
	public function test_routes_are_the_five_codes(): void {
		// Arrange.
		$expected = array(
			'Admin'     => 'admin',
			'Rest'      => 'rest',
			'Cli'       => 'cli',
			'Scheduled' => 'scheduled',
			'Code'      => 'code',
		);

		// Act.
		$actual = array();
		foreach ( Route::cases() as $item ) {
			$actual[ $item->name ] = $item->value;
		}

		// Assert.
		$this->assertSame( $expected, $actual );
	}

	// endregion Route
}

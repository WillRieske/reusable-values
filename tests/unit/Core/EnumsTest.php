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
	 * When the change types are listed, the ones that can be written should be exactly the twelve codes of the spec's table, each equal to its name.
	 *
	 * Method under test: {@see ChangeType::writable()}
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
		$names  = array_map( static fn ( ChangeType $item ): string => $item->name, ChangeType::writable() );
		$values = array_map( static fn ( ChangeType $item ): string => $item->value, ChangeType::writable() );

		// Assert.
		$this->assertSame( $expected, $names );
		$this->assertSame( $expected, $values );
		$this->assertSame( array_merge( ChangeType::writable(), array( ChangeType::Unknown ) ), ChangeType::cases(), 'Unknown is the one display-only case, after the others.' );
	}

	/**
	 * When a stored code is read, fromStored should give its case, or Unknown for a code this version does not know.
	 *
	 * Method under test: {@see ChangeType::fromStored()}
	 */
	public function test_a_stored_change_type_code_that_is_not_known_reads_as_unknown(): void {
		// Arrange & Act.
		$known   = ChangeType::fromStored( 'RestoreVersion' );
		$unknown = ChangeType::fromStored( 'FromANewerVersion' );
		$empty   = ChangeType::fromStored( '' );

		// Assert.
		$this->assertSame( ChangeType::RestoreVersion, $known );
		$this->assertSame( ChangeType::Unknown, $unknown );
		$this->assertSame( ChangeType::Unknown, $empty );
	}

	// endregion ChangeType

	// region Route

	/**
	 * When the routes are listed, the ones that can be written should be exactly the five of the spec, with lower-case values.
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
			if ( Route::Unknown !== $item ) {
				$actual[ $item->name ] = $item->value;
			}
		}

		// Assert.
		$this->assertSame( $expected, $actual );
		$this->assertSame( Route::Unknown, Route::cases()[5], 'Unknown is the one display-only case, after the others.' );
		$this->assertCount( 6, Route::cases() );
	}

	/**
	 * When a stored code is read, fromStored should give its route, or Unknown for a code this version does not know.
	 *
	 * Method under test: {@see Route::fromStored()}
	 */
	public function test_a_stored_route_code_that_is_not_known_reads_as_unknown(): void {
		// Arrange & Act.
		$known   = Route::fromStored( 'cli' );
		$unknown = Route::fromStored( 'telepathy' );

		// Assert.
		$this->assertSame( Route::Cli, $known );
		$this->assertSame( Route::Unknown, $unknown );
	}

	// endregion Route
}

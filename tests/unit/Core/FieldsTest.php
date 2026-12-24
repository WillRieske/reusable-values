<?php
/**
 * Tests for the field difference rule.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use ReusableValues\Core\Fields;

/**
 * Checks which fields differ between two states, and in what order they are reported.
 */
final class FieldsTest extends TestCase {

	// region ALL

	/**
	 * When the write order is read, ALL should list the five fields with the value last.
	 *
	 * Method under test: {@see Fields::ALL}
	 */
	public function test_the_write_order_puts_the_value_last(): void {
		$this->assertSame( array( 'type', 'limits', 'label', 'description', 'value' ), Fields::ALL );
	}

	// endregion ALL

	// region changed

	/**
	 * When several of the five fields change, changed should list them in write order, whatever order the arrays use.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_the_five_fields_come_in_write_order(): void {
		// Arrange.
		$old = array(
			'value'       => '1',
			'description' => 'd',
			'label'       => 'l',
			'type'        => 'whole-number',
		);
		$new = array(
			'value'       => '2',
			'description' => 'e',
			'label'       => 'm',
			'type'        => 'short-text',
		);

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame( array( 'type', 'label', 'description', 'value' ), array_keys( $actual ) );
		$this->assertSame(
			array(
				'type'        => array( 'whole-number', 'short-text' ),
				'label'       => array( 'l', 'm' ),
				'description' => array( 'd', 'e' ),
				'value'       => array( '1', '2' ),
			),
			$actual
		);
	}

	/**
	 * When only some fields change, changed should leave out the others.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_unchanged_fields_are_left_out(): void {
		// Arrange.
		$old = array(
			'label' => 'l',
			'value' => '1',
		);
		$new = array(
			'label' => 'l',
			'value' => '2',
		);

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame( array( 'value' => array( '1', '2' ) ), $actual );
	}

	/**
	 * When other keys change, changed should list the keys of the new array first, then keys only in the old array, in old order.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_other_keys_follow_in_new_then_old_order(): void {
		// Arrange.
		$old = array(
			'zeta'  => '1',
			'alpha' => '1',
			'gone2' => 'x',
			'gone1' => 'y',
			'same'  => 's',
		);
		$new = array(
			'same'  => 's',
			'mid'   => '2',
			'alpha' => '2',
			'zeta'  => '2',
		);

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame(
			array(
				'mid'   => array( null, '2' ),
				'alpha' => array( '1', '2' ),
				'zeta'  => array( '1', '2' ),
				'gone2' => array( 'x', null ),
				'gone1' => array( 'y', null ),
			),
			$actual
		);
	}

	/**
	 * When the five fields and other keys change together, changed should put the five first.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_the_five_fields_come_before_other_keys(): void {
		// Arrange.
		$old = array( 'regular_price' => '1' );
		$new = array(
			'regular_price' => '2',
			'value'         => 'v',
		);

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame( array( 'value', 'regular_price' ), array_keys( $actual ) );
	}

	/**
	 * When a field is null on one side and missing on the other, changed should report no change.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_null_against_missing_is_no_change(): void {
		// Arrange.
		$old = array(
			'label' => null,
			'sale'  => null,
		);
		$new = array( 'description' => null );

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame( array(), $actual );
	}

	/**
	 * When a field is null on one side and an empty string on the other, changed should report a change, in both directions.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_null_against_empty_text_is_a_change(): void {
		// Arrange & Act.
		$gained = Fields::changed( array( 'label' => null ), array( 'label' => '' ) );
		$lost   = Fields::changed( array( 'label' => '' ), array() );
		$other  = Fields::changed( array( 'sale' => '' ), array( 'sale' => null ) );

		// Assert.
		$this->assertSame( array( 'label' => array( null, '' ) ), $gained );
		$this->assertSame( array( 'label' => array( '', null ) ), $lost );
		$this->assertSame( array( 'sale' => array( '', null ) ), $other );
	}

	/**
	 * When limits differ only in how they are written, changed should report no change.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_limits_with_the_same_meaning_are_no_change(): void {
		// Arrange.
		$old = array( 'limits' => '{"min":1,"max":5}' );
		$new = array( 'limits' => '{ "max": 5, "min": 1 }' );

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame( array(), $actual );
	}

	/**
	 * When limits differ in meaning, or are set against none, changed should report the change.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_limits_with_a_different_meaning_are_a_change(): void {
		// Arrange.
		$old = '{"min":1}';

		// Act.
		$different = Fields::changed( array( 'limits' => $old ), array( 'limits' => '{"min":2}' ) );
		$gained    = Fields::changed( array(), array( 'limits' => $old ) );
		$lost      = Fields::changed( array( 'limits' => $old ), array( 'limits' => null ) );

		// Assert.
		$this->assertSame( array( 'limits' => array( $old, '{"min":2}' ) ), $different );
		$this->assertSame( array( 'limits' => array( null, $old ) ), $gained );
		$this->assertSame( array( 'limits' => array( $old, null ) ), $lost );
	}

	/**
	 * When the text differs in spelling in a field other than limits, changed should compare it exactly.
	 *
	 * Method under test: {@see Fields::changed()}
	 */
	public function test_other_fields_are_compared_exactly(): void {
		// Arrange.
		$old = array( 'value' => '{"min":1}' );
		$new = array( 'value' => '{ "min": 1 }' );

		// Act.
		$actual = Fields::changed( $old, $new );

		// Assert.
		$this->assertSame( array( 'value' => array( '{"min":1}', '{ "min": 1 }' ) ), $actual );
	}

	// endregion changed
}

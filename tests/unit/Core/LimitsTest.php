<?php
/**
 * Tests for the limits of a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\InvalidLimits;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;

/**
 * Checks building, storing and comparing limits.
 */
final class LimitsTest extends TestCase {

	// region fromArray

	/**
	 * When the limits are valid, fromArray should keep them and fill in the type's default length.
	 *
	 * Method under test: {@see Limits::fromArray()}
	 *
	 * @param Type                $type     The type.
	 * @param array<string,mixed> $input    The limits as given.
	 * @param string              $expected The text toJson() should write.
	 */
	#[DataProvider( 'provide_valid_limits' )]
	public function test_valid_limits_are_kept( Type $type, array $input, string $expected ): void {
		// Arrange & Act.
		$json = Limits::fromArray( $type, $input )->toJson();

		// Assert.
		$this->assertSame( $expected, $json );
	}

	/**
	 * Gives valid limits with what should be stored.
	 *
	 * @return array<string,array{0:Type,1:array<string,mixed>,2:string}>
	 */
	public static function provide_valid_limits(): array {
		return array(
			'whole number, none'                      => array( Type::WholeNumber, array(), '{}' ),
			'whole number, both'                      => array(
				Type::WholeNumber,
				array(
					'min' => 0,
					'max' => 100,
				),
				'{"min":0,"max":100}',
			),
			'whole number, key order does not matter' => array(
				Type::WholeNumber,
				array(
					'max' => 100,
					'min' => 0,
				),
				'{"min":0,"max":100}',
			),
			'whole number, canonical text'            => array(
				Type::WholeNumber,
				array(
					'min' => '-5',
					'max' => '0',
				),
				'{"min":-5,"max":0}',
			),
			'whole number, only a minimum'            => array( Type::WholeNumber, array( 'min' => 3 ), '{"min":3}' ),
			'whole number, only a maximum'            => array( Type::WholeNumber, array( 'max' => 3 ), '{"max":3}' ),
			'whole number, equal'                     => array(
				Type::WholeNumber,
				array(
					'min' => 5,
					'max' => 5,
				),
				'{"min":5,"max":5}',
			),
			'whole number, the widest'                => array(
				Type::WholeNumber,
				array(
					'min' => -999999999999999,
					'max' => 999999999999999,
				),
				'{"min":-999999999999999,"max":999999999999999}',
			),
			'range, both'                             => array(
				Type::NumberRange,
				array(
					'min' => 1,
					'max' => 2,
				),
				'{"min":1,"max":2}',
			),
			'short text, default length'              => array( Type::ShortText, array(), '{"max_length":200}' ),
			'short text, shortest'                    => array( Type::ShortText, array( 'max_length' => 1 ), '{"max_length":1}' ),
			'short text, longest'                     => array( Type::ShortText, array( 'max_length' => 1000 ), '{"max_length":1000}' ),
			'formatted text, default length'          => array( Type::FormattedText, array(), '{"max_length":10000}' ),
			'formatted text, longest'                 => array( Type::FormattedText, array( 'max_length' => 100000 ), '{"max_length":100000}' ),
			'email'                                   => array( Type::Email, array(), '{}' ),
			'web link'                                => array( Type::WebLink, array(), '{}' ),
		);
	}

	/**
	 * When the limits are valid, fromArray should expose them as properties.
	 *
	 * Method under test: {@see Limits::fromArray()}
	 */
	public function test_properties_hold_the_values(): void {
		// Arrange & Act.
		$numbers = Limits::fromArray(
			Type::NumberRange,
			array(
				'min' => '2',
				'max' => 9,
			)
		);
		$text    = Limits::fromArray( Type::ShortText, array() );

		// Assert.
		$this->assertSame( array( 2, 9, null ), array( $numbers->min, $numbers->max, $numbers->maxLength ) );
		$this->assertSame( array( null, null, 200 ), array( $text->min, $text->max, $text->maxLength ) );
	}

	/**
	 * When the limits are bad, fromArray should throw with the code and the field.
	 *
	 * Method under test: {@see Limits::fromArray()}
	 *
	 * @param Type                $type  The type.
	 * @param array<string,mixed> $input The bad limits.
	 * @param string              $code  The expected code.
	 * @param string              $field The expected field.
	 */
	#[DataProvider( 'provide_invalid_limits' )]
	public function test_invalid_limits_are_refused( Type $type, array $input, string $code, string $field ): void {
		// Arrange.
		$caught = null;

		// Act.
		try {
			Limits::fromArray( $type, $input );
		} catch ( InvalidLimits $e ) {
			$caught = $e;
		}

		// Assert.
		$this->assertInstanceOf( InvalidLimits::class, $caught );
		$this->assertInstanceOf( \InvalidArgumentException::class, $caught );
		$this->assertSame( array( $code, $field ), array( $caught->reason, $caught->field ) );
		$this->assertSame( $code . ': ' . $field, $caught->getMessage() );
	}

	/**
	 * Gives bad limits with the expected code and field.
	 *
	 * @return array<string,array{0:Type,1:array<string,mixed>,2:string,3:string}>
	 */
	public static function provide_invalid_limits(): array {
		return array(
			'minimum above maximum'        => array(
				Type::WholeNumber,
				array(
					'min' => 10,
					'max' => 5,
				),
				'limits_order',
				'min',
			),
			'minimum one above maximum'    => array(
				Type::NumberRange,
				array(
					'min' => 6,
					'max' => 5,
				),
				'limits_order',
				'min',
			),
			'minimum is words'             => array( Type::WholeNumber, array( 'min' => 'x' ), 'limits_invalid', 'min' ),
			'minimum is a decimal'         => array( Type::WholeNumber, array( 'min' => 1.5 ), 'limits_invalid', 'min' ),
			'minimum is a whole float'     => array( Type::WholeNumber, array( 'min' => 1.0 ), 'limits_invalid', 'min' ),
			'minimum has a leading zero'   => array( Type::WholeNumber, array( 'min' => '007' ), 'limits_invalid', 'min' ),
			'minimum is a boolean'         => array( Type::WholeNumber, array( 'min' => true ), 'limits_invalid', 'min' ),
			'minimum is null'              => array( Type::WholeNumber, array( 'min' => null ), 'limits_invalid', 'min' ),
			'minimum is empty'             => array( Type::WholeNumber, array( 'min' => '' ), 'limits_invalid', 'min' ),
			'minimum has 16 digits'        => array( Type::WholeNumber, array( 'min' => 1000000000000000 ), 'limits_invalid', 'min' ),
			'maximum has 16 digits'        => array( Type::WholeNumber, array( 'max' => -1000000000000000 ), 'limits_invalid', 'max' ),
			'maximum is an array'          => array( Type::NumberRange, array( 'max' => array( 1 ) ), 'limits_invalid', 'max' ),
			'length is zero'               => array( Type::ShortText, array( 'max_length' => 0 ), 'limits_invalid', 'max_length' ),
			'length is negative'           => array( Type::ShortText, array( 'max_length' => -1 ), 'limits_invalid', 'max_length' ),
			'short length is too long'     => array( Type::ShortText, array( 'max_length' => 1001 ), 'limits_invalid', 'max_length' ),
			'formatted length is too long' => array( Type::FormattedText, array( 'max_length' => 100001 ), 'limits_invalid', 'max_length' ),
			'length is words'              => array( Type::FormattedText, array( 'max_length' => 'long' ), 'limits_invalid', 'max_length' ),
			'a number limit on text'       => array( Type::ShortText, array( 'min' => 1 ), 'limits_invalid', 'min' ),
			'a length on a number'         => array( Type::WholeNumber, array( 'max_length' => 5 ), 'limits_invalid', 'max_length' ),
			'a length on an email'         => array( Type::Email, array( 'max_length' => 5 ), 'limits_invalid', 'max_length' ),
			'a minimum on a web link'      => array( Type::WebLink, array( 'min' => 1 ), 'limits_invalid', 'min' ),
			'an unknown key'               => array( Type::WholeNumber, array( 'step' => 1 ), 'limits_invalid', 'step' ),
		);
	}

	// endregion fromArray

	// region fromTyped

	/**
	 * When limits are typed in the form, fromTyped should trim them with the rule of the browser, and agree with the shared examples file.
	 *
	 * Method under test: {@see Limits::fromTyped()}
	 *
	 * @param string               $type   The type's slug.
	 * @param array<string,string> $raw    What is typed in the limits inputs.
	 * @param array<string,int>    $limits The limits that should result, without the default length.
	 * @param string|null          $error  The code of the refusal, or null when the limits are accepted.
	 */
	#[DataProvider( 'provide_typed_limits' )]
	public function test_typed_limits_match_the_shared_examples( string $type, array $raw, array $limits, ?string $error ): void {
		// Arrange.
		$kind = Type::from( $type );

		// Act.
		try {
			$built  = Limits::fromTyped( $kind, $raw );
			$caught = null;
		} catch ( InvalidLimits $e ) {
			$built  = null;
			$caught = $e->reason;
		}

		// Assert.
		$this->assertSame( $error, $caught );
		if ( null === $built ) {
			return;
		}
		$defaults = array(
			'short-text'     => 200,
			'formatted-text' => 10000,
		);
		$this->assertSame( $limits['min'] ?? null, $built->min );
		$this->assertSame( $limits['max'] ?? null, $built->max );
		$this->assertSame( $limits['max_length'] ?? ( $defaults[ $type ] ?? null ), $built->maxLength );
	}

	/**
	 * Gives every row of the shared examples of typed limits.
	 *
	 * @return array<string,array{0:string,1:array<string,string>,2:array<string,int>,3:?string}>
	 */
	public static function provide_typed_limits(): array {
		$rows = json_decode( (string) file_get_contents( __DIR__ . '/../../examples/limits.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data = array();
		foreach ( $rows as $index => $row ) {
			$data[ $index . ': ' . $row['type'] . ' ' . json_encode( $row['raw'] ) ] = array( $row['type'], $row['raw'], $row['limits'], $row['error'] );
		}

		return $data;
	}

	// endregion fromTyped

	// region fromJson

	/**
	 * When the stored text is good, fromJson should give the same limits as fromArray.
	 *
	 * Method under test: {@see Limits::fromJson()}
	 */
	public function test_from_json_reads_stored_limits(): void {
		// Arrange & Act.
		$limits = Limits::fromJson( Type::WholeNumber, '{"min":0,"max":100}' );
		$empty  = Limits::fromJson( Type::ShortText, '{}' );

		// Assert.
		$this->assertNotNull( $limits );
		$this->assertSame( '{"min":0,"max":100}', $limits->toJson() );
		$this->assertNotNull( $empty );
		$this->assertSame( '{"max_length":200}', $empty->toJson() );
	}

	/**
	 * When the stored text is damaged or not an object, fromJson should return null.
	 *
	 * Method under test: {@see Limits::fromJson()}
	 *
	 * @param Type   $type The type.
	 * @param string $json The stored text.
	 */
	#[DataProvider( 'provide_damaged_json' )]
	public function test_from_json_refuses_damaged_text( Type $type, string $json ): void {
		// Arrange & Act.
		$limits = Limits::fromJson( $type, $json );

		// Assert.
		$this->assertNull( $limits );
	}

	/**
	 * Gives stored texts that are not usable limits.
	 *
	 * @return array<string,array{0:Type,1:string}>
	 */
	public static function provide_damaged_json(): array {
		return array(
			'cut off'                  => array( Type::WholeNumber, '{"min":' ),
			'empty text'               => array( Type::WholeNumber, '' ),
			'empty list'               => array( Type::WholeNumber, '[]' ),
			'empty list for text'      => array( Type::ShortText, '[]' ),
			'a list'                   => array( Type::WholeNumber, '[1,2]' ),
			'null'                     => array( Type::WholeNumber, 'null' ),
			'a number'                 => array( Type::WholeNumber, '5' ),
			'a string'                 => array( Type::WholeNumber, '"x"' ),
			'minimum above maximum'    => array( Type::WholeNumber, '{"min":10,"max":5}' ),
			'unknown key'              => array( Type::WholeNumber, '{"step":1}' ),
			'a number key'             => array( Type::WholeNumber, '{"0":1}' ),
			'a length that is a float' => array( Type::ShortText, '{"max_length":5.0}' ),
			'a huge number'            => array( Type::WholeNumber, '{"min":1e30}' ),
		);
	}

	// endregion fromJson

	// region sameMeaning

	/**
	 * When two limits texts are compared, sameMeaning should say whether they mean the same.
	 *
	 * Method under test: {@see Limits::sameMeaning()}
	 *
	 * @param string $a      The first text.
	 * @param string $b      The second text.
	 * @param bool   $same   The expected answer.
	 */
	#[DataProvider( 'provide_comparisons' )]
	public function test_same_meaning( string $a, string $b, bool $same ): void {
		// Arrange & Act.
		$both = array( Limits::sameMeaning( $a, $b ), Limits::sameMeaning( $b, $a ) );

		// Assert.
		$this->assertSame( array( $same, $same ), $both );
	}

	/**
	 * Gives pairs of texts with the expected answer.
	 *
	 * @return array<string,array{0:string,1:string,2:bool}>
	 */
	public static function provide_comparisons(): array {
		return array(
			'number and its text'        => array( '{"min":0}', '{"min":"0"}', true ),
			'key order'                  => array( '{"min":0,"max":5}', '{"max":5,"min":0}', true ),
			'spacing'                    => array( '{"min":0}', '{ "min" : 0 }', true ),
			'same text'                  => array( '{}', '{}', true ),
			'different value'            => array( '{"min":0}', '{"min":1}', false ),
			'only a later limit differs' => array( '{"max":5,"min":0}', '{"max":5,"min":1}', false ),
			'a limit and none'           => array( '{"min":0}', '{}', false ),
			'empty object and list'      => array( '{}', '[]', false ),
			'same damaged text'          => array( '{"min":', '{"min":', true ),
			'different damaged text'     => array( '{"min":', '{"max":', false ),
			'same list'                  => array( '[]', '[]', true ),
			'text that is not canonical' => array( '{"min":"007"}', '{"min":7}', false ),
			'negative text'              => array( '{"min":"-5"}', '{"min":-5}', true ),
		);
	}

	// endregion sameMeaning

	// region toJson

	/**
	 * When there are no limits, toJson should write exactly an empty object, not an empty list.
	 *
	 * Method under test: {@see Limits::toJson()}
	 */
	public function test_to_json_writes_an_empty_object(): void {
		// Arrange & Act.
		$json = Limits::fromArray( Type::Email, array() )->toJson();

		// Assert.
		$this->assertSame( '{}', $json );
	}

	// endregion toJson
}

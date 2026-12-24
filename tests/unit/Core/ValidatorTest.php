<?php
/**
 * Tests for the value validator.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\HtmlCleaner;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validation;
use ReusableValues\Core\Validator;

/**
 * Checks every shared example, the errors only the server gives, the conversions and a property test.
 */
final class ValidatorTest extends TestCase {

	// region check

	/**
	 * When an example from the shared file is checked, check should give its stored text or its error code and parameters.
	 *
	 * Method under test: {@see Validator::check()}
	 *
	 * @param array<string,mixed> $row One row of tests/examples/validation.json.
	 */
	#[DataProvider( 'provide_examples' )]
	public function test_check_matches_the_shared_examples( array $row ): void {
		// Arrange.
		$type      = Type::from( $row['type'] );
		$limits    = Limits::fromArray( $type, $row['limits'] );
		$validator = new Validator( self::passthrough() );

		// Act.
		$result = $validator->check( $type, $limits, $row['input'] );

		// Assert.
		if ( array_key_exists( 'stored', $row ) ) {
			$this->assertSame( array( true, $row['stored'], null ), array( $result->isValid(), $result->value, $result->error ) );
			$this->assertSame( array(), $result->params );
			return;
		}
		$this->assertSame( array( false, null, $row['error'] ), array( $result->isValid(), $result->value, $result->error ) );
		if ( array_key_exists( 'params', $row ) ) {
			$this->assertSame( $row['params'], $result->params );
		}
	}

	/**
	 * Gives every row of the shared examples.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function provide_examples(): array {
		$rows = json_decode( (string) file_get_contents( __DIR__ . '/../../examples/validation.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data = array();
		foreach ( $rows as $index => $row ) {
			$shown = is_array( $row['input'] ) ? implode( ' | ', $row['input'] ) : $row['input'];
			// Control characters in a data set name would make the coverage XML invalid.
			$label = (string) preg_replace( '/[^\x20-\x7e]/', '?', substr( $shown, 0, 40 ) );
			$data[ $index . ': ' . $row['type'] . ' ' . $label ] = array( $row );
		}
		return $data;
	}

	/**
	 * When short text holds the delete character, check should refuse it as more than one line.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_refuses_the_delete_character_in_short_text(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );

		// Act.
		$result = $validator->check( Type::ShortText, Limits::fromArray( Type::ShortText, array() ), "a\x7fb" );

		// Assert.
		$this->assertSame( 'one_line', $result->error );
	}

	/**
	 * When the text is not valid UTF-8, check should refuse it as not text, on either side of a range.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_refuses_text_that_is_not_utf8(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$short     = Limits::fromArray( Type::ShortText, array() );
		$range     = Limits::fromArray( Type::NumberRange, array() );

		// Act.
		$text  = $validator->check( Type::ShortText, $short, "\xff" );
		$after = $validator->check( Type::NumberRange, $range, array( '1', "\xff" ) );
		$gap   = $validator->check( Type::ShortText, $short, "caf\xc3" );

		// Assert.
		$this->assertSame( array( 'not_text', 'not_text', 'not_text' ), array( $text->error, $after->error, $gap->error ) );
	}

	/**
	 * When the text ends in the no-break space bytes, check should trim them but leave a broken byte pair alone.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_trims_a_no_break_space_by_its_two_bytes(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$limits    = Limits::fromArray( Type::ShortText, array() );

		// Act.
		$result = $validator->check( Type::ShortText, $limits, "\xc2\xa0ab\xc2\xa0 \t" );
		$lone   = $validator->check( Type::ShortText, $limits, "\xa0a" );

		// Assert.
		$this->assertSame( 'ab', $result->value );
		$this->assertSame( 'not_text', $lone->error );
	}

	/**
	 * When the cleaner returns text with trailing whitespace, check should store it trimmed so isStorable accepts it.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_stores_trimmed_cleaner_output(): void {
		// Arrange.
		$validator = new Validator( self::padder() );
		$limits    = Limits::fromArray( Type::FormattedText, array() );

		// Act.
		$stored  = $validator->check( Type::FormattedText, $limits, 'Hi' );
		$removed = $validator->check( Type::FormattedText, $limits, 'Hi <script>x</script>' );

		// Assert.
		$this->assertSame( 'Hi', $stored->value );
		$this->assertTrue( $validator->isStorable( Type::FormattedText, $limits, (string) $stored->value ) );
		$this->assertSame( array( 'html_removed', 'Hi' ), array( $removed->error, $removed->cleaned ) );
	}

	/**
	 * When the page character set is not UTF-8, check should still treat a no-break space entity as blank.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_refuses_a_no_break_space_entity_whatever_the_default_charset(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$limits    = Limits::fromArray( Type::FormattedText, array() );
		$before    = ini_get( 'default_charset' );
		ini_set( 'default_charset', 'ISO-8859-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored below.

		// Act.
		try {
			$result = $validator->check( Type::FormattedText, $limits, '<p>&nbsp;</p>' );
		} finally {
			ini_set( 'default_charset', (string) $before ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the setting.
		}

		// Assert.
		$this->assertSame( 'blank', $result->error );
	}

	/**
	 * When the cleaner removes something from formatted text, check should refuse it with the cleaned text.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_reports_removed_html_with_the_cleaned_text(): void {
		// Arrange.
		$validator = new Validator( self::scriptRemover() );
		$limits    = Limits::fromArray( Type::FormattedText, array() );

		// Act.
		$result = $validator->check( Type::FormattedText, $limits, 'Hi <script>x</script>there' );

		// Assert.
		$this->assertSame( array( false, null, 'html_removed', 'Hi there' ), array( $result->isValid(), $result->value, $result->error, $result->cleaned ) );
	}

	/**
	 * When the cleaner only changes the spelling, check should accept and store the cleaned text.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_stores_the_cleaned_text_when_nothing_was_removed(): void {
		// Arrange.
		$validator = new Validator( self::scriptRemover() );
		$limits    = Limits::fromArray( Type::FormattedText, array() );

		// Act.
		$result = $validator->check( Type::FormattedText, $limits, 'Fish & chips' );

		// Assert.
		$this->assertSame( array( true, 'Fish &amp; chips', null ), array( $result->isValid(), $result->value, $result->error ) );
	}

	/**
	 * When formatted text is longer than the limit only before cleaning, check should measure the cleaned text.
	 *
	 * Method under test: {@see Validator::check()}
	 */
	public function test_check_measures_formatted_text_after_cleaning(): void {
		// Arrange.
		$validator = new Validator( self::scriptRemover() );
		$limits    = Limits::fromArray( Type::FormattedText, array( 'max_length' => 16 ) );

		// Act.
		$fits = $validator->check( Type::FormattedText, $limits, 'Fish & chips' );
		$over = $validator->check( Type::FormattedText, Limits::fromArray( Type::FormattedText, array( 'max_length' => 15 ) ), 'Fish & chips' );

		// Assert.
		$this->assertSame( array( true, 'too_long' ), array( $fits->isValid(), $over->error ) );
		$this->assertSame( array( 'max_length' => 15 ), $over->params );
	}

	/**
	 * When a range gets one text or another type gets two, check should throw.
	 *
	 * Method under test: {@see Validator::check()}
	 *
	 * @param Type                     $type  The type.
	 * @param string|array<int,string> $input The wrong shape of input.
	 */
	#[DataProvider( 'provide_wrong_shapes' )]
	public function test_check_throws_for_the_wrong_shape( Type $type, string|array $input ): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$limits    = Limits::fromArray( $type, array() );

		// Act & Assert.
		$this->expectException( \InvalidArgumentException::class );
		$validator->check( $type, $limits, $input );
	}

	/**
	 * Gives inputs whose shape does not suit the type.
	 *
	 * @return array<string,array{0:Type,1:string|array<int,string>}>
	 */
	public static function provide_wrong_shapes(): array {
		return array(
			'a range with one text'      => array( Type::NumberRange, '8' ),
			'a range with three texts'   => array( Type::NumberRange, array( '1', '2', '3' ) ),
			'a range with one in a list' => array( Type::NumberRange, array( '1' ) ),
			'a number with two texts'    => array( Type::WholeNumber, array( '1', '2' ) ),
			'text with a list'           => array( Type::ShortText, array( 'a' ) ),
		);
	}

	// endregion check

	// region isStorable

	/**
	 * When stored text is not exactly what check would store, isStorable should say no.
	 *
	 * Method under test: {@see Validator::isStorable()}
	 *
	 * @param Type   $type   The type.
	 * @param string $stored The stored text.
	 * @param bool   $result The expected answer.
	 */
	#[DataProvider( 'provide_stored_texts' )]
	public function test_is_storable( Type $type, string $stored, bool $result ): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$limits    = Limits::fromArray( $type, array() );

		// Act.
		$actual = $validator->isStorable( $type, $limits, $stored );

		// Assert.
		$this->assertSame( $result, $actual );
	}

	/**
	 * Gives stored texts with the expected answer.
	 *
	 * @return array<string,array{0:Type,1:string,2:bool}>
	 */
	public static function provide_stored_texts(): array {
		return array(
			'a range as stored'            => array( Type::NumberRange, '[8,10]', true ),
			'a range with a dash'          => array( Type::NumberRange, "8\xe2\x80\x9310", false ),
			'a range with a space'         => array( Type::NumberRange, '[8, 10]', false ),
			'a range as quoted texts'      => array( Type::NumberRange, '["8","10"]', false ),
			'a range in the wrong order'   => array( Type::NumberRange, '[10,8]', false ),
			'a range with a leading zero'  => array( Type::NumberRange, '[08,10]', false ),
			'a range with three numbers'   => array( Type::NumberRange, '[1,2,3]', false ),
			'a range with a trailing line' => array( Type::NumberRange, "[8,10]\n", false ),
			'a number as stored'           => array( Type::WholeNumber, '10', true ),
			'a number with a space'        => array( Type::WholeNumber, ' 10', false ),
			'a number with a line break'   => array( Type::WholeNumber, "10\n", false ),
			'text as stored'               => array( Type::ShortText, 'Hello', true ),
			'text with a space at the end' => array( Type::ShortText, 'Hello ', false ),
			'a blank text'                 => array( Type::ShortText, '', false ),
			'a bad email'                  => array( Type::Email, 'info', false ),
			'a good email'                 => array( Type::Email, 'info@example.org', true ),
		);
	}

	// endregion isStorable

	// region fromNative

	/**
	 * When a PHP value suits the type, fromNative should give the text a person would type.
	 *
	 * Method under test: {@see Validator::fromNative()}
	 */
	public function test_from_native_gives_typed_text(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );

		// Act.
		$number = $validator->fromNative( Type::WholeNumber, -10 );
		$range  = $validator->fromNative( Type::NumberRange, array( 1, 2 ) );
		$text   = $validator->fromNative( Type::Email, 'a@example.org' );

		// Assert.
		$this->assertSame( array( '-10', array( '1', '2' ), 'a@example.org' ), array( $number, $range, $text ) );
	}

	/**
	 * When a PHP value does not suit the type, fromNative should throw.
	 *
	 * Method under test: {@see Validator::fromNative()}
	 *
	 * @param Type  $type  The type.
	 * @param mixed $value The unsuitable value.
	 */
	#[DataProvider( 'provide_unsuitable_values' )]
	public function test_from_native_throws_for_an_unsuitable_value( Type $type, mixed $value ): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );

		// Act & Assert.
		$this->expectException( \InvalidArgumentException::class );
		$validator->fromNative( $type, $value );
	}

	/**
	 * Gives values the PHP types do not suit.
	 *
	 * @return array<string,array{0:Type,1:mixed}>
	 */
	public static function provide_unsuitable_values(): array {
		return array(
			'a number as text'          => array( Type::WholeNumber, '10' ),
			'a number as a float'       => array( Type::WholeNumber, 10.0 ),
			'a number as null'          => array( Type::WholeNumber, null ),
			'a range of three'          => array( Type::NumberRange, array( 1, 2, 3 ) ),
			'a range of one'            => array( Type::NumberRange, array( 1 ) ),
			'a range of texts'          => array( Type::NumberRange, array( '1', '2' ) ),
			'a range with a text end'   => array( Type::NumberRange, array( 1, '2' ) ),
			'a range with a text start' => array( Type::NumberRange, array( '1', 2 ) ),
			'a range with named keys'   => array(
				Type::NumberRange,
				array(
					'from' => 1,
					'to'   => 2,
				),
			),
			'a range that is a number'  => array( Type::NumberRange, 5 ),
			'short text as a number'    => array( Type::ShortText, 5 ),
			'formatted text as null'    => array( Type::FormattedText, null ),
			'an email as a list'        => array( Type::Email, array( 'a@example.org' ) ),
			'a web link as a boolean'   => array( Type::WebLink, true ),
		);
	}

	/**
	 * When a PHP value does not suit the type, fromNative should say which type in the message.
	 *
	 * Method under test: {@see Validator::fromNative()}
	 */
	public function test_from_native_names_the_type_in_its_message(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$message   = '';

		// Act.
		try {
			$validator->fromNative( Type::Email, 5 );
		} catch ( \InvalidArgumentException $e ) {
			$message = $e->getMessage();
		}

		// Assert.
		$this->assertSame( 'The PHP value does not suit the type email.', $message );
	}

	// endregion fromNative

	// region toNative

	/**
	 * When stored text is turned into a PHP value, toNative should give an integer, a pair of integers or the text.
	 *
	 * Method under test: {@see Validator::toNative()}
	 */
	public function test_to_native_gives_the_php_value(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );

		// Act.
		$number = $validator->toNative( Type::WholeNumber, '-12' );
		$range  = $validator->toNative( Type::NumberRange, '[-3,5]' );
		$text   = $validator->toNative( Type::ShortText, 'Hello' );

		// Assert.
		$this->assertSame( array( -12, array( -3, 5 ), 'Hello' ), array( $number, $range, $text ) );
	}

	/**
	 * When a PHP value goes through fromNative and check, toNative should give the same value back.
	 *
	 * Method under test: {@see Validator::toNative()}
	 */
	public function test_to_native_undoes_from_native(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );
		$cases     = array(
			array( Type::WholeNumber, 10 ),
			array( Type::WholeNumber, -7 ),
			array( Type::NumberRange, array( 1, 2 ) ),
			array( Type::NumberRange, array( -3, 5 ) ),
			array( Type::ShortText, 'Hello' ),
			array( Type::Email, 'a@example.org' ),
		);

		// Act.
		$back = array();
		foreach ( $cases as list( $type, $native ) ) {
			$checked = $validator->check( $type, Limits::fromArray( $type, array() ), $validator->fromNative( $type, $native ) );
			$back[]  = $validator->toNative( $type, (string) $checked->value );
		}

		// Assert.
		$this->assertSame( array_column( $cases, 1 ), $back );
	}

	/**
	 * When stored text is damaged, toNative should throw.
	 *
	 * Method under test: {@see Validator::toNative()}
	 */
	public function test_to_native_throws_for_damaged_text(): void {
		// Arrange.
		$validator = new Validator( self::passthrough() );

		// Act & Assert.
		$this->expectException( \InvalidArgumentException::class );
		$validator->toNative( Type::NumberRange, '8-10' );
	}

	// endregion toNative

	// region property

	/**
	 * When random input is accepted, the stored text should be storable and survive the trip through PHP values.
	 *
	 * Method under test: {@see Validator::check()}, {@see Validator::isStorable()}, {@see Validator::fromNative()} and {@see Validator::toNative()}
	 *
	 * @param Type                $type   The type.
	 * @param array<string,mixed> $limits The limits.
	 * @param list<string>        $pool   Fragments to join into inputs.
	 */
	#[DataProvider( 'provide_pools' )]
	public function test_accepted_input_round_trips( Type $type, array $limits, array $pool ): void {
		// Arrange.
		mt_srand( 20261224 );
		$validator = new Validator( self::passthrough() );
		$limit_set = Limits::fromArray( $type, $limits );
		$accepted  = 0;

		// Act & Assert.
		for ( $attempt = 0; $attempt < 20000 && $accepted < 200; $attempt++ ) {
			$input  = Type::NumberRange === $type
				? array( self::join( $pool ), self::join( $pool ) )
				: self::join( $pool );
			$result = $validator->check( $type, $limit_set, $input );
			if ( ! $result->isValid() ) {
				continue;
			}
			++$accepted;
			$stored = (string) $result->value;
			$this->assertTrue( $validator->isStorable( $type, $limit_set, $stored ), 'Not storable: ' . $stored );
			$again = $validator->check( $type, $limit_set, $validator->fromNative( $type, $validator->toNative( $type, $stored ) ) );
			$this->assertSame( $stored, $again->value );
		}
		$this->assertGreaterThanOrEqual( 50, $accepted, 'The pool accepted too few inputs to prove anything.' );
	}

	/**
	 * Gives, for each type, the limits and the fragments that inputs are joined from.
	 *
	 * @return array<string,array{0:Type,1:array<string,mixed>,2:list<string>}>
	 */
	public static function provide_pools(): array {
		$nbsp  = "\xc2\xa0";
		$emoji = "\xf0\x9f\x98\x80";
		return array(
			'whole number'   => array( Type::WholeNumber, array(), array( '0', '1', '5', '9', '-', ' ', $nbsp, '', '12', '00' ) ),
			'limited number' => array(
				Type::WholeNumber,
				array(
					'min' => -50,
					'max' => 50,
				),
				array( '0', '1', '5', '-', ' ', $nbsp, '', '12', '07' ),
			),
			'range'          => array( Type::NumberRange, array(), array( '0', '1', '5', '9', '-', ' ', $nbsp, '', '12' ) ),
			'short text'     => array( Type::ShortText, array( 'max_length' => 12 ), array( 'a', 'Z', ' ', $nbsp, "\t", "\n", '<b>', '&', $emoji, 'caf' . "\xc3\xa9", '', '"' ) ),
			'formatted text' => array( Type::FormattedText, array( 'max_length' => 40 ), array( 'a', ' ', $nbsp, "\n", '<p>', '</p>', '<b>', '&nbsp;', $emoji, '' ) ),
			'email'          => array( Type::Email, array(), array( 'a', 'b1', '.', '@', 'example', '.org', '-', ' ', $nbsp, '+', '', '@example.org' ) ),
			'web link'       => array( Type::WebLink, array(), array( 'https://', 'http://', 'example', '.org', '/path', '?q=1', '#top', ' ', $nbsp, '%0a', ';//', '[', 'a', ':80' ) ),
		);
	}

	// endregion property

	/**
	 * Joins one to six random fragments.
	 *
	 * @param list<string> $pool The fragments.
	 */
	private static function join( array $pool ): string {
		$text  = '';
		$count = mt_rand( 1, 6 );
		for ( $i = 0; $i < $count; $i++ ) {
			$text .= $pool[ mt_rand( 0, count( $pool ) - 1 ) ];
		}
		return $text;
	}

	/**
	 * Gives a cleaner that returns its input and removes nothing.
	 */
	private static function passthrough(): HtmlCleaner {
		return new class() implements HtmlCleaner {
			/**
			 * Returns the input.
			 *
			 * @param string $html The text.
			 */
			public function clean( string $html ): string {
				return $html;
			}

			/**
			 * Says nothing is removed.
			 *
			 * @param string $html The text.
			 */
			public function removesAnything( string $html ): bool {
				unset( $html );
				return false;
			}
		};
	}

	/**
	 * Gives a cleaner that removes script elements and ends its output with a line break and a no-break space.
	 */
	private static function padder(): HtmlCleaner {
		return new class() implements HtmlCleaner {
			/**
			 * Removes scripts and pads the end.
			 *
			 * @param string $html The text.
			 */
			public function clean( string $html ): string {
				return (string) preg_replace( '/<script>.*?<\/script>/s', '', $html ) . "\n\xc2\xa0";
			}

			/**
			 * Says whether a script element is present.
			 *
			 * @param string $html The text.
			 */
			public function removesAnything( string $html ): bool {
				return str_contains( $html, '<script>' );
			}
		};
	}

	/**
	 * Gives a cleaner that removes script elements and writes & as &amp;.
	 */
	private static function scriptRemover(): HtmlCleaner {
		return new class() implements HtmlCleaner {
			/**
			 * Removes scripts and escapes ampersands.
			 *
			 * @param string $html The text.
			 */
			public function clean( string $html ): string {
				return str_replace( '&', '&amp;', (string) preg_replace( '/<script>.*?<\/script>/s', '', $html ) );
			}

			/**
			 * Says whether a script element is present.
			 *
			 * @param string $html The text.
			 */
			public function removesAnything( string $html ): bool {
				return str_contains( $html, '<script>' );
			}
		};
	}
}

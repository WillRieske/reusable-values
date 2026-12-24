<?php
/**
 * Tests for the error messages.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Messages;

/**
 * Pins the list of error codes, so that a new code cannot arrive without a message.
 */
final class MessagesTest extends TestCase {

	/**
	 * Every code the plugin can show: Task 2's validation table, the refusals of the value store, the backup checks, and the problems of stored values.
	 *
	 * @var list<string>
	 */
	private const EXPECTED = array(
		'blank',
		'number_any',
		'number_min',
		'number_max',
		'number_between',
		'range_order',
		'one_line',
		'too_long',
		'email',
		'web_link',
		'not_text',
		'html_removed',
		'name_invalid',
		'name_taken',
		'type_fixed',
		'type_differs_from_deleted',
		'limits_exclude_value',
		'limits_order',
		'limits_invalid',
		'label_blank',
		'label_too_long',
		'description_blank',
		'description_too_long',
		'changed_since',
		'gone',
		'required',
		'in_use',
		'nothing_to_restore',
		'not_saved',
		'loop',
		'type_unknown',
		'damaged',
		'missing',
		'type_mismatch',
		'value_invalid',
		'backup_not_json',
		'backup_wrong_format',
		'backup_newer',
		'backup_missing',
		'backup_wrong_types',
		'backup_duplicate',
		'backup_too_big',
		'backup_cut_short',
		'backup_low_memory',
		'backup_expired',
		'backup_changed',
		'upload_none',
		'upload_too_large',
		'upload_failed',
	);

	// region CODES

	/**
	 * When the codes are listed, they should be exactly the expected ones, and not an empty list.
	 *
	 * Method under test: {@see Messages::CODES}
	 */
	public function test_the_codes_are_the_expected_ones(): void {
		// Arrange.
		$expected = self::EXPECTED;
		$actual   = Messages::CODES;
		sort( $expected );
		sort( $actual );

		// Act & Assert.
		$this->assertNotEmpty( Messages::CODES );
		$this->assertSame( $expected, $actual );
		$this->assertSame( array_values( array_unique( Messages::CODES ) ), Messages::CODES );
	}

	// endregion CODES

	// region text

	/**
	 * When a code is given, the message should be its own non-empty sentence, not the fallback for an unknown code.
	 *
	 * Method under test: {@see Messages::text()}
	 *
	 * @param string $code The code.
	 */
	#[DataProvider( 'provide_codes' )]
	public function test_every_code_has_a_message( string $code ): void {
		// Arrange & Act.
		$text     = Messages::text( $code, array() );
		$fallback = Messages::text( 'no_such_code', array() );

		// Assert.
		$this->assertNotSame( '', trim( $text ) );
		$this->assertNotSame( $fallback, $text, 'The code has no sentence of its own.' );
	}

	/**
	 * When a message has placeholders and the parameters are given, the message should hold the numbers.
	 *
	 * Method under test: {@see Messages::text()}
	 */
	public function test_parameters_fill_the_placeholders(): void {
		// Arrange & Act.
		$between = Messages::text(
			'number_between',
			array(
				'min' => 0,
				'max' => 100,
			)
		);
		$long    = Messages::text( 'too_long', array( 'max_length' => 200 ) );
		$loop    = Messages::text( 'loop', array( 'names' => 'a → b → a' ) );

		// Assert.
		$this->assertSame( 'Enter a whole number from 0 to 100.', $between );
		$this->assertStringContainsString( '200', $long );
		$this->assertStringContainsString( 'a → b → a', $loop );
		$this->assertStringNotContainsString( '{', $between . $long . $loop );
	}

	/**
	 * When a parameter's value looks like a placeholder, the message should not fill it in a second time.
	 *
	 * Method under test: {@see Messages::text()}
	 */
	public function test_a_parameter_is_not_expanded_again(): void {
		// Arrange & Act.
		$text = Messages::text(
			'loop',
			array(
				'names' => '{max}',
				'max'   => 'SECOND',
			)
		);

		// Assert.
		$this->assertStringContainsString( '{max}', $text );
		$this->assertStringNotContainsString( 'SECOND', $text );
	}

	/**
	 * When the code is unknown, the message should still be a sentence, so a screen never shows a bare code.
	 *
	 * Method under test: {@see Messages::text()}
	 */
	public function test_an_unknown_code_gives_a_general_message(): void {
		// Arrange & Act.
		$text = Messages::text( 'no_such_code' );

		// Assert.
		$this->assertNotSame( '', $text );
		$this->assertStringNotContainsString( 'no_such_code', $text );
	}

	// endregion text

	// region templates

	/**
	 * When the browser's templates are listed, every key should be a known code, with its placeholders left in.
	 *
	 * Method under test: {@see Messages::templates()}
	 */
	public function test_templates_are_keyed_by_known_codes(): void {
		// Arrange & Act.
		$templates = Messages::templates();

		// Assert.
		$this->assertNotEmpty( $templates );
		foreach ( $templates as $code => $template ) {
			$this->assertContains( (string) $code, Messages::CODES );
			$this->assertNotSame( '', $template );
		}
		$this->assertStringContainsString( '{min}', $templates['number_between'] );
		$this->assertStringContainsString( '{max}', $templates['number_between'] );
		$this->assertStringContainsString( '{max_length}', $templates['too_long'] );
		$this->assertStringContainsString( '{names}', $templates['loop'] );
	}

	/**
	 * When the shared label examples name an error, templates should hold its message, so that the browser can show every refusal the server gives.
	 *
	 * Method under test: {@see Messages::templates()}
	 */
	public function test_templates_cover_every_label_refusal(): void {
		// Arrange.
		$rows      = json_decode( (string) file_get_contents( __DIR__ . '/../examples/labels.json' ), true, 512, JSON_THROW_ON_ERROR );
		$expected  = array_values( array_unique( array_filter( array_column( $rows, 'error' ) ) ) );
		$templates = Messages::templates();

		// Act & Assert.
		$this->assertContains( 'label_too_long', $expected );
		$this->assertContains( 'description_too_long', $expected );
		foreach ( $expected as $code ) {
			$this->assertArrayHasKey( $code, $templates );
		}
	}

	// endregion templates

	/**
	 * Gives each code to the test.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_codes(): array {
		$cases = array();
		foreach ( Messages::CODES as $code ) {
			$cases[ $code ] = array( $code );
		}
		return $cases;
	}
}

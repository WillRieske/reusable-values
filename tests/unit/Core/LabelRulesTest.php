<?php
/**
 * Tests for the rules of a label and a description.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReusableValues\Core\LabelRules;

/**
 * Checks the one rule that the registry, the store and the form share.
 */
final class LabelRulesTest extends TestCase {

	// region refusal

	/**
	 * When a label or description is checked, refusal should give the code of the first rule it breaks, or null.
	 *
	 * Method under test: {@see LabelRules::refusal()}
	 *
	 * @param string      $field    `label` or `description`.
	 * @param string      $text     The text as typed.
	 * @param string|null $expected The code, or null for text that is accepted.
	 */
	#[DataProvider( 'provide_texts' )]
	public function test_refusal_judges_the_trimmed_text( string $field, string $text, ?string $expected ): void {
		// Arrange & Act.
		$actual = LabelRules::refusal( $field, $text );

		// Assert.
		$this->assertSame( $expected, $actual );
	}

	/**
	 * Gives texts and the refusal each should get.
	 *
	 * @return array<string,array{0:string,1:string,2:?string}>
	 */
	public static function provide_texts(): array {
		return array(
			'a label'                              => array( 'label', 'Phone', null ),
			'a blank label'                        => array( 'label', '', 'label_blank' ),
			'a label of spaces and a no-break one' => array( 'label', " \t\r\n\xc2\xa0", 'label_blank' ),
			'the longest label'                    => array( 'label', str_repeat( 'a', 200 ), null ),
			'a label with space around the limit'  => array( 'label', ' ' . str_repeat( 'a', 200 ) . ' ', null ),
			'a label one too long'                 => array( 'label', str_repeat( 'a', 201 ), 'label_too_long' ),
			'two hundred multibyte characters'     => array( 'label', str_repeat( "\xc3\xa9", 200 ), null ),
			'a description'                        => array( 'description', 'Shown on the contact page.', null ),
			'a blank description'                  => array( 'description', '  ', 'description_blank' ),
			'the longest description'              => array( 'description', str_repeat( 'a', 1000 ), null ),
			'a description one too long'           => array( 'description', str_repeat( 'a', 1001 ), 'description_too_long' ),
			'a label of description length'        => array( 'label', str_repeat( 'a', 1000 ), 'label_too_long' ),
		);
	}

	/**
	 * When a label or description is checked, refusal should agree with the examples file that the browser's tests read too.
	 *
	 * Method under test: {@see LabelRules::refusal()}
	 *
	 * @param string      $field    `label` or `description`.
	 * @param string      $text     The text as typed.
	 * @param string|null $expected The code, or null for text that is accepted.
	 */
	#[DataProvider( 'provide_shared_examples' )]
	public function test_refusal_matches_the_shared_examples( string $field, string $text, ?string $expected ): void {
		// Arrange & Act.
		$actual = LabelRules::refusal( $field, $text );

		// Assert.
		$this->assertSame( $expected, $actual );
	}

	/**
	 * Gives every row of the shared examples, with its text repeated as often as the row says.
	 *
	 * @return array<string,array{0:string,1:string,2:?string}>
	 */
	public static function provide_shared_examples(): array {
		$rows = json_decode( (string) file_get_contents( __DIR__ . '/../../examples/labels.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data = array();
		foreach ( $rows as $index => $row ) {
			$data[ $index . ': ' . $row['field'] . ' ' . mb_substr( (string) json_encode( $row['text'], JSON_UNESCAPED_UNICODE ), 0, 20 ) . ' x' . ( $row['times'] ?? 1 ) ] = array( $row['field'], str_repeat( $row['text'], $row['times'] ?? 1 ), $row['error'] );
		}

		return $data;
	}

	// endregion refusal

	// region clean

	/**
	 * When text is cleaned, clean should give it trimmed when it passes the rule, and null when it does not.
	 *
	 * Method under test: {@see LabelRules::clean()}
	 */
	public function test_clean_gives_trimmed_text_or_null(): void {
		// Arrange & Act & Assert.
		$this->assertSame( 'Phone', LabelRules::clean( 'label', "  Phone\xc2\xa0" ) );
		$this->assertNull( LabelRules::clean( 'label', ' ' ) );
		$this->assertNull( LabelRules::clean( 'label', str_repeat( 'a', 201 ) ) );
		$this->assertSame( str_repeat( 'a', 1000 ), LabelRules::clean( 'description', str_repeat( 'a', 1000 ) ) );
	}

	// endregion clean

	// region maxLength

	/**
	 * When the longest length is asked for, maxLength should give 200 for a label and 1,000 for a description.
	 *
	 * Method under test: {@see LabelRules::maxLength()}
	 */
	public function test_max_length_of_each_field(): void {
		// Arrange & Act & Assert.
		$this->assertSame( 200, LabelRules::maxLength( 'label' ) );
		$this->assertSame( 1000, LabelRules::maxLength( 'description' ) );
	}

	// endregion maxLength
}

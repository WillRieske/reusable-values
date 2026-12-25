<?php
/**
 * The rules for a label and a description.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Every value has a label and a description. The registry, the value store and the edit form all judge them here, so that a registration the registry accepts is never one the store refuses.
 */
final class LabelRules {

	/**
	 * The most characters of a label.
	 */
	public const LABEL_LENGTH = 200;

	/**
	 * The most characters of a description.
	 */
	public const DESCRIPTION_LENGTH = 1000;

	/**
	 * Gives the most characters a field may have.
	 *
	 * @param string $field `label` or `description`.
	 */
	public static function maxLength( string $field ): int {
		return 'label' === $field ? self::LABEL_LENGTH : self::DESCRIPTION_LENGTH;
	}

	/**
	 * Gives the code of the first rule the text breaks, judging it trimmed and counting each line break (CRLF, CR or LF) as one character: `label_blank`, `label_too_long`, `description_blank` or `description_too_long`.
	 *
	 * @param string $field `label` or `description`.
	 * @param string $text  The text as typed.
	 * @return string|null Null when the text is accepted.
	 */
	public static function refusal( string $field, string $text ): ?string {
		$text = Validator::trim( $text );
		if ( '' === $text ) {
			return $field . '_blank';
		}
		// A browser counts a line break as one character, though it posts it as two: count it as one here too.
		$counted = (string) preg_replace( '/\r\n?/', "\n", $text );
		if ( mb_strlen( $counted, 'UTF-8' ) > self::maxLength( $field ) ) {
			return $field . '_too_long';
		}

		return null;
	}

	/**
	 * Gives the text trimmed, or null when it breaks a rule.
	 *
	 * @param string $field `label` or `description`.
	 * @param string $text  The text as typed.
	 */
	public static function clean( string $field, string $text ): ?string {
		return null === self::refusal( $field, $text ) ? Validator::trim( $text ) : null;
	}
}

<?php
/**
 * The rule that keeps a spreadsheet from running a cell as a formula.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Makes text safe to put in one cell of a CSV file.
 */
final class CsvCell {

	/**
	 * Gives the text with an apostrophe in front when a spreadsheet could run it as a formula.
	 *
	 * Text that starts with `=`, `+`, `-`, `@`, a tab or a line break is changed. The one exception is a plain negative
	 * number such as `-5` or `-5.25`, which people read as a number and a spreadsheet cannot run.
	 *
	 * @param string $text The cell's text.
	 */
	public static function safe( string $text ): string {
		if ( 1 !== preg_match( '/\A[=+\-@\t\r\n]/', $text ) ) {
			return $text;
		}
		if ( 1 === preg_match( '/\A-\d+(\.\d+)?\z/', $text ) ) {
			return $text;
		}

		return "'" . $text;
	}
}

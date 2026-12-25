<?php
/**
 * What the core needs from whatever removes disallowed HTML.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Removes the HTML that formatted text may not hold. WordPress supplies the real one.
 */
interface HtmlCleaner {

	/**
	 * Gives the text with every disallowed tag and attribute removed.
	 *
	 * @param string $html What was typed.
	 */
	public function clean( string $html ): string;

	/**
	 * Says whether cleaning takes anything out. False when it changes only spelling, such as & to &amp;.
	 *
	 * @param string $html What was typed.
	 */
	public function removesAnything( string $html ): bool;
}

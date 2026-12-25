<?php
/**
 * One tab of the plugin's admin page.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * What the page needs from a tab: how to find it, whether to show it, which posted actions it handles, and how to handle and print it.
 */
interface Tab {

	/**
	 * Gives the tab's slug, which is the `tab` value in its address.
	 */
	public function slug(): string;

	/**
	 * Gives the tab's title, translated.
	 */
	public function title(): string;

	/**
	 * Tells whether the current person may see the tab.
	 */
	public function isVisible(): bool;

	/**
	 * Gives the posted actions the tab handles, that is the values of the `rv_action` field.
	 *
	 * @return list<string>
	 */
	public function actions(): array;

	/**
	 * Handles the request before anything is printed: it checks the permission and the token of a posted action, saves, and redirects.
	 */
	public function handle(): void;

	/**
	 * Prints the tab.
	 */
	public function render(): void;
}

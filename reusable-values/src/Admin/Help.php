<?php
/**
 * The help tab's text.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The short version of docs/user-guide.md. Each section here has a heading with the same title in the guide, and a test keeps the two lists equal.
 */
final class Help {

	/**
	 * The sections' slugs and their English titles. The guide's second-level headings are these titles, in this order.
	 *
	 * @var array<string,string>
	 */
	public const TITLES = array(
		'what-this-page-does'            => 'What this page does',
		'adding-a-value'                 => 'Adding a value',
		'placing-a-value-on-a-page'      => 'Placing a value on a page',
		'restoring-an-earlier-value'     => 'Restoring an earlier value',
		'deleting-a-value'               => 'Deleting a value',
		'woocommerce-prices-and-coupons' => 'WooCommerce prices and coupons',
		'backups'                        => 'Backups',
		'what-the-history-cannot-see'    => 'What the history cannot see',
	);

	/**
	 * Gives the sections, translated, in the order of {@see self::TITLES}.
	 *
	 * @return array<string,array{title:string,html:string}> Slug to title and HTML.
	 */
	public static function sections(): array {
		$titles = array(
			'what-this-page-does'            => __( 'What this page does', 'reusable-values' ),
			'adding-a-value'                 => __( 'Adding a value', 'reusable-values' ),
			'placing-a-value-on-a-page'      => __( 'Placing a value on a page', 'reusable-values' ),
			'restoring-an-earlier-value'     => __( 'Restoring an earlier value', 'reusable-values' ),
			'deleting-a-value'               => __( 'Deleting a value', 'reusable-values' ),
			'woocommerce-prices-and-coupons' => __( 'WooCommerce prices and coupons', 'reusable-values' ),
			'backups'                        => __( 'Backups', 'reusable-values' ),
			'what-the-history-cannot-see'    => __( 'What the history cannot see', 'reusable-values' ),
		);
		$html   = array(
			'what-this-page-does'            => self::overview(),
			'adding-a-value'                 => self::adding(),
			'placing-a-value-on-a-page'      => self::placing(),
			'restoring-an-earlier-value'     => self::restoring(),
			'deleting-a-value'               => self::deleting(),
			'woocommerce-prices-and-coupons' => self::woocommerce(),
			'backups'                        => self::backups(),
			'what-the-history-cannot-see'    => self::limits(),
		);

		$sections = array();
		foreach ( $titles as $slug => $title ) {
			$sections[ $slug ] = array(
				'title' => $title,
				'html'  => $html[ $slug ],
			);
		}

		return $sections;
	}

	/**
	 * Gives the sentence about what the usage search covers. The edit screen and the delete popup repeat it.
	 */
	public static function searchLimits(): string {
		return __( 'The search covers post content and excerpts of public content types, synced patterns, block theme templates and template parts, and text and block widgets. It cannot see shortcodes in theme settings or encoded page-builder fields.', 'reusable-values' );
	}

	/**
	 * What the page does.
	 */
	private static function overview(): string {
		return '<p>' . __( 'Reusable Values keeps text and numbers that you use in more than one place, such as a phone number or a price. Change a value here and every page that shows it changes too.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'Every change is kept in a permanent history: what changed, when, who changed it, and the reason they gave.', 'reusable-values' ) . '</p>';
	}

	/**
	 * Adding a value.
	 */
	private static function adding(): string {
		return '<ol><li>' . __( 'Choose Add value. Give the value a name and choose its type, then choose Show fields.', 'reusable-values' ) . '</li>'
			. '<li>' . __( 'Type the value, a label that people will recognize (up to 200 characters), and a description that says what it is for (up to 1,000 characters). Limits are optional. A red asterisk marks each field you must fill in, and the text beside the save button names the ones still needed.', 'reusable-values' ) . '</li>'
			. '<li>' . __( 'Choose the save button. If a field is wrong, the message sits beside it and says what is accepted.', 'reusable-values' ) . '</li></ol>'
			. '<p>' . __( 'A name uses lowercase letters, digits and hyphens, starts with a letter, and has at most 64 characters. The name and the type cannot be changed later. To change either, add a new value.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'Input is refused, never silently corrected, with two exceptions: spaces around a value are trimmed, and formatted text has disallowed HTML removed. If anything was removed, you see the result and save again to accept it.', 'reusable-values' ) . '</p>';
	}

	/**
	 * Placing a value on a page, with every shortcode.
	 */
	private static function placing(): string {
		return '<p>' . __( 'Use the Copy shortcode button in the list, and paste the shortcode where the value should appear.', 'reusable-values' ) . '</p>'
			. '<ul>'
			. '<li><code>[reusable_value name="processing-days"]</code> ' . __( 'shows a value. Email and web link values show as plain text, or as a link with link="yes" and an optional text="...".', 'reusable-values' ) . '</li>'
			. '<li><code>[reusable_value name="processing-days" range_below="2"]</code> ' . __( 'shows a whole number as a range that ends at it, such as 3–5. If the range cannot be made, the plain value is shown, and people who can manage values see a short warning.', 'reusable-values' ) . '</li>'
			. '<li><code>[reusable_product_price id="123"]</code> ' . __( 'shows a product\'s price. Add show="regular" or show="sale" for those prices.', 'reusable-values' ) . '</li>'
			. '<li><code>[reusable_coupon_discount id="456"]</code> ' . __( 'shows a coupon\'s discount, such as 20% or $20.', 'reusable-values' ) . '</li>'
			. '</ul>'
			. '<p>' . __( 'An unknown name shows nothing to visitors. People who can manage values see a short warning in its place. Formatted text may contain other [reusable_value] shortcodes. No other shortcode in it runs.', 'reusable-values' ) . '</p>'
			. '<p><strong>' . __( 'Where it works.', 'reusable-values' ) . '</strong> ' . __( 'It works in classic and block-editor text, headings, lists, tables and links, WPBakery text blocks and raw HTML, product descriptions and short descriptions, and text and block widgets.', 'reusable-values' ) . '</p>'
			. '<p><strong>' . __( 'Where it does not work.', 'reusable-values' ) . '</strong> ' . __( 'It doesn\'t work in WPBakery heading and button fields, page titles, menu labels or written excerpts. In a WPBakery heading field the square brackets also damage the heading. Put the text in a text block instead.', 'reusable-values' ) . '</p>';
	}

	/**
	 * Restoring an earlier value.
	 */
	private static function restoring(): string {
		return '<p>' . __( 'Open the History tab, or the history at the bottom of a value\'s own screen, and find the entry that holds the value you want back. Choose Restore this value, check the current value and the value to restore, and any other fields the page lists, add a reason if you like, and confirm. The restore is saved as a new entry, so nothing in the history is erased.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'A value that was deleted comes back the same way: its entries offer Bring back instead, and the value returns with all its fields from that time. If someone changed the type directly in the database, restoring puts the type back too. The entry that records a deletion, and entries about other fields, products and coupons, have no button.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'The History tab can be narrowed by source, item, kind of change, person (or the system) and dates, 50 entries at a time, newest first. Choose Download CSV to save the entries that match the filters. The file contains the names of users, so store it privately. It is built whole before it is sent: if the history cannot be read, or the server has no room to keep the file, no file is sent. The entries of one backup restore share a link that shows only that restore. An entry whose kind of change or route this version does not know shows as Unknown. The tab shows only what you may see: product and coupon entries need WooCommerce\'s own permission too.', 'reusable-values' ) . '</p>';
	}

	/**
	 * Deleting a value.
	 */
	private static function deleting(): string {
		return '<p>' . __( 'Delete always opens a confirmation window. It shows the label, the name and the current value, and says that the history is kept and that the value can be brought back from there. The buttons are Delete value and Cancel.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'For a value that is in use or required by a plugin, Delete is disabled and the reason is shown beside it. The server checks again when the deletion arrives.', 'reusable-values' ) . '</p>'
			. '<p>' . self::searchLimits() . '</p>';
	}

	/**
	 * WooCommerce prices and coupons.
	 */
	private static function woocommerce(): string {
		return '<p>' . __( 'When WooCommerce is active, the WooCommerce tab lists product, variation and coupon rows with their live values, 100 at a time. You can search by name or by exact number. People who also have WooCommerce\'s own permission see it. There is no editing or restoring there: change prices and coupons in WooCommerce, which keeps one place in charge of what customers pay. The History tab shows what they were.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'Changes that WooCommerce did not announce, such as an edit made directly in the database, are found by a check that runs in the background when you open the page. The tab says when the last check finished. If the check records something, a link offers to reload the page so that the new entries show. If it cannot finish, the page says so and you open the page again to retry. The History tab shows such an entry with the time of the previous check, and never guesses who made the change.', 'reusable-values' ) . '</p>'
			. '<ul><li>' . __( 'Prices follow the store\'s currency and tax display settings, with zero cents left out: $995, not $995.00. A variable product shows its lowest and highest prices.', 'reusable-values' ) . '</li>'
			. '<li>' . __( 'show="sale" shows nothing for a product with no sale price, or whose sale isn\'t on, because customers don\'t pay that price.', 'reusable-values' ) . '</li>'
			. '<li>' . __( 'Only published products and coupons are shown. A shortcode never shows a coupon\'s code. Only this tab shows it, to people who can manage WooCommerce.', 'reusable-values' ) . '</li></ul>';
	}

	/**
	 * Backups.
	 */
	private static function backups(): string {
		return '<p>' . __( 'Database backups include everything, because values and history are ordinary database tables. They are the only way to restore the history itself. The Backup tab adds a file of the values that you can download and restore from.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'Download the backup file saves every value with its type, limits, label and description, the whole history that you may see, and the current WooCommerce values. Coupon codes are not in it. The file contains the names of users, so store it privately. It is built whole before it is sent, so a long history takes a while, and if any part cannot be read, or the server has no room to keep the file, no file is sent.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'To restore, choose a file you downloaded here and choose Show the preview. The preview says for each value whether it would be added or changed, is the same as on the site, or cannot be restored, with the reason, and a value that would be added shows its type and limits too. Nothing changes until you check the values and choose Restore the checked values, and then all of them succeed together or none do. Required values and values that would contain each other start unchecked. A file that stops before its end, or that was reformatted by hand and is too big for the memory of the server, is refused with a message. Values the file lacks are left alone, and the history and WooCommerce values in the file are never imported.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'A preview is kept for one hour and can be used once. If any value changed after the preview was made, nothing is restored: you see a new preview and restore again.', 'reusable-values' ) . '</p>';
	}

	/**
	 * What the history cannot see.
	 */
	private static function limits(): string {
		return '<p>' . __( 'Another plugin\'s code, or anyone with database access, can change the plugin\'s tables directly. That cannot be prevented, so it is detected: a change made directly to a value is noticed only when this page is opened or the value is saved. It is then recorded as an outside change, and administrators see a notice until one of them dismisses it.', 'reusable-values' ) . '</p>'
			. '<p>' . __( 'Someone with database access can also edit the history itself. This finds accidents and careless code. It does not stop someone who edits the history table to match.', 'reusable-values' ) . '</p>';
	}
}

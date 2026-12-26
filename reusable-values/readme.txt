=== Reusable Values ===
Tags: shortcode, values, history, woocommerce, audit
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Text and numbers used in more than one place. Change them once and they change everywhere, with a permanent history.

== Description ==

Reusable Values keeps typed values, such as a phone number, a delivery time or a price, and shows them with a shortcode. Change a value once and every page that shows it changes.

Every change is kept in a permanent history: what changed, when, who changed it, and the reason they gave. An earlier value can be restored from the history, and a deleted value can be brought back. When WooCommerce is active, product and variation prices and coupon discounts are recorded in the same history. The plugin never changes them.

* Six types: whole number, number range, short text, formatted text, email and web link.
* Shortcodes: `[reusable_value]`, `[reusable_product_price]` and `[reusable_coupon_discount]`.
* A backup file of the values, with a preview before anything is restored.
* Other plugins can register required values with `reusable_values_register()` and read them with `reusable_values_get()`.
* The action `reusable_values_changed` tells other code when values change, for example to clear a page cache.

== Installation ==

1. Copy the `reusable-values` folder into `wp-content/plugins/`.
2. Activate the plugin. Administrators get the permission `manage_reusable_values`.
3. Open **Reusable Values** in the admin menu. The **Help** tab explains each screen.

Deactivating or deleting the plugin keeps its three database tables, so the history cannot be lost by accident.

== Frequently Asked Questions ==

= Does it need WooCommerce? =

No. Without WooCommerce, the WooCommerce tab and the history of prices are not shown.

= Can the history be edited or erased? =

No. Entries are never edited or deleted from the admin page. Someone with database access can change the tables, and the plugin notices a change made to a value that way and records it.

= What personal data does it keep? =

The ID and display name of each person who changes a value, saved with the history entry. The entries are included in WordPress's personal data export. An erasure request keeps them as an audit record.

== Changelog ==

= 0.1.1 =
* Fixed: on the Reusable Values page, the buttons in the tables no longer run past the edge of their column.
* Fixed: the Add value button no longer sits out of line with the controls beside it.

= 0.1.0 =
* First version.

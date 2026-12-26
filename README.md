# Reusable Values

A WordPress plugin for text and numbers that a site uses in more than one place, such as a phone
number, a delivery time or a price. Change a value once and every page that shows it changes. Every
change is kept in a permanent history: what changed, when, who changed it, and the reason they gave.
WooCommerce prices and coupons are recorded in the same history.

## What it does

- Stores typed values: whole numbers, number ranges, short text, formatted text, email addresses and
  web links. Each type has its own rules, and input is refused rather than silently corrected.
- Shows a value anywhere shortcodes work, with the `[reusable_value]` shortcode.
- Keeps a history of every change that cannot be edited or deleted from the admin page, with
  restoring an earlier value, bringing back a deleted one, filtering, and a CSV download.
- Records WooCommerce product and variation prices, sale dates and status, and coupon discounts,
  and shows them in the same history. It never changes them.
- Downloads a backup file of the values and restores from one, after a preview.
- Lets other plugins register required values and read them from code.
- Takes part in WordPress's personal data export and erasure tools, because the history keeps user
  display names.

User instructions are in [`docs/user-guide.md`](docs/user-guide.md) and in the **Help** tab of the
**Reusable Values** admin page.

## Requirements

- PHP 8.2 or later
- WordPress 6.8 or later
- MySQL or MariaDB with InnoDB tables
- WooCommerce is optional. Without it, the WooCommerce tab and the history of prices are not shown.

## Installing

The plugin is the folder `reusable-values/`. Copy it, unchanged, into `wp-content/plugins/` and
activate it. A site's own needs go in a separate small plugin (see [Site plugins](#site-plugins)),
never in the copy.

The permission to manage values is `manage_reusable_values`. It is given to administrators when the
plugin is activated, and a site plugin can give it to other roles.

Deactivating or deleting the plugin keeps its three database tables, so the history cannot be lost by
accident. The user guide says how to remove them on purpose.

## How to use

The pictures show a made-up shop. The [user guide](docs/user-guide.md) covers every screen in full.

### 1. See your values

Open **Reusable Values** in the admin menu. The **Values** tab lists each value with its type, who last
changed it and when. A value tagged **Required** is one that a plugin's code depends on.

![The Values tab: five values, each with its type, last change and a Copy shortcode button.](docs/images/values.png)

### 2. Add a value

Choose **Add value**, enter a name and a type, and choose **Show fields**. Fill in the fields marked with
a red asterisk. Until they are all filled in, the text beside the **Add value** button names the ones still
needed.

![The Add a value form for a number range. Beside the disabled Add value button it says that the description is still needed.](docs/images/add-value.png)

### 3. Put it on a page

Choose **Copy shortcode** beside the value, then paste the shortcode where the value should appear.

The block editor gives a pasted shortcode a block of its own, which splits a sentence in two. To put a value
inside a sentence, type the shortcode there, or open the editor's **⋮** menu, choose **Code editor**, and
paste it into the page's source, as shown here.

![The code editor of a page, with shortcodes inside its paragraphs.](docs/images/page-source.png)

Visitors see the values. When you change one, every page that shows it changes too.

![The same page as visitors see it, with a number, a range, a phone number and an email link in place of the shortcodes.](docs/images/page-result.png)

### 4. See what changed, and undo it

The **History** tab lists every change, newest first: the old and new value, who made the change and how,
and the reason they gave. Besides edits on this page, it records WooCommerce prices and coupons, restores
from a backup file, updates by a plugin's code, and changes made directly in the database. To go back,
choose **Restore this value** beside the entry that holds the value you want.

![The History tab, with edits, restores, WooCommerce price and coupon changes, an update by plugin code and changes made outside the plugin.](docs/images/history.png)

## Shortcodes

| Shortcode | Shows |
|---|---|
| `[reusable_value name="processing-days"]` | The value. Email and web link values can be shown as a link with `link="yes"` and an optional `text="..."`. |
| `[reusable_value name="processing-days" range_below="2"]` | A whole number as a range that ends at it, such as `3–5`. |
| `[reusable_product_price id="123"]` | A WooCommerce product's price. Add `show="regular"` or `show="sale"` for those prices. |
| `[reusable_coupon_discount id="456"]` | A WooCommerce coupon's discount, such as `20%` or `$20`. |

An unknown name shows nothing to visitors. People who can manage values see a short warning in its
place.

## Using values from code

Register a required value on the `reusable_values_init` action, then read it. A site plugin must also
work when this plugin is switched off, so it checks that the functions exist and uses its own default:

```php
add_action(
	'reusable_values_init',
	static function (): void {
		if ( ! function_exists( 'reusable_values_register' ) ) {
			return;
		}
		reusable_values_register(
			'order-limit',
			array(
				'type'        => 'whole-number',
				'default'     => 10,
				'min'         => 1,
				'max'         => 100,
				'label'       => 'Order limit',
				'description' => 'The most of one item that an order may have.',
			)
		);
	}
);

$limit = function_exists( 'reusable_values_get' )
	? reusable_values_get( 'order-limit' )
	: 10;
```

- `reusable_values_register( string $name, array $args ): bool` registers a value. Call it only from
  a callback on the `reusable_values_init` action, which runs on every request during `init`. At any
  other time it fails with a developer warning and returns `false`.
- `reusable_values_get( string $name )` reads a value as PHP data: an integer for a whole number, a
  list of two integers for a range, and a string for the rest. A registered value that is missing or
  unusable gives its registered default. A name that is neither registered nor stored gives `null`.
  Call it on or after `init` at priority 5, when the registrations are known. A call before then
  gives a developer warning, and a registered value with no row gives `null` instead of its default.
- Registering never overwrites a stored value. The value is a required value while the registering
  plugin is active, and cannot be deleted.

### The `reusable_values_changed` action

`reusable_values_changed` runs once at the end of any request that recorded changes, from values or
from WooCommerce, after they are saved. It gets a list of changes. Each change is an array with the
keys `source` (`value`, `product`, `variation` or `coupon`), `item` (a value's name, or a post's ID
as text), `field`, `old`, `new` (text, or `null` for none) and `change_type`. A site plugin can use it
to clear a page cache:

```php
add_action(
	'reusable_values_changed',
	static function ( array $changes ): void {
		// Clear the page cache here.
	}
);
```

## Site plugins

A site copies a tagged release of this plugin unchanged. A small plugin for the site can:

- register required values and read them in place of constants in code
- give the permission `manage_reusable_values` to more roles
- clear the site's page cache when `reusable_values_changed` runs

This repository contains no site's name, values or rules.

## The error log

When a save fails, or a read or a WooCommerce save cannot be completed, the plugin writes one line to PHP's error log: the tag `reusable_values`, a space, and a JSON object with an `event` and what it concerns. The events and their meanings are listed in the constant `ReusableValues\Log::EVENTS`. A save that was stopped because another plugin had a database transaction open is logged as `lock_failed` with the reason `transaction_open`.

## Privacy

The history stores the ID and display name of the person who made each change. The entries are part of
WordPress's personal data export. An erasure request removes nothing and says that the entries are
kept as an audit record. Suggested text for a site's privacy policy is added to WordPress's privacy
policy guide. The history stores no email address, so entries of an account that was deleted cannot
be found by its address.

## Development

The development tools run in Docker, so the host needs no PHP. From the repository's root:

```bash
docker compose run --rm -T php composer install --no-interaction --no-progress
docker compose run --rm -T php composer check
node --test tests/js/validation.test.js tests/js/admin.test.js tests/js/catch-up.test.js
```

`vendor` is a Docker volume, so it is empty on a clean clone: run `composer install` first.

Install the commit hooks once with `pre-commit install`.

`composer check` runs the coding standard (phpcs), static analysis (phpstan) and the unit and fitness tests.
Phpcs and phpstan keep their results in `.check-cache/` and check again only what changed, so the first run
takes minutes and later ones much less. A run that is stopped keeps no results, so if a commit runs out of time,
run `composer check` once by itself first. PHPStan also keeps the files it has parsed in a Docker volume. To start
from nothing, delete the files in `.check-cache/`, but keep the folder and its `.gitignore`, and run
`docker volume rm reusable-values-dev_phpstan`.

### A site to try things on

This makes a throwaway WordPress site with WooCommerce at `http://localhost:8095/wp-admin` (user `admin`,
password `password`), which runs the plugin from your working copy:

```bash
docker compose up -d --wait wordpress
docker compose run --rm -T cli sh /app/docker/setup.sh
```

What you add there stays until you remove the site with `docker compose down -v`. The tests never touch it.

### The integration and browser tests

These tests empty the site they run on, so they have their own, at `http://localhost:8096`. The settings in
`docker/test.env` select it. It has its own `vendor` volume too, so it needs its own `composer install`:

```bash
docker compose --env-file docker/test.env run --rm -T php composer install --no-interaction --no-progress
docker compose --env-file docker/test.env up -d --wait wordpress
docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/setup.sh
docker compose --env-file docker/test.env run --rm -T cli php /app/vendor/bin/phpunit -c /app/phpunit.integration.xml.dist
docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/run-without-woocommerce.sh
```

The last command runs the same suite with WooCommerce deactivated. To remove the test site, run
`docker compose --env-file docker/test.env down -v`. Without `--env-file docker/test.env`, the
tests refuse to run. Commits run the checks through pre-commit hooks, and the integration suite runs before
a push, so set the test site up before your first push.

The browser tests drive the test site with Playwright and Chromium. They run
on the host, one at a time, because they share the site. Set the site up first, close any browser page
that is open on it, and then:

```bash
npm ci
npx playwright install chromium
npx playwright test
```

Each test starts by running `tests/browser/scripts/reset.php` in the `cli` container, which empties the
plugin's tables and removes the test posts. The tests need WooCommerce, so they do not run against the
site without it. The integration suite and the browser tests must not run at the same time.

## License

GPL-2.0-or-later. See [`LICENSE`](LICENSE).

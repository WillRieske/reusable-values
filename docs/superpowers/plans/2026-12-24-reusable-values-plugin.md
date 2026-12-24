# Reusable Values Plugin Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Spec:** `2026-12-23-reusable-values-design.md`

**Goal:** Build the WordPress plugin that stores typed reusable values, shows them through shortcodes, and keeps a permanent history of every change, including WooCommerce prices and coupons.

**Architecture:** A pure PHP core (types, limits, validation, inclusion, differences) with no WordPress calls. Around it, thin adapters: a locked InnoDB store that saves each change with its history entry, a reader and registry for other plugins, shortcodes, an isolated WooCommerce source, and an admin page. Browser validation repeats the core's rules, and one shared examples file tests both.

**Tech Stack:** PHP 8.2+, WordPress 6.8+, optional WooCommerce, MariaDB/MySQL InnoDB, plain JavaScript (no build step), PHPUnit 11, PHPStan, PHPCS (WPCS 3), Node's test runner, Playwright, Docker Compose.

## Global Constraints

- PHP 8.2 or later, WordPress 6.8 or later. WooCommerce is optional: nothing outside `src/WooCommerce/` may call it.
- `src/Core/` calls no WordPress function and uses no class outside `ReusableValues\Core`.
- The plugin is the folder `reusable-values/`, copied unchanged by sites. Development files stay outside it.
- Namespace `ReusableValues\`, PSR-4 from `reusable-values/src/`. Every PHP file starts with `declare( strict_types=1 );`, and every file that WordPress could reach directly has `defined( 'ABSPATH' ) || exit;` (core files are exempt: they only declare classes).
- Text domain `reusable-values`. Every visible string is translatable and in American English.
- Permission `manage_reusable_values`. Every write checks it and a nonce. WooCommerce data also needs `manage_woocommerce`.
- Tables `{prefix}reusable_values`, `{prefix}reusable_values_history`, `{prefix}reusable_values_items`, all explicitly InnoDB and utf8mb4. History entries are never edited or deleted. The one exception is inside the transaction that creates them, to set the restore number.
- A failure in this plugin never blocks a WooCommerce save.
- No site's name, values or rules appear anywhere in the repository.
- Never bump the version or create a tag. The header says `0.1.0` from the start; the release happens after review.
- License header: GPL-2.0-or-later.
- Follow `~/.claude/development-methodology.md` § Conventions, including *Unit test style*: a doc comment "When …, the method should …" with `Method under test: {@see Class::method()}`, `// region methodName` / `// endregion` groups, `// Arrange`, `// Act`, `// Assert` sections, and data providers for tests that differ only by values.
- Commits use conventional-commit messages with no attribution lines. Stage and commit in separate commands.

## Decisions made in this plan

The spec leaves these open. Each is the simplest rule that keeps its promises.

1. **Ranges are stored as JSON** (`[8,10]`), because `-3-5` can't be split reliably. People see `8–10`.
2. **Whole numbers** have at most 15 digits, so PHP and JavaScript agree on them. `007` and `-0` are refused, because accepting them would mean changing what was typed.
3. **Write order** of the five fields is type, limits, label, description, value. The value comes last, so replaying the history up to a value entry gives the complete state at that time.
4. **One extra lock row, `value:*`,** is taken by every write to this plugin's own values, before the item rows. Without it, two people could save A containing B and B containing A at the same moment.
5. **WooCommerce's own open transaction** is respected. Starting ours would commit theirs, so while one is open the plugin keeps old values in memory instead of locking.
6. **Square brackets in output are encoded** (`&#91;`), so a value can never cause another plugin's shortcode to run when a page builder processes content twice.
7. **A formatted value of one paragraph is shown without its `<p>`,** so it can sit inside a sentence.
8. **`show="sale"` shows a sale price only while the sale is on.** A price for a sale that hasn't started isn't what customers pay. This narrows the spec's wording, and Task 9 updates the spec.
9. **Restoring a backup is refused if any value changed since the preview,** found by comparing the latest value-history ID.

10. **A save that finds the same text again after removing disallowed HTML is accepted.** Changes of spelling only, such as `&` to `&amp;`, don't count as removal.

## File structure

```text
reusable-values/                     the plugin; everything a site copies
  reusable-values.php                header, constants, autoloader, start
  functions.php                      the two public functions
  src/Core/                          pure rules
  src/Store/                         Db, Schema, History, ValueStore, records
  src/Registry/                      Registration, Registry, Reader, Sync
  src/Shortcode/                     ValueRenderer, ValueShortcode
  src/Source/                        Source interface, Item, ItemState
  src/WooCommerce/                   WooCommerceSource, Recorder, CatchUp, shortcodes
  src/Usage/                         UsageSearch
  src/Backup/                        Exporter, BackupFile, RestorePreview
  src/Admin/                         page, tabs, forms, notices, help
  src/Privacy.php  src/Plugin.php  src/Access.php  src/Messages.php  src/ChangeLog.php
  assets/validation.js  assets/admin.js  assets/admin.css
docker/                              throwaway development site
tests/unit  tests/fitness  tests/integration  tests/js  tests/browser
tests/examples/validation.json       shared by PHP and JavaScript
docs/staff-guide.md  README.md
```

---

### Task 1: Tooling, development site and plugin skeleton

**Files:**

- Create: `.gitattributes`
- Create: `.gitignore`
- Create: `.gitlint`
- Create: `.markdownlint-cli2.jsonc`
- Create: `.pre-commit-config.yaml`
- Create: `.claude/gate.json`
- Create: `.github/workflows/ci.yml`
- Create: `composer.json`
- Create: `phpcs.xml.dist`
- Create: `phpstan.neon.dist`
- Create: `phpunit.xml.dist`
- Create: `phpunit.integration.xml.dist`
- Create: `compose.yaml`
- Create: `docker/tools/Dockerfile`
- Create: `docker/setup.sh`
- Create: `reusable-values/reusable-values.php`
- Create: `reusable-values/src/Plugin.php`
- Test: `tests/bootstrap.php`
- Test: `tests/fitness/BoundariesTest.php`
- Test: `tests/integration/bootstrap.php`
- Test: `tests/integration/IntegrationTestCase.php`
- Test: `tests/integration/PluginLoadsTest.php`

**Interfaces:**

- Consumes: nothing.
- Produces: `ReusableValues\Plugin::boot( string $file ): void`; constants `REUSABLE_VALUES_FILE`, `REUSABLE_VALUES_VERSION`; test base class `ReusableValues\Tests\Integration\IntegrationTestCase` with `runWp( string $script, array $args = [], array $env = [] ): string`, `startWp( … )` (returns a process handle), `finishWp( $handle ): string`, `asManager(): int` and `asVisitor(): void`; the commands below, used by every later task.

Commands (run from the repository root):

```bash
docker compose run --rm -T php composer check      # phpcs, phpstan, unit and fitness tests
docker compose run --rm -T cli sh /app/docker/setup.sh   # once: install the test site
docker compose run --rm -T cli php /app/vendor/bin/phpunit -c /app/phpunit.integration.xml.dist [--filter X]
node --test tests/js/
```

- [ ] **Step 1: Copy the shared configuration.** Copy `.gitlint` and the pre-commit base, gitlint, markdownlint and gitleaks hooks from the reference project (read-only; copy nothing that names that site). `.gitattributes` is `* text=auto eol=lf`. `.gitignore` lists `vendor/`, `node_modules/`, `test-results/`, `playwright-report/`. `.markdownlint-cli2.jsonc` uses the reference project's config plus `"MD024": {"siblings_only": true}`, ignoring `vendor/**`, `node_modules/**`, `reviews/**`, `.claude/**`. `.claude/gate.json` is `{"lint": [["pre-commit", "run", "--all-files"]]}`.

  Local hooks in `.pre-commit-config.yaml`: `php` (`docker compose run --rm -T php composer check`, types php/json/xml/yaml), `js` (`node --test tests/js/`, files `^(tests/(js|examples)|reusable-values/assets)/`), and, with `stages: [pre-push]`, `integration` (the third command above). All use `language: system` and `pass_filenames: false`. Set `default_install_hook_types: [pre-commit, commit-msg, pre-push]`.

- [ ] **Step 2: Write the containers.** `docker/tools/Dockerfile` is the reference project's, on `php:8.2-cli-alpine`, so checks run on the oldest supported PHP. `compose.yaml`:

```yaml
# A throwaway site for development and tests. It holds no real data: remove it with
# `docker compose down -v` and create it again with docker/setup.sh.
name: reusable-values-dev
services:
  db:
    image: mariadb:10.11.19
    environment: {MYSQL_ROOT_PASSWORD: root, MYSQL_DATABASE: wordpress, MYSQL_USER: wordpress, MYSQL_PASSWORD: wordpress}
    healthcheck: {test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"], interval: 3s, retries: 40}
  wordpress:
    image: wordpress:7.1.2-php8.4-apache
    depends_on: {db: {condition: service_healthy}}
    environment: &env
      WORDPRESS_DB_HOST: db
      WORDPRESS_DB_NAME: wordpress
      WORDPRESS_DB_USER: wordpress
      WORDPRESS_DB_PASSWORD: wordpress
      WORDPRESS_CONFIG_EXTRA: "define('WP_DEBUG', true); define('WP_DEBUG_DISPLAY', false); define('WP_DEBUG_LOG', '/tmp/wp-debug.log'); define('DISABLE_WP_CRON', true); define('AUTOMATIC_UPDATER_DISABLED', true);"
    ports: ["127.0.0.1:8095:80"]
    volumes: &volumes
      - wp:/var/www/html
      - ./reusable-values:/var/www/html/wp-content/plugins/reusable-values:ro
    healthcheck: {test: ["CMD", "test", "-f", "/var/www/html/wp-config.php"], interval: 2s, retries: 60}
  cli:
    image: wordpress:cli-2.12.0-php8.4
    user: root
    entrypoint: []
    profiles: [tools]
    depends_on: {wordpress: {condition: service_healthy}}
    environment: *env
    volumes:
      - wp:/var/www/html
      - ./reusable-values:/var/www/html/wp-content/plugins/reusable-values:ro
      - .:/app
      - vendor:/app/vendor
    working_dir: /var/www/html
  php:
    build: docker/tools
    profiles: [tools]
    volumes: [".:/app", "vendor:/app/vendor"]
volumes: {wp: {}, vendor: {}}
```

- [ ] **Step 3: Write `docker/setup.sh`.** It must be safe to run twice. With `W="php -d memory_limit=512M /usr/local/bin/wp --allow-root --path=/var/www/html"`: run `$W core is-installed ||` `$W core install --url=http://localhost:8095 --title="Test site" --admin_user=admin --admin_password=password --admin_email=admin@example.test --skip-email`; install `woocommerce --version=11.1.2` unless present; activate `woocommerce` and `reusable-values`; set permalinks to `/%postname%/`; create user `editor` (role editor, password `password`) unless present; set `woocommerce_coming_soon` to `no`; `chown -R 33:33 wp-content/uploads`.

- [ ] **Step 4: Write `composer.json`.** `require`: `php >=8.2`. `require-dev`: `phpunit/phpunit ^11.5`, `phpstan/phpstan ^2.2`, `szepeviktor/phpstan-wordpress ^2.0`, `php-stubs/woocommerce-stubs ~11.1.2`, `php-stubs/wp-cli-stubs ^2.11`, `wp-coding-standards/wpcs ^3.4`, `phpcompatibility/phpcompatibility-wp ^2.1.8`, `dealerdirect/phpcodesniffer-composer-installer ^1.2`. Platform PHP `8.2.0`. Autoload `ReusableValues\\` from `reusable-values/src/`; autoload-dev `ReusableValues\\Tests\\` from `tests/` (map each sub-namespace explicitly: `Unit`→`tests/unit/`, `Fitness`→`tests/fitness/`, `Integration`→`tests/integration/`). Scripts: `lint` = `phpcs`, `analyse` = `phpstan analyse --memory-limit=2G`, `test` = `phpunit`, `check` = all three.

  `phpstan.neon.dist`: level 8 over `reusable-values` and `tests`, WordPress extension, WooCommerce and WP-CLI stubs as `scanFiles`. `phpcs.xml.dist`: `WordPress-Extra`, `WordPress-Docs`, `PHPCompatibilityWP` with `testVersion` `8.2-`, `minimum_wp_version` `6.8`, text domain and prefix (`reusable_values`, `ReusableValues`) properties. Exclude `WordPress.Files.FileName` (PSR-4 names). Exclude the camelCase naming rules (`WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid`, `WordPress.NamingConventions.ValidVariableName`), because classes use camelCase methods and properties. In `src/Store/` and `src/WooCommerce/` exclude `WordPress.DB.DirectDatabaseQuery`, and nowhere else. `phpunit.xml.dist` has the suites `unit` and `fitness`; `phpunit.integration.xml.dist` has `integration` with its own bootstrap. Both set `failOnWarning`, `failOnRisky`, `failOnEmptyTestSuite` and a `/tmp` cache directory.

- [ ] **Step 5: Write the failing tests.** `BoundariesTest` has three tests:

  1. Core purity: tokenize every file under `reusable-values/src/Core` with `PhpToken::tokenize`. Fail on a function call that isn't in `get_defined_functions()['internal']`, on the variable `$wpdb`, on `global`, and on a `use` or fully qualified name outside `ReusableValues\Core` that isn't a PHP built-in class. It also fails if it finds no files (once Task 2 adds some; until then assert the folder is absent).
  2. WooCommerce isolation: in every other `src` file and the two root files, strip comments with the tokenizer, then fail on `/\bwc_\w+\s*\(|\bWC_\w+|\bWC\s*\(|\bwoocommerce_\w+|manage_woocommerce/`.
  3. Every plugin PHP file declares strict types.

  `PluginLoadsTest`: the plugin is active and `Plugin` exists. The integration bootstrap defines `WP_USE_THEMES` false, sets `$_SERVER['HTTP_HOST']`, requires `/var/www/html/wp-load.php` and Composer's autoloader, and stops with a clear message if the site isn't installed.

  `IntegrationTestCase::setUp()` empties the plugin's three tables if they exist, deletes options named `reusable_values_%` except the database version, removes posts it created (types page, post, product, product_variation, shop_coupon, wp_block, wp_template_part) and sets no user. `runWp()` runs `wp eval-file /app/tests/integration/scripts/<script>` in its own process with `proc_open`, with stdin from `/dev/null` and a 60-second limit.

- [ ] **Step 6: Run them and see them fail** because the plugin doesn't exist.

- [ ] **Step 7: Write the skeleton.** `reusable-values.php` has the full header (`Plugin Name: Reusable Values`, `Description: Text and numbers used in more than one place. Change them once and they change everywhere, with a permanent history.`, `Version: 0.1.0`, `Requires at least: 6.8`, `Requires PHP: 8.2`, `License: GPL-2.0-or-later`, `Text Domain: reusable-values`), the constants, a PSR-4 `spl_autoload_register` for `ReusableValues\`, and `Plugin::boot( __FILE__ )`. The plugin ships without Composer's autoloader.

- [ ] **Step 8: Write CI.** Jobs, with action SHAs copied from the reference project's `ci.yml`: `php` (build the tools image, install, `composer check`), `js` (`node --test tests/js/`; skip-free, Node 20), `lint` (pre-commit with `SKIP: php,js,gitleaks`, and gitlint on new commits), `integration` (`docker compose` with setup and the integration suite), `browser` (added in Task 15), and `secrets` (full-history gitleaks with the fail-closed checks from another project's `ci.yml`). `permissions: contents: read`.

- [ ] **Step 9: Run everything and commit.** `composer install` creates `composer.lock`; commit it. Expected: `composer check` and `PluginLoadsTest` pass. Message: `build: add the plugin skeleton, checks and test site`.

---

### Task 2: Core types, limits and validation, in PHP and JavaScript

**Files:**

- Create: `reusable-values/src/Core/Type.php`
- Create: `reusable-values/src/Core/Limits.php`
- Create: `reusable-values/src/Core/InvalidLimits.php`
- Create: `reusable-values/src/Core/HtmlCleaner.php`
- Create: `reusable-values/src/Core/Validation.php`
- Create: `reusable-values/src/Core/Validator.php`
- Create: `reusable-values/src/Core/Name.php`
- Create: `reusable-values/assets/validation.js`
- Test: `tests/examples/validation.json`
- Test: `tests/unit/Core/TypeTest.php`
- Test: `tests/unit/Core/LimitsTest.php`
- Test: `tests/unit/Core/ValidatorTest.php`
- Test: `tests/unit/Core/NameTest.php`
- Test: `tests/js/validation.test.js`

**Interfaces:**

- Produces:

```php
enum Type: string {
	case WholeNumber   = 'whole-number';
	case NumberRange   = 'number-range';
	case ShortText     = 'short-text';
	case FormattedText = 'formatted-text';
	case Email         = 'email';
	case WebLink       = 'web-link';
	public function isNumeric(): bool; // whole number or range
	public function isText(): bool;    // short or formatted text
}

final class Limits {
	public readonly ?int $min; public readonly ?int $max; public readonly ?int $maxLength;
	/** @param array<string,mixed> $limits Keys min, max or max_length. Missing max_length gets the type's default. @throws InvalidLimits */
	public static function fromArray( Type $type, array $limits ): self;
	/** Null when the stored text is damaged. */
	public static function fromJson( Type $type, string $json ): ?self;
	public function toJson(): string; // {"min":0,"max":100}, {"max_length":200} or {}
	/** True when both texts mean the same limits, whatever their form. */
	public static function sameMeaning( string $a, string $b ): bool;
}

interface HtmlCleaner {
	public function clean( string $html ): string;
	/** False when cleaning changes only spelling, such as & to &amp;. */
	public function removesAnything( string $html ): bool;
}

final class Validation {
	public readonly ?string $value;   // the text to store, when valid
	public readonly ?string $error;   // a code from the table below
	/** @var array<string,int> */ public readonly array $params;
	public readonly ?string $cleaned; // only with html_removed: what would be stored
	public function isValid(): bool;
}

final class Validator {
	public function __construct( HtmlCleaner $cleaner );
	/** @param string|array{0:string,1:string} $input What a person typed. A range is two texts. */
	public function check( Type $type, Limits $limits, string|array $input ): Validation;
	/** Whether text read from storage is exactly what check() would store. */
	public function isStorable( Type $type, Limits $limits, string $stored ): bool;
	/** @throws \InvalidArgumentException when the PHP type doesn't suit. @return string|array{0:string,1:string} */
	public function fromNative( Type $type, mixed $value ): string|array;
	/** @return int|string|array{0:int,1:int} */
	public function toNative( Type $type, string $stored ): int|string|array;
}

final class Name { public static function isValid( string $name ): bool; } // /\A[a-z][a-z0-9-]{0,63}\z/
```

- Produces (JavaScript): `validateValue( type, limits, input )` returning `{ valid, value, error, params }` and `isValidName( name )`, exported with `module.exports` under Node and as `window.reusableValuesValidation` in a browser.

**Error codes:**

| Code | When | Params |
|---|---|---|
| `blank` | Nothing left after trimming, either side of a range blank, or formatted text with no visible text | |
| `number_any`, `number_min`, `number_max`, `number_between` | Not a whole number, or outside the limits. The code says which limits exist, so the message says what is accepted | `min`, `max` |
| `range_order` | First number higher than the second | |
| `one_line` | Line break or control character in short text | |
| `too_long` | More code points than allowed | `max_length` |
| `email`, `web_link` | Wrong form | |
| `not_text` | Not valid UTF-8 (server only) | |
| `html_removed` | The cleaner changed formatted text (server only) | |

**Rules, identical in both languages:**

- Trim only these characters from both ends: space, tab, `\r`, `\n`, `\u00a0`.
- Whole number: `/^(0|-?[1-9][0-9]{0,14})$/`.
- Range: each side follows the whole-number rule and both limits; stored as `[8,10]`.
- Short text: refuse `/[\x00-\x1f\x7f\u2028\u2029]/`.
- Length counts Unicode code points (`mb_strlen( …, 'UTF-8' )`; `[ ...text ].length`).
- Email: `/^[A-Za-z0-9.!#$%&'*+\/=?^_\x60{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/`, at most 254 characters.
- Web link: `/^https?:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?(?:[\/?#][A-Za-z0-9\-~+_.?#=!&;,\/:%@$|*'()\[\]]*)?$/`, at most 2,000 characters. These are characters `esc_url()` leaves unchanged, so what is typed is what is shown.
- Limits: `min` and `max` are integers (or their canonical text) with at most 15 digits, `min` no higher than `max`. `max_length` is 1 to 1,000 for short text (default 200) and 1 to 100,000 for formatted text (default 10,000). An unknown key is `InvalidLimits`. `sameMeaning()` decodes both, casts canonical number text to integers, sorts keys and compares; if either isn't a JSON object it compares the raw text.

- [ ] **Step 1: Write `tests/examples/validation.json`,** an array of `{ "type", "limits", "input", "stored" }` for valid input and `{ "type", "limits", "input", "error" }` for invalid. Include at least these, and both sides of every limit:

  - Whole number: `10`, ` 10 ` (stored `10`), `0`, `-5`, `999999999999999`; invalid `1000000000000000`, `007`, `-0`, `+5`, `1.0`, `1,000`, `ten`, `１０` (full-width digits), empty, `\u00a0`; with limits 0 to 100: `0`, `100`, `-1`, `101`; with only a minimum; with only a maximum.
  - Range: `["8","10"]` stored `[8,10]`, `["10","10"]`, `["-3","5"]`; invalid `["10","8"]`, `["","10"]`, `["8",""]`, `["8","ten"]`, one side outside each limit.
  - Short text: plain, with `<b>` (kept as text), an emoji counted as one character at the exact limit, one over; invalid tab inside, line break inside, `\u2028`.
  - Email: `info@example.org`, `a.b+c@mail.example.co.uk`; invalid `info`, `info@example`, `info@@example.org`, `info @example.org`, `info@-example.org`, two addresses with a comma.
  - Web link: `https://example.org`, `http://example.org:8080/a?b=c#d`; invalid `example.org`, `ftp://example.org`, `javascript:alert(1)`, `https://`, `https://exa mple.org`, `https://example.org/"x`.
  - Formatted text: `Hello <strong>you</strong>`; invalid spaces only, and one over the length.

- [ ] **Step 2: Write the failing PHP and JavaScript tests.** Each reads the examples file and checks every row (`#[DataProvider]` in PHP, a loop of `test()` calls in JavaScript), asserting the validity, the stored text and the error code. PHP uses a cleaner double that returns its input and removes nothing. PHP tests also cover:

  - `check()` returns `html_removed` with `cleaned` set when the cleaner removes something, and `not_text` for `"\xff"`.
  - Property test with 500 seeded random inputs for each type: any accepted input satisfies `isStorable( check( x )->value )`, and checking the stored value again stores the same text.
  - `toNative( fromNative-then-check )` returns the same integer, range and text.
  - `isStorable()` is false for `"8–10"`, `[8, 10]` with a space, `["8","10"]` and `[10,8]` as ranges, and `" 10"` as a number.
  - `Limits`: each invalid case; `sameMeaning( '{"min":0}', '{"min":"0"}' )` is true and key order doesn't matter; `sameMeaning( '{"min":0}', '{}' )` is false; damaged JSON gives null.
  - `Name`: `a`, `prep-hours`, 64 characters valid; empty, `1a`, `Prep`, `a_b`, `a\n`, 65 characters invalid.

- [ ] **Step 3: Run both and see them fail.** `docker compose run --rm -T php composer test` and `node --test tests/js/`.

- [ ] **Step 4: Write the code** to the rules above. The heart of `Validator::check()`:

```php
public function check( Type $type, Limits $limits, string|array $input ): Validation {
	$parts = array_map( self::trim( ... ), (array) $input );
	foreach ( $parts as $part ) {
		if ( ! mb_check_encoding( $part, 'UTF-8' ) ) {
			return Validation::refused( 'not_text' );
		}
		if ( '' === $part ) {
			return Validation::refused( 'blank' );
		}
	}
	if ( ( Type::NumberRange === $type ) !== is_array( $input ) || count( $parts ) !== ( is_array( $input ) ? 2 : 1 ) ) {
		throw new \InvalidArgumentException( 'A range takes two texts, and every other type takes one.' );
	}
	return match ( $type ) {
		Type::WholeNumber   => $this->number( $parts[0], $limits ),
		Type::NumberRange   => $this->range( $parts[0], $parts[1], $limits ),
		Type::ShortText     => $this->shortText( $parts[0], $limits ),
		Type::FormattedText => $this->formattedText( $parts[0], $limits ),
		Type::Email         => $this->matching( $parts[0], self::EMAIL, 254, 'email' ),
		Type::WebLink       => $this->matching( $parts[0], self::WEB_LINK, 2000, 'web_link' ),
	};
}
```

  `trim()` must work on invalid UTF-8 without error: use `preg_replace( '/^(?:[ \t\r\n]|\xc2\xa0)+|(?:[ \t\r\n]|\xc2\xa0)+$/D', '', $text )` without the `u` flag. All anchored patterns use `D`, so a trailing line break never passes. For formatted text, `html_removed` is returned when `removesAnything()` is true; otherwise the text to store is `clean()`'s output. Formatted text is blank when `trim( html_entity_decode( strip_tags( … ) ) )` is empty. Its length is measured after cleaning.

- [ ] **Step 5: Run both and see them pass,** then `composer check`.

- [ ] **Step 6: Commit** `feat: add the value types, limits and validation rules`.

---

### Task 3: Core shortcode parsing, inclusion, ranges and differences

**Files:**

- Create: `reusable-values/src/Core/ShortcodeText.php`
- Create: `reusable-values/src/Core/Inclusion.php`
- Create: `reusable-values/src/Core/RangeBelow.php`
- Create: `reusable-values/src/Core/Fields.php`
- Create: `reusable-values/src/Core/ChangeType.php`
- Create: `reusable-values/src/Core/Route.php`
- Test: `tests/unit/Core/ShortcodeTextTest.php`
- Test: `tests/unit/Core/InclusionTest.php`
- Test: `tests/unit/Core/RangeBelowTest.php`
- Test: `tests/unit/Core/FieldsTest.php`

**Interfaces:**

- Produces:

```php
final class ShortcodeText {
	public const TAG = 'reusable_value';
	/** @return list<array{offset:int,length:int,atts:array<string,string>}> */
	public static function find( string $text ): array;
	/** Unique names, in order of appearance. Reads stored content too, where quotes may be encoded. @return list<string> */
	public static function names( string $text ): array;
}

final class Inclusion {
	/** @param array<string,list<string>> $includes Name => names it contains. @return list<string>|null The loop, such as [a, b, a], if one passes through $start. */
	public static function loopThrough( array $includes, string $start ): ?array;
}

final class RangeBelow {
	/** Null when the plain value should be shown instead. @return array{0:int,1:int}|null */
	public static function from( int $value, ?int $min, string $below ): ?array;
}

final class Fields {
	public const ALL = array( 'type', 'limits', 'label', 'description', 'value' ); // write order
	/** @param array<string,?string> $old @param array<string,?string> $new Null or missing means none. @return array<string,array{0:?string,1:?string}> */
	public static function changed( array $old, array $new ): array;
}

enum ChangeType: string { /* the twelve codes in the spec's table, as cases with the same names and values */ }
enum Route: string { case Admin='admin'; case Rest='rest'; case Cli='cli'; case Scheduled='scheduled'; case Code='code'; }
```

- [ ] **Step 1: Write the failing tests.** Cases:

  - `find()`: double, single and no quotes; extra spaces; attributes in any order and letter case; `[reusable_value/]`; `[reusable_values name="x"]` and `[reusable_value_x]` don't match; `[[reusable_value name="x"]]` is escaped and doesn't match; two in one line; a shortcode with no `name` is returned without that attribute.
  - `names()`: `prep-hours` and `prep-hours-online` are told apart; `name=\u0022x\u0022`, `name=&quot;x&quot;`, `name=&#8221;x&#8221;` and curly quotes are read as `x`.
  - `loopThrough()`: itself; a chain of three; a diamond (no loop); a loop elsewhere that doesn't pass through `$start` gives null; names that don't exist are ignored; property test: on 300 seeded random graphs of up to 12 names it agrees with a simple reachability check, and always ends.
  - `from()`: `(10, null, '2')` gives `[8, 10]`; `'0'`, `'-1'`, `'2.5'`, `'two'`, `''` give null; `(2, null, '2')` gives null (lower end 0); `(10, 9, '2')` gives null; property test: every result has `1 <= low < high`.
  - `changed()`: returned in write order for the five value fields and in the order of the new array for others; null against missing is no change; null against `''` is a change; `limits` compared with `Limits::sameMeaning()`.

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** The pattern for `find()`:

```php
private const PATTERN = '/(\[?)\[reusable_value(?![\w-])([^\]]*?)\/?\](\]?)/i';
private const ATTRIBUTE = '/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/';
```

  A match with both the opening and closing extra bracket is escaped and skipped. If only one is present, it isn't part of the shortcode: adjust the offset and length. The tag is matched in lower case only (WordPress's shortcodes are case-sensitive), attribute names in any case, so drop the `i` flag from `PATTERN` and lower-case attribute names. `names()` first replaces `\u0022`, `&quot;`, `&#34;`, `&#8220;`, `&#8221;`, `&#8243;`, `“`, `”`, `″` with `"`, and `&#039;`, `&#8216;`, `&#8217;` with `'`.

  `loopThrough()` is an iterative depth-first search from `$start` with a visited set and a parent map.

- [ ] **Step 4: Run, see them pass, run `composer check`, and commit** `feat: add inclusion, range and difference rules to the core`.

---

### Task 4: Tables, locked transactions and the history

**Files:**

- Create: `reusable-values/src/Store/Db.php`
- Create: `reusable-values/src/Store/DbError.php`
- Create: `reusable-values/src/Store/ItemKey.php`
- Create: `reusable-values/src/Store/Schema.php`
- Create: `reusable-values/src/Store/Actor.php`
- Create: `reusable-values/src/Store/Change.php`
- Create: `reusable-values/src/Store/HistoryEntry.php`
- Create: `reusable-values/src/Store/HistoryQuery.php`
- Create: `reusable-values/src/Store/History.php`
- Create: `reusable-values/src/Store/RestoreGroup.php`
- Create: `reusable-values/src/ChangeLog.php`
- Create: `reusable-values/src/RouteDetector.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Store/SchemaTest.php`
- Test: `tests/integration/Store/DbTest.php`
- Test: `tests/integration/Store/HistoryTest.php`
- Test: `tests/integration/scripts/hold-lock.php`
- Test: `tests/integration/scripts/lock-order.php`

**Interfaces:**

- Consumes: `Core\ChangeType`, `Core\Route`, `Core\Fields`.
- Produces:

```php
final class ItemKey {
	public function __construct( public readonly string $source, public readonly string $item ); // sources: value, product, variation, coupon
	public static function value( string $name ): self;
	public static function allValues(): self;  // value:*
	public function __toString(): string;      // "source:item", also the lock order
}

final class Db {
	public function __construct( \wpdb $wpdb );
	public function table( string $which ): string; // 'values', 'history' or 'items'
	/**
	 * Locks the items in a fixed order, runs $work in one transaction and commits.
	 * Null when a lock or a write failed: nothing was saved, and the reason was logged.
	 * @template T @param list<ItemKey> $items @param callable():T $work @return T|null
	 */
	public function locked( array $items, callable $work, int $waitSeconds = 10 ): mixed;
	/** Runs after the commit; dropped if the transaction fails. */
	public function onCommit( callable $then ): void;
	/** True while other code has a transaction open on this connection. */
	public function isBusy(): bool;
	/** Each throws DbError on failure. */
	public function insert( string $which, array $row ): int;
	public function update( string $which, array $row, array $where ): void;
	public function delete( string $which, array $where ): void;
	/** @return list<array<string,?string>> */
	public function rows( string $sql, mixed ...$args ): array;
	public function single( string $sql, mixed ...$args ): ?string;
}

final class Schema {
	public const VERSION = 1;
	public function isReady(): bool;       // all three tables exist and are InnoDB; remembered for the request
	public function install(): bool;       // creates and upgrades; safe to run twice
	public function installIfNeeded(): void; // only when the stored version is older or a table is missing
}

final class Actor {
	public function __construct( public readonly ?int $userId, public readonly string $userName, public readonly Route $route );
	public static function system( Route $route ): self;  // 0, 'System'
	public static function unknown( Route $route ): self; // null, ''
	public static function current( Route $route ): self; // the logged-in user, or system()
}

final class Change { /* readonly: ItemKey $item, string $field, ?string $old, ?string $new, ChangeType $type, int $id */ }

final class History {
	/** Appends one entry per changed field, inside Db::locked(). @param array<string,array{0:?string,1:?string}> $changed @return list<Change> */
	public function append( ItemKey $item, array $changed, ChangeType $type, Actor $actor, string $reason = '', ?RestoreGroup $group = null ): array;
	/** The latest new value of every field. Empty when the item has no history. @return array<string,?string> */
	public function latest( ItemKey $item ): array;
	/** The same for many items in one query. @param list<ItemKey> $items @return array<string,array<string,?string>> keyed by (string) ItemKey */
	public function latestOf( array $items ): array;
	/** The state just after entry $id. @return array<string,?string> */
	public function stateAt( ItemKey $item, int $id ): array;
	public function latestId( ItemKey $item ): int;       // 0 with no history
	public function latestIdOfSource( string $source ): int;
	public function entry( int $id ): ?HistoryEntry;
	/** Newest first. @return list<HistoryEntry> */
	public function page( HistoryQuery $query, int $limit, int $beforeId = PHP_INT_MAX ): array;
	/** @return list<string> Names whose latest entries say they exist. */
	public function existingValueNames(): array;
}

final class RestoreGroup { public ?int $number = null; public function __construct( public readonly string $file ); }
final class ChangeLog { public function add( Change ...$changes ): void; /** Fires reusable_values_changed once. */ public function announce(): void; }
final class RouteDetector { public function route(): Route; public function register(): void; }
```

  `HistoryEntry` is a readonly record of every column. `HistoryQuery` holds optional `sources` (list), `item`, `types`, `userId`, `fromUtc`, `toUtc`, `restoreId`.

**Tables:**

```sql
CREATE TABLE IF NOT EXISTS {values} (
  name VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  type VARCHAR(32) NOT NULL,
  value LONGTEXT NOT NULL,
  limits TEXT NOT NULL,
  label TEXT NOT NULL,
  description TEXT NOT NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL, created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  modified_at DATETIME NOT NULL, modified_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS {history} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  item VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  field VARCHAR(32) NOT NULL,
  old_value LONGTEXT NULL, new_value LONGTEXT NULL,   -- NULL is "none"; '' is blank
  change_type VARCHAR(32) NOT NULL,
  user_id BIGINT UNSIGNED NULL,                       -- NULL is unknown; 0 is System
  user_name VARCHAR(250) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  reason TEXT NOT NULL,
  route VARCHAR(20) NOT NULL,
  restore_id BIGINT UNSIGNED NULL, restore_file VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY item_field (source, item, field, id),
  KEY by_time (created_at), KEY by_type (change_type, id), KEY by_user (user_id, id), KEY by_restore (restore_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS {items} (
  source VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  item VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  saving_at BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (source, item)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

- [ ] **Step 1: Write the failing tests.**

  - Schema: installs all three as InnoDB; twice is safe; `isReady()` is false when one table is missing, and when one is MyISAM (`ALTER TABLE … ENGINE=MyISAM` in the test, then restore it); activation installs and gives administrators the permission; the option `reusable_values_db_version` is 1.
  - Db: `locked()` commits and returns the work's result; a thrown `DbError` rolls back everything and returns null; any other exception rolls back and is thrown again; `onCommit` runs only after a commit; `isBusy()` is true between `START TRANSACTION`, `BEGIN` or `SET autocommit = 0` run through `$wpdb->query()` and the matching end; `locked()` returns null while busy and leaves the other transaction open.
  - Db in several processes: with `hold-lock.php` holding `product:1` for 4 seconds, `locked( …, 1 )` returns null in under 1.8 seconds, and `@@SESSION.innodb_lock_wait_timeout` is what it was before; a killed holder frees the lock at once; two processes locking `[a, b]` and `[b, a]` ten times each both finish with no failure.
  - Db with the `items` table missing: `locked()` returns null and never runs the work.
  - History: `append()` writes one entry per field with user, route, reason and UTC time; null and `''` stay different; `latest()`, `stateAt()` and `latestId()`; two entries in one `RestoreGroup` share the first entry's ID; `page()` filters by each field and pages by ID; `latestOf()` for 300 items runs a constant number of queries (compare `$wpdb->num_queries`).
  - RouteDetector: each route. Inside `action_scheduler_before_execute` it is `Scheduled` until `action_scheduler_after_execute` or `action_scheduler_failed_execution`. Those hook names belong to Action Scheduler, a library other plugins also ship, and don't match the WooCommerce boundary test.

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** `Db::locked()`, whose rules were proven by live tests on 2026-12-23 (see the spec's **Tested assumptions**):

```php
public function locked( array $items, callable $work, int $waitSeconds = 10 ): mixed {
	if ( $this->isBusy() ) {
		return null; // START TRANSACTION would commit the other code's work.
	}
	$items = $this->inLockOrder( $items ); // unique, sorted by (string) key
	$was   = (int) $this->single( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
	$this->afterCommit = array();
	$this->ownsTransaction = true;
	$errors = $this->wpdb->suppress_errors( true );
	try {
		$this->run( 'SET SESSION innodb_lock_wait_timeout = ' . max( 1, $waitSeconds ) );
		foreach ( $items as $key ) {
			// Outside the transaction, so it exists for everyone before it is locked.
			$this->run( $this->prepare( "INSERT IGNORE INTO {$this->table( 'items' )} (source, item) VALUES (%s, %s)", $key->source, $key->item ) );
		}
		$this->run( 'START TRANSACTION' );
		foreach ( $items as $key ) {
			$found = $this->single( "SELECT item FROM {$this->table( 'items' )} WHERE source = %s AND item = %s FOR UPDATE", $key->source, $key->item );
			if ( null === $found ) {
				throw new DbError( "No row to lock for {$key}." ); // Locking a missing row protects nothing.
			}
		}
		$result = $work();
		$this->run( 'COMMIT' );
	} catch ( DbError $e ) {
		$this->wpdb->query( 'ROLLBACK' );
		$this->log( $e, $items );
		$this->afterCommit = array();
		return null;
	} catch ( \Throwable $e ) {
		$this->wpdb->query( 'ROLLBACK' );
		$this->afterCommit = array();
		throw $e;
	} finally {
		$this->ownsTransaction = false;
		$this->wpdb->query( 'SET SESSION innodb_lock_wait_timeout = ' . $was ); // Shared with everything else on the page.
		$this->wpdb->suppress_errors( $errors );
	}
	$then = $this->afterCommit;
	$this->afterCommit = array();
	foreach ( $then as $callback ) {
		$callback();
	}
	return $result;
}
```

  `run()`, `rows()` and `single()` clear `$wpdb->last_error` first and throw `DbError` when it is set afterwards or the result is false. Calling `locked()` inside `locked()` is a programming error and throws `\LogicException`. `isBusy()` comes from a `query` filter registered in the constructor: it looks at the first 40 characters of each query and tracks `START TRANSACTION`, `BEGIN`, `SET autocommit`, `COMMIT` and `ROLLBACK` (but not `ROLLBACK TO`), ignoring this class's own.

  Use `$wpdb->insert()` for entries and values, never hand-built `INSERT`: it refuses text that doesn't fit instead of cutting it. `append()` sets `restore_id` by updating the first entry of a group inside the same transaction, and queues `ChangeLog::add()` with `onCommit()`.

  `latestOf()` joins the history to `SELECT MAX(id) … GROUP BY source, item, field`, in chunks of 200 items.

  `Plugin::boot()` builds the objects once and registers: activation hook → `Schema::install()` and the permission for the administrator role; `admin_init` priority 1 → `installIfNeeded()`, except on `admin-ajax.php` requests from people without the permission; `cli_init` → the same. `ChangeLog::announce()` runs on `shutdown` at priority 20 and fires `do_action( 'reusable_values_changed', $changes )` with a list of arrays with the keys `source`, `item`, `field`, `old`, `new`, `change_type`, and only if there are any.

- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add the tables, item locks and permanent history`.

---

### Task 5: The value store

**Files:**

- Create: `reusable-values/src/Store/StoredValue.php`
- Create: `reusable-values/src/Store/Draft.php`
- Create: `reusable-values/src/Store/Outcome.php`
- Create: `reusable-values/src/Store/ValueStore.php`
- Create: `reusable-values/src/Store/RestoreItem.php`
- Create: `reusable-values/src/WpHtmlCleaner.php`
- Create: `reusable-values/src/Registry/Registration.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Store/ValueStoreTest.php`
- Test: `tests/integration/Store/OutsideChangeTest.php`
- Test: `tests/integration/Store/ValueStoreConcurrencyTest.php`
- Test: `tests/integration/WpHtmlCleanerTest.php`
- Test: `tests/integration/scripts/save-value.php`
- Test: `tests/integration/scripts/check-values.php`

**Interfaces:**

- Consumes: everything Task 4 produces, `Validator`, `Limits`, `Inclusion`, `ShortcodeText`, `Fields`, `Name`.
- Produces:

```php
final class StoredValue {
	// readonly, raw as stored, so damaged rows can be shown:
	public string $name, $type, $value, $limits, $label, $description, $createdAt, $modifiedAt; public int $version, $createdBy, $modifiedBy;
	public function typeOrNull(): ?Type;
	public function limitsOrNull(): ?Limits;
	/** @return array<string,string> the five history fields */ public function fields(): array;
}

/** What a caller wants a value to be. Text as typed. */
final class Draft { public function __construct( public string $name, public Type $type, public string|array $value, public Limits $limits, public string $label, public string $description ); }

final class Outcome {
	public readonly bool $saved; public readonly bool $changed;
	/** @var array<string,Validation|string> Field => why it was refused. Keys: name, type, value, limits, label, description, form. */
	public readonly array $errors;
	/** @var list<Change> */ public readonly array $changes;
	public readonly ?StoredValue $current; // the stored row afterwards, or the newer one on a conflict
}

final class ValueStore {
	public function find( string $name ): ?StoredValue;
	/** @return array<string,StoredValue> keyed and sorted by name; empty when the tables aren't ready */
	public function all(): array;
	/** @param array<string,Registration> $required */ public function setRequired( array $required ): void;

	public function create( Draft $draft, Actor $actor, string $reason = '' ): Outcome;
	public function update( Draft $draft, int $version, Actor $actor, string $reason = '' ): Outcome;
	/** @param callable():list<string> $usedIn Repeats the usage search. */
	public function delete( string $name, int $version, callable $usedIn, Actor $actor, string $reason = '' ): Outcome;
	public function restoreVersion( string $name, int $entryId, int $version, Actor $actor, string $reason = '' ): Outcome;
	/** @param list<RestoreItem> $chosen */
	public function restoreBackup( array $chosen, int $seenLatestId, string $file, Actor $actor ): Outcome;
	/** Compares every value with the history and records differences. @return list<Change> */
	public function recordOutsideChanges( Actor $actor ): array;
	/** For Sync (Task 6). */ public function register( Registration $registration, Actor $actor ): Outcome;
	/** For future table upgrades. @param callable(StoredValue):array<string,string> $convert */
	public function convertAll( callable $convert, Actor $actor ): void;
	public function forget(): void; // drops the request's copy of all()
}
```

  Create `Registration` in this task as a plain readonly record (`string $name, Type $type, string $default (as stored), Limits $limits, string $label, string $description`) in `reusable-values/src/Registry/Registration.php`. Task 6 builds them.

**Refusal codes** beyond the validator's: `name_invalid`, `name_taken`, `type_differs_from_deleted`, `label_blank`, `label_too_long` (200), `description_blank`, `description_too_long` (1,000), `limits_exclude_value`, `limits_order`, `limits_invalid`, `loop` (params carry the names in `Outcome::$errors` as text), `changed_since` (conflict), `gone`, `required`, `in_use`, `nothing_to_restore`, `type_fixed`, `not_saved` (database failure or tables missing).

- [ ] **Step 1: Write the failing tests** (`ValueStoreTest`). One region per method:

  - `create()`: writes five entries of type `Create`, all from none, in the order of `Fields::ALL`, and the row's version is the last one's ID. Refuses each invalid field, a taken name, and a deleted name with another type; accepts a deleted name with the same type.
  - `update()`: records only what changed; a save that changes nothing saves nothing, records nothing and keeps the version; a wrong version is refused with `current` set; limits that exclude the value are refused; changing value and limits together is judged by the new limits; a required value accepts only a new value, and is checked against the code's limits.
  - `delete()`: five `Delete` entries to none; refused when required, used, or changed since.
  - `restoreVersion()`: restores only the value for an existing one, keeping later entries; brings a deleted one back with all five fields from that time; refuses a value outside the current limits; after an outside change of type, restoring puts type and limits back; a form opened before a deletion is refused after the value is brought back.
  - Formatted text: saving `a` containing itself, or closing a loop through two others, is refused with `loop`.
  - Atomicity: with the history table's insert made to fail (a `BEFORE INSERT` trigger that signals an error, dropped in `finally`), the value is unchanged and the outcome is `not_saved`. Do this for create, update and delete.
  - `convertAll()`: writes `Upgrade` entries, and `recordOutsideChanges()` afterwards finds nothing.

- [ ] **Step 2: Write `OutsideChangeTest`.** For each of value, type, limits, label and description changed by `$wpdb->update()`: one `OutsideChange` entry with the user unknown, a new version, and nothing on a second check. A row inserted directly gives five entries from none; a row deleted directly gives five to none. A direct change made after a form opened makes the save fail with `changed_since`, and the entry stays. Limits rewritten as `{"max":"100","min":"0"}` record nothing. Every normal operation in turn, followed by a check, records nothing.

- [ ] **Step 3: Write `ValueStoreConcurrencyTest`** with separate processes: six saves of different values at one version give one saved and five `changed_since`; six simultaneous checks after one direct edit give one entry; two processes saving `a` to contain `b` and `b` to contain `a` give exactly one saved. Repeat each three times.

- [ ] **Step 4: Run and see them fail.**

- [ ] **Step 5: Write the code.** Every write goes through one method:

```php
/**
 * @param list<string>                                         $names
 * @param callable(array<string,?StoredValue>): Outcome        $work  Returns a refusal, or writes and reports.
 */
private function write( array $names, Actor $actor, callable $work ): Outcome {
	if ( ! $this->schema->isReady() ) {
		return Outcome::refused( array( 'form' => 'not_saved' ) );
	}
	$keys = array( ItemKey::allValues(), ...array_map( ItemKey::value( ... ), $names ) );
	$done = $this->db->locked(
		$keys,
		function () use ( $names, $actor, $work ): Outcome {
			$current = array();
			foreach ( $names as $name ) {
				$current[ $name ] = $this->settle( $name, $actor );
			}
			return $work( $current );
		}
	);
	$this->forget();
	return $done ?? Outcome::refused( array( 'form' => 'not_saved' ) );
}

/** Records a direct database change, if there was one, and returns the row as it is now. */
private function settle( string $name, Actor $actor ): ?StoredValue {
	$row     = $this->readRow( $name );
	$changed = Fields::changed( $this->history->latest( ItemKey::value( $name ) ), $row?->fields() ?? array() );
	if ( array() === $changed ) {
		return $row;
	}
	$this->history->append( ItemKey::value( $name ), $changed, ChangeType::OutsideChange, Actor::unknown( $actor->route ) );
	return $this->stampVersion( $name ); // sets version to the latest entry ID and reads the row again
}
```

  A refusal is returned, never thrown, so the transaction commits and the outside change stays recorded. The version used in every comparison is `History::latestId()` under the lock; the column is a copy for display and forms. `readRow()` reads the table, not the request's copy. `Fields::changed()` treats every field of a missing row as none.

  `recordOutsideChanges()` first compares all rows with `latestOf()` without a lock (names from the table and from `existingValueNames()`), then calls `write()` with only the names that differ and a `$work` that returns `Outcome::nothing()`.

  `WpHtmlCleaner::clean()` is `wp_kses()` with `p, br, strong, b, em, i, ul, ol, li` and `a` with `href, title, target, rel`, protocols `http, https, mailto, tel`. A plain `&` that `wp_kses()` turns into `&amp;`, and a changed quote style or `<br />` spelling, isn't "removed": compare after passing the input through `wp_kses_normalize_entities()` and compare tag by tag with `wp_html_split()`, ignoring spacing inside tags. The text stored is always the cleaner's output, and is stable: cleaning it again changes nothing (property test over 30 samples). `removesAnything()` makes this comparison.

- [ ] **Step 6: Run, see them pass, `composer check`, and commit** `feat: add the value store with version checks and outside-change detection`.

---

### Task 6: Registering and reading values from code

**Files:**

- Create: `reusable-values/functions.php`
- Create: `reusable-values/src/Registry/Registry.php`
- Create: `reusable-values/src/Registry/Reader.php`
- Create: `reusable-values/src/Registry/Sync.php`
- Create: `reusable-values/src/Access.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Registry/RegistryTest.php`
- Test: `tests/integration/Registry/ReaderTest.php`
- Test: `tests/integration/Registry/SyncTest.php`
- Test: `tests/integration/fixtures/register-values.php`

**Interfaces:**

- Consumes: `ValueStore`, `Validator`, `ChangeLog`.
- Produces:

```php
function reusable_values_register( string $name, array $args ): bool;
function reusable_values_get( string $name ): int|string|array|null;

final class Registry { /** @return array<string,Registration> */ public function all(): array; public function get( string $name ): ?Registration; public function open(): void; }
final class Reader {
	/** The usable stored text, the registered default as stored, or null. Logs a problem once per request. */
	public function stored( string $name ): ?ReadValue; // readonly: string $stored, Type $type, Limits $limits
	/** @return array<string,string> Name => problem code: damaged, missing, type_mismatch */
	public function problems(): array;
}
final class Sync { public function run( Actor $actor ): void; }
final class Access {
	public const MANAGE = 'manage_reusable_values';
	public static function canManage(): bool;
	/** An admin page opened by a manager, or a command-line request. */
	public static function isAdminRequest(): bool;
}
```

- [ ] **Step 1: Write the failing tests.** `fixtures/register-values.php` is a must-use plugin used in two ways: tests in the same process call `do_action( 'reusable_values_init' )` through `Registry::open()` after adding their own callback; tests that need a real request use `wp_remote_get( 'http://wordpress/…' )` with the fixture copied to `wp-content/mu-plugins/` and removed in `tearDown()`.

  - Registry: registering outside `reusable_values_init` fails with `_doing_it_wrong` (expect it with a `doing_it_wrong_run` listener); so do an unknown type, invalid limits, a default that breaks its limits, and a missing label or description; the same settings twice succeed quietly; different settings twice fail and keep the first; a label given with `__()` is the site language's even when the person's language differs.
  - Reader: every type's PHP value; unregistered and missing gives null; registered and not yet created gives the default with no log; stored value outside the code's tighter limits gives the default, one log line per request and a `damaged` problem; type mismatch gives the default and `type_mismatch`; a registered value whose row was removed directly gives the default and `missing`; with the tables dropped it returns defaults and no visible error.
  - Sync: an administrator's page creates the value with five `Register` entries by System; a visitor's page, a visitor's `admin-ajax.php` request and a logged-in editor's admin page create nothing; a command-line request does. Changed limits, label and description are each recorded once as `RegistrationUpdate`, the value isn't touched, and a second request records nothing. A value removed directly is recorded as `OutsideChange` and then created again. A value deleted with another type isn't created, and an administrator sees a notice.
  - `reusable_values_changed` fires once per request after everything is saved: a listener reads the new value with `reusable_values_get()`.

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** `Registry::open()` runs on `init` at priority 5:

```php
public function open(): void {
	$switched = determine_locale() !== get_locale() && switch_to_locale( get_locale() );
	$this->isOpen = true;
	do_action( 'reusable_values_init' );
	$this->isOpen = false;
	if ( $switched ) {
		restore_previous_locale();
	}
	$this->store->setRequired( $this->all() );
}
```

  `Access::isAdminRequest()` is `( defined( 'WP_CLI' ) && WP_CLI ) || ( is_admin() && ! wp_doing_ajax() && is_user_logged_in() && current_user_can( self::MANAGE ) )`. Sync runs on `admin_init` at priority 20 and, on the command line, on `wp_loaded`. It compares registrations with `ValueStore::all()` and takes a lock only for names that differ. `ValueStore::register()` runs inside `write()`: a missing value is created with `Register` (after the type rule for deleted names); an existing one of the same type gets `RegistrationUpdate` for limits, label and description that differ. Both use `Actor::system()`.

  `Reader` uses the registration's limits for a required value and the stored limits otherwise. Log with `error_log()` in the form `Reusable Values: "prep-hours" can't be used (damaged); the default is shown instead.` For a registered value with no row, it asks the history (one query) whether the value existed, to tell `missing` from "not created yet".

- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: let other plugins register and read values`.

---

### Task 7: The value shortcode

**Files:**

- Create: `reusable-values/src/Shortcode/ValueRenderer.php`
- Create: `reusable-values/src/Shortcode/ValueShortcode.php`
- Create: `reusable-values/src/Shortcode/Warning.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Shortcode/ValueShortcodeTest.php`

**Interfaces:**

- Consumes: `Reader`, `ShortcodeText`, `RangeBelow`, `Access`.
- Produces: `ValueRenderer::render( string $name, array $atts ): string` (safe HTML); `Warning::html( string $message ): string`, empty for people who can't manage values, otherwise `<span class="reusable-values-warning" role="note">…</span>`; `ValueRenderer::plain( Type $type, string $stored ): string`, the text people see in tables and the history (`8–10` for a range, tags removed for formatted text).

- [ ] **Step 1: Write the failing tests.**

  - Every type through `do_shortcode()`, including a range (`8–10`, and `10` when equal) and escaping of `<b>` in short text.
  - `link="yes"` for email (`mailto:`) and web link, with and without `text`; ignored for other types.
  - `range_below="2"` with 10 gives `8–10`; each failure case shows the plain value to a visitor and adds a warning for a manager.
  - Unknown or missing name: nothing for visitors, a warning for managers.
  - Formatted text: another value inside it is shown with its own attributes; `[gallery]` or a shortcode registered by the test inside a value isn't run, even when the output goes through `do_shortcode()` again; a shortcode inside a tag's attribute isn't replaced; one paragraph comes without `<p>`, and two come with them.
  - Damaged data that contains a loop ends and shows the rest.
  - Works in post content, a text widget, a block widget and a product description (through `the_content`, `widget_text_content`, `widget_block_content` and `woocommerce_short_description`).

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** Formatted text:

```php
private function formatted( string $stored ): string {
	$html = wpautop( $this->cleaner->clean( $stored ) );
	if ( 1 === substr_count( $html, '<p>' ) && preg_match( '#^<p>(.*)</p>\s*$#s', $html, $match ) ) {
		$html = $match[1];
	}
	$out = '';
	foreach ( wp_html_split( $html ) as $piece ) {
		$out .= str_starts_with( $piece, '<' ) ? $piece : $this->withIncluded( $piece );
	}
	return self::withoutBrackets( $out );
}

/** No other shortcode may run, even if a page builder processes the output again. */
private static function withoutBrackets( string $html ): string {
	return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $html );
}
```

  `withIncluded()` replaces each `ShortcodeText::find()` result with `render()`, working from the last to the first so offsets stay right. `render()` keeps a stack of names being rendered and returns `''` (plus a warning for managers) for a repeat. Every type's output goes through `withoutBrackets()`. Email output is not obfuscated.

- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add the reusable_value shortcode`.

---

### Task 8: Recording WooCommerce changes

**Files:**

- Create: `reusable-values/src/Source/Source.php`
- Create: `reusable-values/src/Source/Item.php`
- Create: `reusable-values/src/Source/Sources.php`
- Create: `reusable-values/src/Source/ValueSource.php`
- Create: `reusable-values/src/WooCommerce/WooCommerceSource.php`
- Create: `reusable-values/src/WooCommerce/Recorder.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/WooCommerce/WooCommerceSourceTest.php`
- Test: `tests/integration/WooCommerce/RecorderTest.php`
- Test: `tests/integration/WooCommerce/RecorderConcurrencyTest.php`
- Test: `tests/integration/scripts/woo-action.php`

**Interfaces:**

- Consumes: `Db`, `History`, `ItemKey`, `Actor`, `RouteDetector`, `Fields`.
- Produces:

```php
interface Source {
	/** @return list<string> The history sources it owns. */ public function ids(): array;
	public function title(): string;
	/** Whether the current person may see it. */ public function isVisible(): bool;
	/** Existing items after $afterId, in ID order. @return list<Item> */ public function items( int $afterId, int $limit ): array;
	public function item( ItemKey $key ): ?Item;
	/** Stored values, never from a cache. Null marks a field the item doesn't have. @param list<ItemKey> $keys @return array<string,array<string,?string>> keyed by (string) ItemKey; missing items are left out */
	public function read( array $keys ): array;
	/** The label of a history field, and a value as people read it. */
	public function fieldLabel( string $field ): string;
	public function display( ItemKey $key, string $field, string $value ): string;
	public function editUrl( ItemKey $key ): ?string;
}
final class Item { public function __construct( public readonly ItemKey $key, public readonly string $label, public readonly int $id ); }
final class Recorder { public function register(): void; public const SAVE_WAIT = 300; public const GONE = 'deleted'; }
```

**Fields.** Products and variations: `current_price` (`_price`), `regular_price`, `sale_price`, `sale_start` (`_sale_price_dates_from`), `sale_end` (`_sale_price_dates_to`), `status`. A variable product has only `status`; the others are null. Coupons: `discount_type`, `amount` (`coupon_amount`), `expires` (`date_expires`), `status`. A missing meta row reads as `''`. A deleted item is `status` = `deleted` with every other field null. When several rows exist for one meta key, the one with the lowest `meta_id` is used.

- [ ] **Step 1: Write the failing tests.** `woo-action.php` performs one named action in its own process as a given user, because recording happens when a request ends. Port the cases from the live tests listed in the spec:

  - Baseline then change, both old and new values recorded, for the first change to: a product by code, by `edit_post()` with the edit screen's fields, and by REST `PUT`; a variation; a coupon by code and by `edit_post()`; trash; permanent deletion; a scheduled publication (`wp_publish_post`); a scheduled sale starting (`wc_scheduled_sales()`).
  - The person's name and route are recorded; a REST call's route is `rest`; WooCommerce's background queue is `scheduled`.
  - A new product from an `auto-draft` has no blank first entry and its first entries are `WooCommerceBaseline`; opening Add New and leaving records nothing.
  - A placeholder price of 999,999,999,999,999 replaced in the same request is never recorded.
  - Changing a variation's price adds no price entry for its parent.
  - Direct meta edits record nothing here (the catch-up check finds them).
  - The save still succeeds, and the reason is logged, when the history table is missing and when its inserts fail.
  - Inside an open WooCommerce transaction (`wc_transaction_query( 'start' )`), the recorder doesn't commit it: rolling back undoes the caller's work.
  - `reusable_values_changed` fires once with the changes.
  - Concurrency: eight requests saving the same change record it once; with the item's lock held for 6 seconds, the save finishes its own work in under 2 seconds and the old price is still recorded; the session's lock wait time is back to its earlier value afterwards.

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** The recorder's rules, proven with a prototype on 2026-12-23:

```php
public function register(): void {
	// A hook named for coupons never runs: coupons share the general one with other WooCommerce data.
	add_action( 'woocommerce_before_data_object_save', fn( $object ) => $object instanceof \WC_Coupon && $this->begin( $object->get_id() ) );
	add_action( 'woocommerce_before_product_object_save', fn( $product ) => $this->begin( $product->get_id() ) );
	add_action( 'pre_post_update', fn( $id ) => $this->begin( (int) $id ) );
	foreach ( array( 'wp_trash_post', 'untrash_post', 'before_delete_post' ) as $hook ) {
		add_action( $hook, fn( $id ) => $this->begin( (int) $id ) );
	}
	add_action( 'transition_post_status', fn( $new, $old, $post ) => $this->begin( (int) $post->ID, (string) $old ), 1, 3 );
	add_action( 'woocommerce_after_product_object_save', fn( $product ) => $this->note( $product->get_id() ) );
	add_action( 'woocommerce_after_data_object_save', fn( $object ) => $object instanceof \WC_Coupon && $this->note( $object->get_id() ) );
	add_action( 'shutdown', array( $this, 'finish' ), 5 );
}

/** Before an item's first save in this request: remember what is stored, and write it down if the item has no history. */
private function begin( int $id, ?string $oldStatus = null ): void {
	$key = $this->keyFor( $id ); // null for any other post type
	if ( null === $key ) {
		return;
	}
	$this->note( $id );
	if ( isset( $this->begun[ (string) $key ] ) ) {
		return; // One attempt per item per request, so one short wait at most.
	}
	$this->begun[ (string) $key ] = true;
	$before = $this->source->read( array( $key ) )[ (string) $key ] ?? null;
	if ( null === $before ) {
		return;
	}
	if ( null !== $oldStatus ) {
		$before['status'] = $oldStatus;
	}
	if ( in_array( $before['status'], array( 'auto-draft', 'new' ), true ) ) {
		return; // New until the request ends: WordPress publishes it before WooCommerce saves the price.
	}
	$this->before[ (string) $key ] = $before; // In memory too, so a missed lock doesn't lose the old values.
	$this->db->locked(
		array( $key ),
		function () use ( $key, $before ): bool {
			$this->db->update( 'items', array( 'saving_at' => time() ), array( 'source' => $key->source, 'item' => $key->item ) );
			if ( array() === $this->history->latest( $key ) ) {
				$this->baseline( $key, $before );
			}
			return true;
		},
		1
	);
}
```

  `note()` stores the key, `Actor::current()` and route the first time an item is seen. `finish()` works through the noted items with a total waiting budget of three seconds (`max( 1, remaining )` for each lock; once the budget is used up, it logs how many items are left and stops, and the catch-up check records them). For each item, under its lock: read the stored values fresh; skip `auto-draft`; if there is no history and `before` has values, write them as the baseline first; then append what differs, as `WooCommerce` with the noted actor, or as `WooCommerceBaseline` by System when the item is new. An item that no longer exists is recorded as deleted.

  Wrap `begin()` and `finish()` in `try`/`catch ( \Throwable )` that logs and returns. If `Schema::isReady()` is false, the recorder logs once and does nothing.

  `baseline()` and every comparison use `Fields::changed()`, so null fields are never recorded. `WooCommerceSource::read()` uses one query for posts and product types and one for meta, for up to 200 items. It is registered only when `class_exists( 'WooCommerce' )` on `plugins_loaded`.

- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: record WooCommerce price and coupon changes as they are saved`.

---

### Task 9: Catch-up check and WooCommerce shortcodes

**Files:**

- Create: `reusable-values/src/WooCommerce/CatchUp.php`
- Create: `reusable-values/src/WooCommerce/PriceShortcode.php`
- Create: `reusable-values/src/WooCommerce/CouponShortcode.php`
- Modify: `reusable-values/src/Plugin.php`
- Modify: `docs/superpowers/specs/2026-12-23-reusable-values-design.md`
- Test: `tests/integration/WooCommerce/CatchUpTest.php`
- Test: `tests/integration/WooCommerce/PriceShortcodeTest.php`
- Test: `tests/integration/WooCommerce/CouponShortcodeTest.php`

**Interfaces:**

- Consumes: `WooCommerceSource`, `Recorder::SAVE_WAIT`, `History`, `Warning`.
- Produces: `CatchUp::batch( string $cursor ): CatchUpStep` (readonly `string $next`, empty when finished; `int $recorded`; `bool $failed`), `CatchUp::finishedAt(): ?int` from the option `reusable_values_catch_up_finished`, `CatchUp::BATCH = 200`; shortcodes `reusable_product_price` and `reusable_coupon_discount`.

- [ ] **Step 1: Write the failing tests.**

  - CatchUp: the first run records baselines for every product, variation and coupon and sets the finished time; a second run records nothing; a direct price edit is recorded as `WooCommerceCatchUp` with the user unknown; an item saved less than five minutes ago is left alone, and is checked when `saving_at` is older; an item in the history that is gone from the site is recorded as deleted; `auto-draft` items are skipped; a run that stops halfway restarts from the beginning; 450 items take three batches, and a batch with no differences takes no locks (count queries containing `FOR UPDATE`); eight simultaneous runs record a change once; a check run between someone's save and the end of their request keeps their name.
  - Prices: `$995` and `$995.50`; regular and sale; `show="sale"` empty with no sale price and before a scheduled sale starts; the lowest and highest prices of a variable product, and one price when they are equal; store tax display settings; drafts, trashed products, unpublished parents, unknown IDs and non-numeric IDs follow the unknown-name rule; brackets never appear in the output.
  - Coupons: `20%`, `12.5%`, `$20`; an unknown discount type and an unpublished coupon follow the unknown-name rule; the coupon's code is in neither the output nor the manager's warning.

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** The cursor is `live:<id>` and then `gone:<source>:<item>`. Each batch reads up to 200 items and their latest history in bulk without locks, then for each one that differs takes its lock, checks `saving_at`, reads both again and records what still differs. If a lock can't be had within one second, that item is left for the next check. Prices use `wc_get_price_to_display()` and `wc_price()` with `decimals` 0 when the rounded amount has no cents. A variable product uses `get_variation_prices( true )`, and for `sale` only the variations whose sale price is below their regular price. The coupon shortcode uses `percent`, `fixed_cart` and `fixed_product`.

- [ ] **Step 4: Update the spec.** In **Shortcodes** under WooCommerce, replace "A product with no sale price shows nothing for `show="sale"`." with "`show="sale"` shows nothing for a product with no sale price, or whose sale isn't on, because customers don't pay that price."

- [ ] **Step 5: Run, see them pass, `composer check`, and commit** `feat: add the catch-up check and the price and discount shortcodes`.

---

### Task 10: Where a value is used

**Files:**

- Create: `reusable-values/src/Usage/UsageSearch.php`
- Create: `reusable-values/src/Usage/UsageHit.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Usage/UsageSearchTest.php`

**Interfaces:**

- Consumes: `ShortcodeText::names()`, `ValueStore::all()`.
- Produces: `UsageSearch::find( string $name ): array` of `UsageHit` (readonly `string $kind` — `content`, `widget` or `value`; `string $title`; `string $detail`, such as the post type and status; `?string $url`).

- [ ] **Step 1: Write the failing tests.** Found in: a published, draft, pending, private and scheduled page; an excerpt; a product; a synced pattern; a template part; a block-editor paragraph where the quotes are encoded as `\u0022`; a text widget; a block widget; another formatted value. Not found: `prep-hours` when only `prep-hours-online` is used; an escaped `[[reusable_value …]]`; trashed posts; revisions. A value inside itself through another is listed once. Titles are returned as plain text.

- [ ] **Step 2: Run and see them fail.**

- [ ] **Step 3: Write the code.** Post types are `get_post_types( array( 'public' => true ) )` plus `wp_block`, `wp_template` and `wp_template_part`; statuses `publish`, `draft`, `pending`, `private`, `future`. Select IDs, content and excerpt `WHERE ( post_content LIKE '%[reusable_value%' OR post_excerpt LIKE … ) AND ID > %d ORDER BY ID LIMIT 200`, and let `ShortcodeText::names()` decide. Widgets are the options `widget_text`, `widget_block` and `widget_custom_html`. Inactive widgets are included, and `detail` says so, because they can be put back.

- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: find where a value is used`.

---

### Task 11: The admin page: list, add, edit and delete

**Files:**

- Create: `reusable-values/src/Messages.php`
- Create: `reusable-values/src/Admin/Page.php`
- Create: `reusable-values/src/Admin/Tab.php`
- Create: `reusable-values/src/Admin/ValuesTab.php`
- Create: `reusable-values/src/Admin/ValueForm.php`
- Create: `reusable-values/src/Admin/UsageAjax.php`
- Create: `reusable-values/src/Admin/Notices.php`
- Create: `reusable-values/src/Admin/Help.php`
- Create: `reusable-values/assets/admin.js`
- Create: `reusable-values/assets/admin.css`
- Create: `docs/staff-guide.md`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Admin/AdminTestCase.php`
- Test: `tests/integration/Admin/ValuesTabTest.php`
- Test: `tests/integration/Admin/NoticesTest.php`
- Test: `tests/integration/Admin/UsageAjaxTest.php`
- Test: `tests/unit/HelpMatchesGuideTest.php`
- Test: `tests/unit/MessagesTest.php`

**Interfaces:**

- Consumes: `ValueStore`, `Outcome`, `Validator`, `UsageSearch`, `Registry`, `Reader`, `History`, `ValueRenderer::plain()`, `Access`.
- Produces: `Messages::text( string $code, array $params = [] ): string`, `Messages::templates(): array<string,string>` (with `{min}`, `{max}` and `{max_length}` placeholders, given to the browser); `interface Tab { public function slug(): string; public function title(): string; public function isVisible(): bool; public function handle(): void; public function render(): void; }`; `Page::url( array $args = [] ): string`; `Page::register(): void`; `AdminTestCase::open( array $get, array $post = [] ): string` (runs `handle()` then `render()` and returns the HTML; redirects throw a `RedirectException` holding the URL).

**Page rules:**

- `add_menu_page` with `manage_reusable_values`, slug `reusable-values`, icon `dashicons-editor-quote`. The spec's one-line description is under the `<h1>`, and **How reusable values work** is beside it.
- `load-{hook}` runs, in this order: `installIfNeeded`, the outside-change check for every value, then the current tab's `handle()`. Only the action that `handle()` recognizes is processed, after `check_admin_referer()` and `Access::canManage()`.
- A refused save shows the form again with what was typed, and the errors. A successful one redirects with a notice key (`added`, `saved`, `deleted`, `restored`, `unchanged`), never free text in the URL.
- If the tables aren't ready, the page shows an error with the reason and no forms.

**List.** Columns: label (links to edit), current value (`plain()`, shortened to 100 characters), type, last changed (time in the site's zone, and by whom, from the latest history entry), and **Copy shortcode**. A `Required` tag on required values, and a `Problem` tag where `Reader::problems()` has one. Search filters by label, name and value on the server (`s` parameter). An empty list explains how to add the first value.

**Form.** Name (add only), type (add only, changes the fields shown), value, limits, label, description, reason. Value fields: number → one text input with `inputmode="numeric"`; range → two; short text → one-line input; formatted → `wp_editor()` with `media_buttons` false, `teeny` true and only bold, italic, link and list buttons; email and web link → text inputs (not `type="email"`, whose rules differ). Each input has a `<label>`, its description, and an error element `id="{field}-error"` tied by `aria-describedby`, with `aria-invalid` when wrong. An error summary with `role="alert"` and links to the fields is at the top and takes focus after a refused save. For required values, limits, label and description are shown as text, with the reason they can't be edited. On `html_removed` the form shows the cleaned text and says what to do. On `changed_since` it shows the newer value beside what was typed, and carries the new version.

**Browser script.** `admin.js` uses `validateValue()` on `input` and TinyMCE's `change keyup` events. It writes the message to the error element, sets `aria-invalid`, and disables Save while any field is invalid (the server still decides). Untouched required fields don't show errors before the person has typed or left them, but Save is disabled. It fetches usage (`wp_ajax_reusable_values_usage`, nonce, permission), fills the **Where it is used** list, and enables Delete only when the answer is an empty list. If the request fails, it says so and offers **Try again**. **Copy shortcode** uses the clipboard API with a selection fallback and announces "Copied" through `wp.a11y.speak()`.

**Delete popup.** A native `<dialog>` with `aria-labelledby` and `aria-describedby`. It shows the label, name and current value, that the history is kept and that the value can be brought back from it, and the usage search's limits. Buttons **Delete value** and **Cancel**; `showModal()`, focus on Cancel, Escape closes, focus returns to the Delete button. Without JavaScript, Delete stays disabled.

**Notices** (administrators who can manage values, on every admin page, only when there is something to say): values whose `Reader::problems()` isn't empty; outside changes with an ID above the option `reusable_values_outside_seen`, with a dismiss link (nonce) that sets the option to the highest ID shown; registration failures; and, with WooCommerce on and `CatchUp::finishedAt()` null, the request to open the page. Take the last through a callable from `Plugin`, so `Notices` doesn't name WooCommerce classes.

**Help.** `Help::sections()` returns `array<string,array{title:string,html:string}>`: what the page does; adding a value; placing it on a page (with every shortcode, its options and where shortcodes don't work); restoring an earlier value; deleting; WooCommerce prices and coupons; backups; what the history can't see. It includes the limits of the usage search, that someone with database access can edit the history, and that a direct change is noticed only when the page is opened or the value is saved. `docs/staff-guide.md` has a `##` heading with the same title for each section, and the longer text, plus how to remove the tables on purpose.

- [ ] **Step 1: Write the failing tests.** Page and form: no permission stops with `wp_die`; a missing or wrong nonce changes nothing; add, edit and delete through posted forms; each refusal shows its message in the right element and keeps what was typed; the conflict screen; a required value's form has no limits inputs, and posted limits are ignored; escaping of `<script>` in every field, in the list, form, popup and notices; delete refused by the server when the value is in use; the version travels through the form. Usage: permission, nonce, results. Notices: each kind, dismissal, and none for an editor. `HelpMatchesGuideTest` compares the constant list `Help::TITLES` (section slug to English title, readable without WordPress) with the guide's `##` headings. `MessagesTest` checks that every error code used in `Core/` and the store has a message; keep the codes in one constant list, `Messages::CODES`.
- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Write the code** to the rules above. Output is escaped where it is printed. Read each posted key by name with `wp_unslash()`.
- [ ] **Step 4: Open the page in the test site** (`http://localhost:8095/wp-admin/admin.php?page=reusable-values`, user `admin`) and check that it loads with no PHP notices in `/tmp/wp-debug.log` (`docker compose exec wordpress cat /tmp/wp-debug.log`).
- [ ] **Step 5: Run, see them pass, `composer check`, and commit** `feat: add the admin page for adding, editing and deleting values`.

---

### Task 12: History, restoring and the WooCommerce tab

**Files:**

- Create: `reusable-values/src/Admin/HistoryTab.php`
- Create: `reusable-values/src/Admin/HistoryCsv.php`
- Create: `reusable-values/src/Admin/WooCommerceTab.php`
- Create: `reusable-values/src/Admin/CatchUpAjax.php`
- Create: `reusable-values/src/Admin/EntryView.php`
- Create: `reusable-values/src/Core/CsvCell.php`
- Modify: `reusable-values/src/Admin/ValueForm.php`
- Modify: `reusable-values/src/Admin/ValuesTab.php`
- Modify: `reusable-values/src/Admin/Page.php`
- Modify: `reusable-values/src/Plugin.php`
- Modify: `reusable-values/assets/admin.js`
- Modify: `reusable-values/assets/admin.css`
- Test: `tests/unit/Core/CsvCellTest.php`
- Test: `tests/integration/Admin/HistoryTabTest.php`
- Test: `tests/integration/Admin/HistoryCsvTest.php`
- Test: `tests/integration/Admin/WooCommerceTabTest.php`
- Test: `tests/integration/Admin/CatchUpAjaxTest.php`

**Interfaces:**

- Consumes: `History::page()`, `HistoryQuery`, `Sources`, `Source`, `CatchUp`, `ValueStore::restoreVersion()`, `Page`, `Tab`.
- Produces: `CsvCell::safe( string $text ): string`; `EntryView` (one history entry as display text, shared by the table, the CSV and the value's own history).

**Boundary.** `Admin/WooCommerceTab.php` and `CatchUpAjax.php` don't call WooCommerce: they take a `Source` and callables. The visible title comes from `Source::title()`.

- [ ] **Step 1: Write the failing tests.**

  - `CsvCell`: text starting with `=`, `+`, `-`, `@`, tab or a line break gets a leading `'`; `-5` and `-5.25` don't; ordinary text is unchanged.
  - History: filters by source, item, change type, user and date (the site's days, converted to UTC), 50 rows a page by ID; "none" and blank look different; System and unknown users; the change type's plain label; the route; restores grouped by a link that filters to their number; rows about products and coupons, and those filter choices, are absent without `manage_woocommerce`, even with a hand-written URL.
  - Restore: **Restore this value** appears on a value's `value` entries that hold a value other than the current one; it opens a confirmation form (nonce, version, reason) and restores; a deleted value's entries offer **Bring back**; refusals show their message.
  - CSV: the same filters and permissions, a UTF-8 byte order mark, UTC and local time columns, all rows (test with 2,500), coupon codes absent (coupons appear as `Coupon 456`).
  - WooCommerce tab: rows with live values, edit links and coupon codes on screen; hidden without `manage_woocommerce`; paged by 100; search by name or ID; shows when the last check finished.
  - Catch-up requests: nonce and both permissions; returns the next cursor; the script loops until it is empty.

- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Write the code.** The CSV is streamed in chunks of 1,000 entries through `php://output` from `handle()`, before any page output. The catch-up starts from `admin.js` when any tab of the page opens and WooCommerce data is visible to the person. Progress is announced in a `role="status"` element; if it recorded anything and the person is on the History or WooCommerce tab, a **Show the new entries** link reloads.
- [ ] **Step 4: Run, see them pass, `composer check`, check the tabs in the test site, and commit** `feat: add the history, restoring and WooCommerce tabs`.

---

### Task 13: Backup and restore

**Files:**

- Create: `reusable-values/src/Backup/Exporter.php`
- Create: `reusable-values/src/Backup/BackupFile.php`
- Create: `reusable-values/src/Backup/RestorePreview.php`
- Create: `reusable-values/src/Backup/PreviewRow.php`
- Create: `reusable-values/src/Admin/BackupTab.php`
- Modify: `reusable-values/src/Store/ValueStore.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Backup/ExporterTest.php`
- Test: `tests/integration/Backup/RestoreTest.php`
- Test: `tests/integration/Admin/BackupTabTest.php`

**Interfaces:**

- Consumes: `ValueStore::restoreBackup( array $chosen, int $seenLatestId, string $file, Actor $actor )`, `RestoreItem` (readonly `string $name, Type $type, string $value, string $limits, string $label, string $description`, all as stored), `Sources`, `History::latestIdOfSource( 'value' )`.
- Produces: `Exporter::write( callable $print ): void`; `BackupFile::parse( string $json ): BackupFile|string` (an error code); `RestorePreview::of( BackupFile $file ): RestorePreview` with `list<PreviewRow> $rows` and `int $seenLatestId`. `PreviewRow` has `string $name`, `string $status` (`add`, `change`, `same`, `cannot`), `?string $reason`, `bool $required`, `bool $checked`, and old and new display text.

**File format:**

```json
{
  "format": "reusable-values-backup",
  "format_version": 1,
  "created_at": "2026-12-24T12:00:00Z",
  "plugin_version": "0.1.0",
  "values": [ { "name": "prep-hours", "type": "whole-number", "value": "10", "limits": {"min": 0, "max": null}, "label": "…", "description": "…" } ],
  "woocommerce": [ { "source": "coupon", "item": "456", "fields": { "amount": "20" } } ],
  "history": [ { "id": 1, "source": "value", "item": "prep-hours", "field": "value", "old": null, "new": "10", "change_type": "Create", "user_id": 1, "user_name": "…", "created_at": "…Z", "reason": "", "route": "admin", "restore_id": null, "restore_file": null } ]
}
```

- [ ] **Step 1: Write the failing tests.**

  - Export: valid JSON with every value and entry (test with 2,500 entries); no WooCommerce data or history without `manage_woocommerce`; no coupon code anywhere in the file; permission and nonce.
  - Parse: not JSON, another format name, a newer `format_version`, missing keys, wrong types, a name listed twice, and more than 5 MB are each refused with a message; unknown extra keys are ignored.
  - Preview: each status and reason, including a type that differs from the site's or from a deleted value's, a value outside its own limits, a required value outside the code's limits, and damaged limits; required changes start unchecked and the rest checked; for a required value only the value is compared; previewing changes nothing.
  - Restore: only checked rows are written, all `RestoreBackup`, sharing one number and the file name; everything or nothing when one write fails (trigger as in Task 5); refused with a new preview when any value was added, edited, deleted or directly changed after the preview; two values that would contain each other are refused together, but one of them alone is accepted; a required value's limits, label and description never change; a value missing from the file is left alone; an expired preview asks for the file again; a preview made by one person can't be confirmed by another.
  - Round trip: export, delete two values, change one, restore, and the values match the file.

- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Write the code.** The exporter prints piece by piece, never holding the whole history. The upload is read from its temporary file, checked with `is_uploaded_file()`, never moved into the uploads folder. The parsed values, the file name (`sanitize_file_name`, 255 characters) and `seenLatestId` go in a transient `reusable_values_preview_{user ID}_{random 20 characters}` for one hour; the confirm form carries only the random part and the checked names. `restoreBackup()` runs in one `write()` over the chosen names, compares `latestIdOfSource( 'value' )` with `$seenLatestId` after settling, checks every row again, applies all proposed includes to one map for the `Inclusion` check, and only then writes, using one `RestoreGroup`.
- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add backup and restore`.

---

### Task 14: Privacy, README and guides

**Files:**

- Create: `reusable-values/src/Privacy.php`
- Create: `README.md`
- Create: `reusable-values/readme.txt`
- Modify: `docs/staff-guide.md`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/PrivacyTest.php`
- Test: `tests/unit/DocsTest.php`

**Interfaces:**

- Consumes: `HistoryQuery` with `userId`, `EntryView`.
- Produces: WordPress personal-data exporter and eraser, both named `reusable-values`.

- [ ] **Step 1: Write the failing tests.** The exporter returns a person's entries in pages of 100 with `done`, and nothing for an unknown address. The eraser removes nothing and returns `items_retained` true with a message, or false when there are none. `DocsTest`: the README names both functions, both actions and all three shortcodes, and the version in `readme.txt` matches the plugin header.
- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Write the code and the documents.** README: what it does, requirements, installing by copying `reusable-values/`, the shortcodes, using values from code (the spec's example, with the `function_exists` fallback), the `reusable_values_changed` payload, site plugins, development commands, license. It says that deactivating or deleting the plugin keeps the tables. Suggested privacy-policy text goes through `wp_add_privacy_policy_content()`. Check every statement in the staff guide against the finished screens.
- [ ] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add personal data export and the documentation`.

---

### Task 15: Browser and security tests

**Files:**

- Create: `package.json`
- Create: `playwright.config.js`
- Create: `tests/browser/helpers.js`
- Create: `tests/browser/values.spec.js`
- Create: `tests/browser/history.spec.js`
- Create: `tests/browser/woocommerce.spec.js`
- Create: `tests/browser/public.spec.js`
- Modify: `.github/workflows/ci.yml`
- Modify: `README.md`
- Test: `tests/integration/SecurityTest.php`

**Interfaces:**

- Consumes: the finished plugin and test site at `http://localhost:8095`.
- Produces: `npx playwright test`, run on the host with Chromium only, one worker (the tests share one site).

- [ ] **Step 1: Write the browser tests.** They reset the plugin's data through `docker compose run --rm -T cli wp --allow-root eval-file …`, and sign in once with a saved state kept in `test-results/`.

  - Invalid input shows the message beside the field and disables Save; correcting it enables Save; add, edit, and see the value change on a public page.
  - A page saved by script with invalid data (Save enabled by hand) is still refused by the server.
  - The formatted-text editor: type, make bold, save, and see it on a page.
  - Delete popup: Cancel has the focus; Cancel, and Escape, close it and delete nothing; focus returns; Delete works; a value in use can't be deleted and the page using it is listed.
  - The help link opens the Help tab. Copy shortcode puts the right text on the clipboard.
  - The whole add form works with the keyboard alone, and `@axe-core/playwright` finds no serious or critical problem inside the plugin's part of each tab.
  - WooCommerce through the real edit screens: a new product has no blank first entry; changing its price records the old and new price and the person's name; a coupon's amount likewise; quick edit too.
  - History: filter, restore an earlier value, download the CSV. Backup: download, change a value, restore with the preview.
  - No console errors and no failed requests during any of these.

- [ ] **Step 2: Write `SecurityTest`.** For every form action, ajax action and download: no permission and a bad nonce are both refused and change nothing (one data provider over the full list, and a check that the list matches the hooks and actions registered, so a new one can't be missed). For every type, `"><script>alert(1)</script>` is either refused or appears escaped in the shortcode, list, form, history, CSV and notices. A coupon's code is absent from public output, both backups and the CSV.
- [ ] **Step 3: Run them,** fix what they find in the plugin (each fix with its own test), and add the CI `browser` job (`npx playwright install --with-deps chromium`).
- [ ] **Step 4: Run every suite from a clean site:** `docker compose down -v`, setup, `composer check`, integration, `node --test tests/js/`, `npx playwright test`. All pass.
- [ ] **Step 5: Commit** `test: add browser and security tests`.

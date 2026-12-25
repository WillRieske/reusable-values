# Reusable Values Plugin Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Spec:** `2026-12-23-reusable-values-design.md`

**Status:** implemented 2026-12-24

**Goal:** Build the WordPress plugin that stores typed reusable values, shows them through shortcodes, and keeps a permanent history of every change, including WooCommerce prices and coupons.

**Architecture:** A pure PHP core (types, limits, validation, inclusion, differences) with no WordPress calls. Around it, thin adapters: a locked InnoDB store that saves each change with its history entry, a reader and registry for other plugins, shortcodes, an isolated WooCommerce source, and an admin page. Browser validation repeats the core's rules, and one shared examples file tests both.

**Tech Stack:** PHP 8.2+, WordPress 6.8+, optional WooCommerce, MariaDB/MySQL InnoDB, plain JavaScript (no build step), PHPUnit 11, PHPStan, PHPCS (WPCS 3), Node's test runner, Playwright, Docker Compose.

## Global Constraints

- PHP 8.2 or later, WordPress 6.8 or later. WooCommerce is optional: nothing outside `src/WooCommerce/` may call it.
- `src/Core/` calls no WordPress function and uses no class outside `ReusableValues\Core`, apart from PHP's own.
- The plugin is the folder `reusable-values/`, copied unchanged by sites. Development files stay outside it.
- Namespace `ReusableValues\`, PSR-4 from `reusable-values/src/`. Every PHP file starts with `declare( strict_types=1 );`, and every file that WordPress could reach directly has `defined( 'ABSPATH' ) || exit;` (core files are exempt: they only declare classes).
- Text domain `reusable-values`. Every visible string is translatable and in American English.
- Permission `manage_reusable_values`. Every write checks it and a nonce. WooCommerce data also needs `manage_woocommerce`.
- Tables `{prefix}reusable_values`, `{prefix}reusable_values_history`, `{prefix}reusable_values_items`, all explicitly InnoDB and utf8mb4. History entries are never edited or deleted. The one exception is inside the transaction that creates them, to set the restore number.
- A failure in this plugin never blocks a WooCommerce save.
- No site's name, values or rules appear anywhere in the repository.
- Never bump the version or create a tag. The header says `0.1.0` from the start; the release happens after review.
- License header: GPL-2.0-or-later.
- If Docker isn't running, start it only with this machine's safe-start script. Never stop Docker by force.
- Never type a backslash-u escape with an editing tool: it becomes the real, often invisible, character. In PHP use `\x{2028}` with the `u` flag, and `'\\' . 'u0022'` for the six-character text. In JavaScript use `\xa0` and `String.fromCharCode( 0x2028, 0x2029 )`. In JSON use the real character. Afterwards check each file for unexpected characters outside ASCII.
- Unit and fitness tests share no state. The integration and browser suites run serially, because each shares one site.
- Logs go through `ReusableValues\Log::event()` as key and value pairs, never as prose.
- Follow `~/.claude/development-methodology.md` § Conventions, including *Unit test style*: a doc comment "When …, the method should …" with `Method under test: {@see Class::method()}`, `// region methodName` / `// endregion` groups, `// Arrange`, `// Act`, `// Assert` sections, and data providers for tests that differ only by values.
- Commits use conventional-commit messages with no attribution lines. Stage and commit in separate commands.

## Decisions made in this plan

The spec leaves these open. Each is the simplest rule that keeps its promises.

1. **Ranges are stored as JSON** (`[8,10]`), because `-3-5` can't be split reliably. People see `8–10`.
2. **Whole numbers** have at most 15 digits, so PHP and JavaScript agree on them. `007` and `-0` are refused, because accepting them would mean changing what was typed.
3. **Write order** of the five fields is type, limits, label, description, value. The value comes last, so replaying the history up to a value entry gives the complete state at that time.
4. **One extra lock row, `value:*`,** is taken by every write to this plugin's own values, before the item rows. Without it, two people could save A containing B and B containing A at the same moment.
5. **WooCommerce's own open transaction** is respected. Starting ours would commit theirs, so while one is open the plugin keeps old values in memory instead of locking.
6. **Square brackets in output are encoded** (`&#x5B;`), so a value can never cause another plugin's shortcode to run when a page builder processes content twice.
7. **A formatted value of one paragraph is shown without its `<p>`,** so it can sit inside a sentence.
8. **`show="sale"` shows a sale price only while the sale is on.** A price for a sale that hasn't started isn't what customers pay. This narrows the spec's wording, and Task 9 updates the spec.
9. **Restoring a backup is refused if any value changed since the preview,** found by comparing the latest value-history ID.
10. **A save that finds the same text again after removing disallowed HTML is accepted.** Changes of spelling only, such as `&` to `&amp;`, don't count as removal.
11. **WooCommerce saves are recorded only when a recorded field changes.** Each customer order saves stock, and those saves must cost nothing here.
12. **Grouped products are status-only, like variable ones,** because WooCommerce copies their prices from their children.

## File structure

```text
reusable-values/                     the plugin; everything a site copies
  reusable-values.php                header, constants, autoloader, start
  functions.php                      the two public functions
  src/Core/                          pure rules
  src/Store/                         Db, Schema, History, ValueStore, records
  src/Registry/                      Registration, Registry, Reader, Sync
  src/Shortcode/                     ValueRenderer, ValueShortcode
  src/Source/                        Source interface, Item, Sources, ValueSource
  src/WooCommerce/                   WooCommerceSource, Recorder, CatchUp, shortcodes
  src/Usage/                         UsageSearch
  src/Backup/                        Exporter, BackupFile, RestorePreview
  src/Admin/                         page, tabs, forms, notices, help
  src/Privacy.php  src/Plugin.php  src/Access.php  src/Messages.php  src/ChangeLog.php  src/Log.php
  assets/validation.js  assets/admin.js  assets/admin.css
docker/                              throwaway development site
tests/unit  tests/fitness  tests/integration  tests/js  tests/browser
tests/examples/validation.json       shared by PHP and JavaScript
docs/user-guide.md  README.md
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
- Create: `infection.json5`
- Create: `phpcs.xml.dist`
- Create: `phpstan.neon.dist`
- Create: `phpunit.xml.dist`
- Create: `phpunit.integration.xml.dist`
- Create: `compose.yaml`
- Create: `docker/tools/Dockerfile`
- Create: `docker/setup.sh`
- Create: `docker/run-without-woocommerce.sh`
- Create: `reusable-values/reusable-values.php`
- Create: `reusable-values/src/Plugin.php`
- Test: `tests/bootstrap.php`
- Test: `tests/fitness/BoundariesTest.php`
- Test: `tests/integration/bootstrap.php`
- Test: `tests/integration/IntegrationTestCase.php`
- Test: `tests/integration/PluginLoadsTest.php`
- Test: `tests/integration/scripts/_common.php`

**Interfaces:**

- Consumes: nothing.
- Produces: `ReusableValues\Plugin::boot( string $file ): void`; constants `REUSABLE_VALUES_FILE`, `REUSABLE_VALUES_VERSION`; test base class `ReusableValues\Tests\Integration\IntegrationTestCase` with:
  - `runWp( string $script, array $args = array(), array $env = array() ): string`
  - `startWp( string $script, array $args = array(), array $env = array() ): array` (returns the process handle and its pipes)
  - `finishWp( array $handle ): string` (returns standard output)
  - `waitForLine( array $handle, string $line, int $seconds = 30 ): void`
  - `release( string $startFile ): void`
  - `cookiesFor( int $userId ): array`
  - `asManager(): int` and `asVisitor(): void`
- Produces: `tests/integration/scripts/_common.php`. Every script in that folder requires it. It prints `ready`, then waits until the file named in the environment variable `START_FILE` exists. It also reads `PAUSE_BEFORE_FINISH` (seconds) and sleeps that long in a `shutdown` action at priority 1.
- Produces: the PHPUnit group `woocommerce`. Every test class that needs WooCommerce has it. There is no other group.
- Produces: the commands below, used by every later task.

Commands (run from the repository root):

```bash
docker compose run --rm -T php composer install --no-interaction --no-progress   # once, and after composer.json changes
docker compose run --rm -T php composer check      # phpcs, phpstan, unit and fitness tests
docker compose run --rm -T php composer mutate     # Infection on src/Core; not part of check
docker compose run --rm -T cli sh /app/docker/setup.sh   # once: install the test site
docker compose run --rm -T cli php /app/vendor/bin/phpunit -c /app/phpunit.integration.xml.dist [--filter X]   # everything, WooCommerce active
docker compose run --rm -T cli sh /app/docker/run-without-woocommerce.sh   # WooCommerce deactivated, --exclude-group woocommerce, then reactivated
node --test tests/js/validation.test.js            # Task 12 adds tests/js/catch-up.test.js to this command, the hook and CI
```

Unit and fitness tests share no state. The `integration` suite runs serially, because every test shares one database.

- [x] **Step 1: Copy the shared configuration.** Copy `.gitlint` and the pre-commit base, gitlint, markdownlint and gitleaks hooks from the standard development configuration. `.gitattributes` is `* text=auto eol=lf`. `.gitignore` lists `vendor/`, `node_modules/`, `test-results/`, `playwright-report/`. `.markdownlint-cli2.jsonc` uses the standard configuration plus `"MD024": {"siblings_only": true}`, ignoring `vendor/**`, `node_modules/**`, `reviews/**`, `.claude/**`. `.claude/gate.json` is `{"lint": [["pre-commit", "run", "--all-files"]]}`.

  Local hooks in `.pre-commit-config.yaml`: `php` (`docker compose run --rm -T php composer check`, types php/json/xml/yaml), `js` (`node --test tests/js/validation.test.js`, files `^(tests/(js|examples)|reusable-values/assets)/`), and, with `stages: [pre-push]`, `integration`. The `integration` hook runs both integration commands above: the full run, then `run-without-woocommerce.sh`. All use `language: system` and `pass_filenames: false`. Set `default_install_hook_types: [pre-commit, commit-msg, pre-push]`.

- [x] **Step 2: Write the containers.** `docker/tools/Dockerfile` is the standard one, with two changes. It starts `FROM php:8.2.30-cli-alpine` (the newest 8.2 patch release; check the tag exists), so checks run on the oldest supported PHP. It keeps `COPY --from=composer:2.10.3 /usr/bin/composer /usr/bin/composer`. It also installs `pcov` (`pecl install pcov`, then `docker-php-ext-enable pcov`) for Infection. `compose.yaml`:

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
    image: ${WORDPRESS_IMAGE:-wordpress:7.1.2-php8.4-apache}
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
    image: ${WPCLI_IMAGE:-wordpress:cli-2.12.0-php8.4}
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

  `vendor` is a named volume, so it is empty on the first run. Run `composer install` (see Commands) before `composer check` and before any integration run.

- [x] **Step 3: Write `docker/setup.sh` and `docker/run-without-woocommerce.sh`.** `setup.sh` must be safe to run twice. With `W="php -d memory_limit=512M /usr/local/bin/wp --allow-root --path=/var/www/html"`: run `$W core is-installed ||` `$W core install --url=http://localhost:8095 --title="Test site" --admin_user=admin --admin_password=password --admin_email=admin@example.test --skip-email`. Unless the environment variable `WITH_WOOCOMMERCE` is `0` (WooCommerce 11 needs WordPress 7.0), install `woocommerce --version=11.1.2` unless present, activate it, and set `woocommerce_coming_soon` to `no`. Always activate `reusable-values`, set permalinks to `/%postname%/`, create user `editor` (role editor, password `password`) unless present, and `chown -R 33:33 wp-content/uploads`. `setup.sh` activates `reusable-values`, so it cannot succeed until Step 7 has created the plugin file.

  `run-without-woocommerce.sh` runs `$W plugin deactivate woocommerce`, then `php /app/vendor/bin/phpunit -c /app/phpunit.integration.xml.dist --exclude-group woocommerce "$@"`, keeps the exit status, runs `$W plugin activate woocommerce`, and exits with the kept status. It defines `W` the same way.

- [x] **Step 4: Write `composer.json`.** `require`: `php >=8.2`. `require-dev`: `phpunit/phpunit ^11.5`, `phpstan/phpstan ^2.2`, `szepeviktor/phpstan-wordpress ^2.0`, `php-stubs/woocommerce-stubs ~11.1.2`, `php-stubs/wp-cli-stubs ^2.11`, `wp-coding-standards/wpcs ^3.4`, `phpcompatibility/phpcompatibility-wp ^2.1.8`, `dealerdirect/phpcodesniffer-composer-installer ^1.2`, and `infection/infection` at one exact version (look up the newest release that supports PHPUnit 11 and pin it without a range). Set `"config": {"platform": {"php": "8.2.0"}, "sort-packages": true, "allow-plugins": {"dealerdirect/phpcodesniffer-composer-installer": true, "infection/extension-installer": true}}`. Without `allow-plugins`, Composer 2 blocks the PHPCS installer in non-interactive runs. Autoload `ReusableValues\\` from `reusable-values/src/`; autoload-dev `ReusableValues\\Tests\\` from `tests/` (map each sub-namespace explicitly: `Unit`→`tests/unit/`, `Fitness`→`tests/fitness/`, `Integration`→`tests/integration/`). Scripts: `lint` = `phpcs`, `analyse` = `phpstan analyse --memory-limit=2G`, `test` = `phpunit`, `check` = all three, and `mutate` = `infection --threads=max --min-msi=0` (mutation testing). `infection.json5` mutates `reusable-values/src/Core` only, runs the `unit` suite and writes its log to `/tmp`. `mutate` is not part of `check`. Task 3 runs it once at its end.

  `phpstan.neon.dist`: level 8 over `reusable-values` and `tests`, WordPress extension, WooCommerce and WP-CLI stubs as `scanFiles`.

  `phpcs.xml.dist`: `WordPress-Extra`, `WordPress-Docs`, `PHPCompatibilityWP` with `testVersion` `8.2-`, `minimum_wp_version` `6.8`, text domain and prefix (`reusable_values`, `ReusableValues`) properties. PHPCS scans `reusable-values` and `tests`. Exclude `WordPress.Files.FileName` (PSR-4 names). Exclude the camelCase naming rules (`WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid`, `WordPress.NamingConventions.ValidVariableName`), because classes use camelCase methods and properties. More exclusions, each by path:

  - `WordPress.WP.AlternativeFunctions` in `reusable-values/src/Core/*` and `tests/*` (the core cannot call WordPress functions such as `wp_json_encode`, and tests need `mt_rand`).
  - `WordPress.Security.EscapeOutput` in `tests/*`.
  - `WordPress.DB.DirectDatabaseQuery` and `WordPress.DB.PreparedSQL*` (`PreparedSQL` and `PreparedSQLPlaceholders`) in `reusable-values/src/Store/Db.php` and in `tests/*`. Nowhere else.

  SQL lives in `Db.php`, `Schema.php`, `History.php`, `ValueStore.php` and `WooCommerceSource.php`, and every query goes through `Db` (`rows`, `single`, `insert`, `update`, `delete`, `run`) with table names as `%i` (WordPress 6.2 or later). If WPCS 3.4 flags `%i` on the first run, add one inline `phpcs:ignore` with a reason in `Db::prepare()` only.

  `phpunit.xml.dist` has the suites `unit` and `fitness`; `phpunit.integration.xml.dist` has `integration` with its own bootstrap. Both set `failOnWarning`, `failOnRisky`, `failOnEmptyTestSuite`, `failOnSkipped="true"`, `failOnIncomplete="true"` and a `/tmp` cache directory.

- [x] **Step 5: Write the failing tests.** `BoundariesTest` has three tests:

  1. Core purity: if `reusable-values/src/Core` exists, it must hold at least one PHP file; if it is absent, the test passes. Tokenize every file under it with `PhpToken::tokenize`. Fail on a function call that isn't in `get_defined_functions()['internal']`, on the variable `$wpdb`, on `global`, and on a `use` or fully qualified name outside `ReusableValues\Core` that isn't a PHP built-in class.
  2. WooCommerce isolation: in every other `src` file and the two root files, strip comments with the tokenizer, then fail on `/\bwc_\w+\s*\(|\bWC_\w+|\bWC\s*\(|\bwoocommerce_\w+|manage_woocommerce/`.
  3. Every plugin PHP file declares strict types. Every plugin PHP file outside `src/Core` also starts with `defined( 'ABSPATH' ) || exit;` after the `declare` line.

  `PluginLoadsTest`: the plugin is active and `Plugin` exists. It needs no WooCommerce, so it has no group. The integration bootstrap defines `WP_USE_THEMES` false, sets `$_SERVER['HTTP_HOST']`, requires `/var/www/html/wp-load.php` and Composer's autoloader, and stops with a clear message if the site isn't installed.

  `IntegrationTestCase::setUp()` empties the plugin's three tables if they exist, deletes options named `reusable_values_%` except the database version, removes posts it created (types page, post, product, product_variation, shop_coupon, wp_block, wp_template_part) and sets no user. `runWp()` runs `php -d memory_limit=512M /usr/local/bin/wp --allow-root --path=/var/www/html eval-file /app/tests/integration/scripts/<script> <args>` in its own process with `proc_open`, with stdin from `/dev/null`. It passes `array_merge( getenv(), $env )` as the environment, because an `$env` array alone would drop `PATH` and the `WORDPRESS_DB_*` variables. `startWp()` starts the same command and returns the handle and pipes. `finishWp()` reads standard output and closes the process. Both kill the process after 60 seconds and fail the test. `waitForLine()` reads the handle's output until a line equals `$line`, and fails the test after `$seconds`. `release()` creates the start file, so a script waiting in `_common.php` goes on. `cookiesFor()` returns the auth cookies of a user as a name-to-value array, for HTTP requests.

- [x] **Step 6: Run them and see them fail.** Run `composer install`, then `composer check`. Only `composer check` runs here, because `setup.sh` cannot succeed before Step 7 creates the plugin file. `PluginLoadsTest` is written now and first runs in Step 9.

- [x] **Step 7: Write the skeleton.** `reusable-values.php` has the full header (`Plugin Name: Reusable Values`, `Description: Text and numbers used in more than one place. Change them once and they change everywhere, with a permanent history.`, `Version: 0.1.0`, `Requires at least: 6.8`, `Requires PHP: 8.2`, `License: GPL-2.0-or-later`, `Text Domain: reusable-values`), the constants, a PSR-4 `spl_autoload_register` for `ReusableValues\`, and `Plugin::boot( __FILE__ )`. The plugin ships without Composer's autoloader.

- [x] **Step 8: Write CI.** Jobs, with action SHAs copied from the standard configuration. Every job that needs `vendor` runs `docker compose run --rm -T php composer install --no-interaction --no-progress` first.
  - `php`: build the tools image, install, `composer check`.
  - `js`: `node --test tests/js/validation.test.js` with the Node that `ubuntu-latest` ships and no `setup-node`. Skip-free.
  - `lint`: pre-commit with `SKIP: php,js,gitleaks`, and gitlint on new commits.
  - `integration`: `docker compose`, `composer install`, the setup command, the full integration run, then `run-without-woocommerce.sh`.
  - `oldest`: sets `WORDPRESS_IMAGE=wordpress:6.8-php8.2-apache` and `WPCLI_IMAGE` to the php8.2 variant of the CLI image. It runs `composer install`, then `setup.sh` with `WITH_WOOCOMMERCE=0`, then phpunit with `--exclude-group woocommerce`. It checks the "Requires at least: 6.8" promise.
  - `tag`: runs on `push` of tags `v*` only. It fails if the tag without its `v` differs from the `Version:` line in the plugin header.
  - `browser`: added in Task 15.
  - `secrets`: full-history gitleaks with the fail-closed checks from the standard configuration.

  `permissions: contents: read`.

- [x] **Step 9: Run everything and commit.** Run `composer install` (it creates `composer.lock`; commit it), then `composer check`. Run `setup.sh` after Step 7, then the integration suite, then `run-without-woocommerce.sh`. Expected: `composer check` and `PluginLoadsTest` pass, in both integration runs. Message: `build: add the plugin skeleton, checks and test site`.

> **As built (`abd974e`):** diverged — the start-file harness has its own tests (`HarnessTest`), keeps each script's output, error text and exit code (`ScriptState`, `errorsOf()`, `exitCodeOf()`), and `finishWp()`/`runWp()` return all standard output including the `ready` line; the `ABSPATH` guard comes after `namespace`; test posts are removed by an ID baseline that `setup.sh` stores; `run-without-woocommerce.sh` turns WooCommerce back on from an exit trap; also adds the `without-woocommerce` test group, a `composer validate` step in CI and more `phpcs.xml.dist` exclusions, each with its reason beside it; reason: a broken harness would make the later concurrency tests pass without testing anything, and PHP requires `namespace` right after `declare`.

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
- Test: `tests/examples/names.json`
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

final class InvalidLimits extends \InvalidArgumentException {
	public readonly string $reason; // 'limits_order' or 'limits_invalid' (not $code: Exception already has a numeric one)
	public readonly string $field; // 'min', 'max' or 'max_length'
}

final class Limits {
	public readonly ?int $min; public readonly ?int $max; public readonly ?int $maxLength;
	/** @param array<string,mixed> $limits Keys min, max or max_length. Missing max_length gets the type's default. @throws InvalidLimits */
	public static function fromArray( Type $type, array $limits ): self;
	/** Null when the stored text is damaged, including the text `[]`. */
	public static function fromJson( Type $type, string $json ): ?self;
	public function toJson(): string; // {"min":0,"max":100}, {"max_length":200} or exactly {}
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

final class Name { public static function isValid( string $name ): bool; } // /\A[a-z][a-z0-9-]{0,63}\z/D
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

- Never type a backslash-u escape in any tool: Edit and Write turn it into the real character. In PHP, write `\x{2028}` with the `u` flag. In JavaScript, write `\xa0` and build the line and paragraph separators with `String.fromCharCode( 0x2028, 0x2029 )`. In JSON files, write the real character. After writing a file, run `grep -nP '[^\x00-\x7e]'` on it. Only the full-width digits in the examples and the typographic quotes in `ShortcodeText.php` may match.
- Trim only these characters from both ends: space, tab, `\r`, `\n` and the no-break space (bytes `\xc2\xa0` in PHP, `\xa0` in JavaScript).
- Whole number: `/^(0|-?[1-9][0-9]{0,14})$/`.
- Range: each side follows the whole-number rule and both limits; stored as `[8,10]`.
- Short text: refuse the control characters `\x00` to `\x1f` and `\x7f`, and the line and paragraph separators (U+2028 and U+2029).
- Length counts Unicode code points (`mb_strlen( …, 'UTF-8' )`; `[ ...text ].length`). It counts the text as typed (after trimming), except for formatted text in PHP, which is measured after cleaning. JavaScript has no cleaner, so it counts the typed text and the server stays the authority.
- Default `max_length` when the key is missing: 200 for short text and 10,000 for formatted text. JavaScript applies the same defaults.
- Formatted text is blank when, after removing `/<[^>]*>/g` (JavaScript) or `strip_tags` (PHP), replacing `&nbsp;` with a space (JavaScript) or decoding entities with `html_entity_decode` (PHP), and trimming, nothing is left. JavaScript refuses it as `blank`.
- Email: `/^[A-Za-z0-9.!#$%&'*+\/=?^_\x60{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/`, at most 254 characters.
- Web link: `/^https?:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?(?:[\/?#][A-Za-z0-9\-~+_.?#=!&;,\/:%@$|*'()]*)?$/`, at most 2,000 characters. The path class holds characters `esc_url()` leaves unchanged, except `&` and `'`, which it writes as entities. Square brackets are not in the class, because `esc_url()` rewrites them to `%5B` and `%5D`. Also refuse `%0a` and `%0d` in any letter case, which `esc_url()` removes, and the text `;//`, which it rewrites to `://`.
- Limits: `min` and `max` are integers (or their canonical text) with at most 15 digits, `min` no higher than `max`. `max_length` is 1 to 1,000 for short text (default 200) and 1 to 100,000 for formatted text (default 10,000). An unknown key is `InvalidLimits`. A bad order has reason `limits_order` and field `min`; any other bad key or value has reason `limits_invalid` and the name of the field.
- `toJson()` writes keys in the order `min`, `max`, `max_length`. With no keys it returns exactly `{}`: use `json_encode( (object) array() )`, never `json_encode( array() )`, which gives `[]`.
- `sameMeaning()` treats a text as an object only if `json_decode( $text, false )` returns an `stdClass`. If both are objects, it casts canonical number text to integers, sorts keys and compares. Otherwise it compares the raw text. `fromJson( $type, '[]' )` returns null.
- Name: `/^[a-z][a-z0-9-]{0,63}$/` in JavaScript, which has no `\A` or `\z`. PHP uses `\A` and `\z` with `D`.

- [x] **Step 1: Write `tests/examples/validation.json` and `tests/examples/names.json`.** `validation.json` is an array of `{ "type", "limits", "input", "stored" }` for valid input and `{ "type", "limits", "input", "error" }` for invalid. Include at least these, and both sides of every limit:

  - Whole number: `10`, ` 10 ` (stored `10`), `0`, `-5`, `999999999999999`; invalid `1000000000000000`, `007`, `-0`, `+5`, `1.0`, `1,000`, `ten`, `１０` (full-width digits), empty, a single no-break space (write the real character); with limits 0 to 100: `0`, `100`, `-1`, `101`; with only a minimum; with only a maximum.
  - Range: `["8","10"]` stored `[8,10]`, `["10","10"]`, `["-3","5"]`; invalid `["10","8"]`, `["","10"]`, `["8",""]`, `["8","ten"]`, one side outside each limit.
  - Short text: plain, with `<b>` (kept as text), an emoji counted as one character at the exact limit, one over; invalid tab inside, line break inside, and a line separator character inside (write the real character). With `"limits": {}`: 200 characters valid and 201 characters invalid.
  - Email: `info@example.org`, `a.b+c@mail.example.co.uk`; invalid `info`, `info@example`, `info@@example.org`, `info @example.org`, `info@-example.org`, two addresses with a comma.
  - Web link: `https://example.org`, `http://example.org:8080/a?b=c#d`; invalid `example.org`, `ftp://example.org`, `javascript:alert(1)`, `https://`, `https://exa mple.org`, `https://example.org/"x`, `https://example.org/a[0]`, `https://example.org/a%0Ab`, `https://example.org/a;//b`.
  - Formatted text: `Hello <strong>you</strong>`; invalid spaces only, `<p>&nbsp;</p>` (blank), and one over the length. With `"limits": {}`: 10,000 characters valid and 10,001 invalid.

  `names.json` is an array of `{ "name", "valid" }`. Include `a`, `processing-days` and a 64-character name (valid); empty, `1a`, `Phone`, `a_b`, `a` followed by a real line break (write it as the JSON escape for a line feed), and a 65-character name (invalid).

- [x] **Step 2: Write the failing PHP and JavaScript tests.** Each reads the examples files and checks every row (`#[DataProvider]` in PHP, a loop of `test()` calls in JavaScript), asserting the validity, the stored text and the error code. `NameTest` and `validation.test.js` both read `names.json`. PHP uses a cleaner double that returns its input and removes nothing. PHP tests also cover:

  - `check()` returns `html_removed` with `cleaned` set when the cleaner removes something, and `not_text` for `"\xff"`.
  - Property test, seeded with `mt_srand( 20261224 )`. For each type, build each input by joining random fragments from a pool for that type: digits, `-`, spaces, the bytes `\xc2\xa0`, `@`, `.`, `://`, letters and an emoji. Make enough inputs that at least 50 per type are accepted, and assert that count. For each accepted input, assert `$validator->isStorable( $type, $limits, $stored )`, then run `$again = $validator->check( $type, $limits, $validator->fromNative( $type, $validator->toNative( $type, $stored ) ) )` and assert `$again->value === $stored`.
  - `fromNative( WholeNumber, '10' )`, `fromNative( WholeNumber, 10.0 )`, `fromNative( NumberRange, [1,2,3] )` and `fromNative( ShortText, 5 )` each throw `\InvalidArgumentException`.
  - `toNative( fromNative-then-check )` returns the same integer, range and text.
  - `isStorable()` is false for `"8–10"`, `[8, 10]` with a space, `["8","10"]` and `[10,8]` as ranges, and `" 10"` as a number.
  - `Limits`: each invalid case, with its `reason` and `field`; `sameMeaning( '{"min":0}', '{"min":"0"}' )` is true and key order doesn't matter; `sameMeaning( '{"min":0}', '{}' )` is false; `sameMeaning( '{}', '[]' )` is false; damaged JSON gives null, and so does `fromJson( $type, '[]' )`.
  - `Limits::toJson()`: for Email it is `{}`; for Whole number with min 0 and max 100 it is `{"min":0,"max":100}`.

- [x] **Step 3: Run both and see them fail.** `docker compose run --rm -T php composer test` and `node --test tests/js/validation.test.js`.

- [x] **Step 4: Write the code** to the rules above. The heart of `Validator::check()`:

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

- [x] **Step 5: Run both and see them pass,** then `composer check`.

- [x] **Step 6: Commit** `feat: add the value types, limits and validation rules`.

> **As built (`fa110cf`):** diverged — `InvalidLimits` has `$reason` instead of `$code`; formatted text is stored trimmed after cleaning; `Limits::fromArray()` refuses any key that doesn't suit the type; reason: PHP can't redeclare `Exception::$code` as a readonly string, and untrimmed cleaner output would make `isStorable()` disagree with `check()`.

---

### Task 3: Core shortcode parsing, inclusion, ranges and differences

**Files:**

- Create: `reusable-values/src/Core/ShortcodeText.php`
- Create: `reusable-values/src/Core/Inclusion.php`
- Create: `reusable-values/src/Core/RangeBelow.php`
- Create: `reusable-values/src/Core/Fields.php`
- Create: `reusable-values/src/Core/ChangeType.php`
- Create: `reusable-values/src/Core/Route.php`
- Create: `docs/mutation-survivors.md`
- Test: `tests/unit/Core/EnumsTest.php`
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
	/** @param array<string,?string> $old @param array<string,?string> $new Null or missing means none. @return array<string,array{0:?string,1:?string}> Keys in Fields::ALL come first, in write order. Other keys follow: first those of $new, in $new order, then those only in $old, in $old order. */
	public static function changed( array $old, array $new ): array;
}

enum ChangeType: string { /* the twelve codes in the spec's table, as cases with the same names and values */ }
enum Route: string { case Admin='admin'; case Rest='rest'; case Cli='cli'; case Scheduled='scheduled'; case Code='code'; }
```

- [x] **Step 1: Write the failing tests.** Cases:

  - `find()`: double, single and no quotes; extra spaces; attributes in any order and letter case; `[reusable_value/]`; `[reusable_values name="x"]` and `[reusable_value_x]` don't match; `[[reusable_value name="x"]]` is escaped and doesn't match; two in one line; a shortcode with no `name` is returned without that attribute.
  - `names()`: `processing-days` and `processing-days-online` are told apart; `name=&quot;x&quot;`, `name=&#34;x&#34;`, `name=&#x22;x&#x22;`, `name=&#8221;x&#8221;`, curly double quotes, `name=&#39;x&#39;`, `name=&apos;x&apos;` and curly single quotes are read as `x`. So is a name wrapped in the six characters backslash, u, 0, 0, 2, 2 (stored content can hold them); build that test string as `'\\' . 'u0022'`, never by typing the escape.
  - `loopThrough()`: itself; a chain of three; a diamond (no loop); a loop elsewhere that doesn't pass through `$start` gives null; names that don't exist are ignored; property test: on 300 seeded random graphs of up to 12 names it agrees with a simple reachability check, and always ends.
  - `from()`: `(10, null, '2')` gives `[8, 10]`; `'0'`, `'-1'`, `'2.5'`, `'two'`, `''` give null; `(2, null, '2')` gives null (lower end 0); `(10, 9, '2')` gives null; property test: every result has `1 <= low < high`.
  - `changed()`: returned in write order for the five value fields; for other keys, the keys of the new array first, then keys only in the old array, in old order (a deleted WooCommerce item); null against missing is no change; null against `''` is a change; `limits` compared with `Limits::sameMeaning()`.
  - `ChangeType` has exactly the twelve names of the spec's table, each case equal to its value. `Route` has exactly five cases, with the values `admin`, `rest`, `cli`, `scheduled` and `code`. Put these in `EnumsTest`.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** The pattern for `find()`:

```php
private const PATTERN = '/(\[?)\[reusable_value(?![\w-])([^\]]*?)\/?\](\]?)/';
private const ATTRIBUTE = '/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/';
```

  A match with both the opening and closing extra bracket is escaped and skipped. If only one is present, it isn't part of the shortcode: adjust the offset and length. The tag is matched in lower case only (WordPress's shortcodes are case-sensitive); attribute names are read in any case and lower-cased. `names()` first replaces `&quot;`, `&#34;`, `&#x22;`, `&#8220;`, `&#8221;`, `&#8243;`, `“`, `”`, `″` and the six-character text backslash, u, 0, 0, 2, 2 (write it in code as `'\\' . 'u0022'`) with `"`, and `&#039;`, `&#39;`, `&apos;`, `&#8216;`, `&#8217;`, `‘`, `’` with `'`.

  `loopThrough()` is an iterative depth-first search from `$start` with a visited set and a parent map.

- [x] **Step 4: Run, see them pass, and run `composer check`.** Then run `docker compose run --rm -T php composer mutate` once, for all of `src/Core`. Record every surviving mutant (file, line, mutation and why it is acceptable or which test it needs) in `docs/mutation-survivors.md`, and add a test for any survivor that shows a real gap.

- [x] **Step 5: Commit** `feat: add inclusion, range and difference rules to the core`.

> **As built (`2dc7f19`):** diverged — `range_below` also refuses a leading zero and more than 15 digits; `names()` skips a shortcode with an empty name; a control character in a Task 2 test label was replaced and tests were added to Task 2's files; reason: these match the whole-number rule, and the mutation run needed valid coverage XML and found real gaps. Mutation run: 16 survivors, all equivalent, in `docs/mutation-survivors.md`.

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
- Create: `reusable-values/src/Log.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/LogTest.php`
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
	/**
	 * Every query of the plugin goes through these six. Table names are %i placeholders.
	 * Each throws DbError on failure.
	 */
	public function insert( string $which, array $row ): int;
	public function update( string $which, array $row, array $where ): void;
	public function delete( string $which, array $where ): void;
	/** Runs one statement. Prepares it only when $args are given. */
	public function run( string $sql, mixed ...$args ): void;
	/** @return list<array<string,?string>> */
	public function rows( string $sql, mixed ...$args ): array;
	public function single( string $sql, mixed ...$args ): ?string;
}

final class Log {
	/** One line to error_log: "reusable_values " and a JSON object with the event and the context. */
	public static function event( string $event, array $context = array() ): void;
	// Event names: lock_failed, write_failed, value_unusable, recorder_skipped, catch_up_failed.
}

final class Schema {
	public const VERSION = 1;
	public function isReady(): bool;       // all three tables exist and are InnoDB; remembered for the request
	public function install(): bool;       // creates and upgrades; safe to run twice; clears the remembered isReady() answer
	public function installIfNeeded(): void; // only when the stored version is older or a table is missing; always checks the tables again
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
	/** The last type the value had, also after its deletion. Null for an unknown name. */
	public function lastType( ItemKey $item ): ?string;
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

- [x] **Step 1: Write the failing tests.**

  - Schema: installs all three as InnoDB; twice is safe; `isReady()` is false when one table is missing, and when one is MyISAM (`ALTER TABLE … ENGINE=MyISAM` in the test, then restore it); `isReady()` false, then `install()`, then `isReady()` true on one object; activation installs and gives administrators the permission; the option `reusable_values_db_version` is 1. With one table missing, an anonymous `wp_remote_get( 'http://wordpress/wp-admin/admin-post.php' )` creates nothing.
  - Log: with `ini_set( 'error_log', $tempFile )`, `Log::event( 'lock_failed', array( 'item' => 'a' ) )` writes one line that starts with `reusable_values` followed by a space and whose JSON decodes to `event` and `item`.
  - Db: `locked()` commits and returns the work's result; a thrown `DbError` rolls back everything and returns null; any other exception rolls back and is thrown again; `onCommit` runs only after a commit; `isBusy()` is true between `START TRANSACTION`, `BEGIN` or `SET autocommit = 0` run through `$wpdb->query()` and the matching end; `locked()` returns null while busy and leaves the other transaction open. `locked()` inside `locked()` throws `\LogicException`, and a row written before it by the outer work is rolled back. If the connection is replaced during the work (the test kills it from a second connection with `KILL`), the next write throws `DbError`, and `locked()` returns null.
  - Db in several processes. Every script requires `_common.php` (Task 1): it loads WordPress, prints `ready`, and waits for the file named in `START_FILE`. The test starts the scripts with `startWp()`, waits for `ready` from each with `waitForLine()`, and then calls `release()`. `hold-lock.php` prints `locked` from inside its work, and the test waits for that line before it goes on. The scripts add a `query` filter that sleeps 100 ms before each query that contains `FOR UPDATE` or reads the history table, so the requests overlap.
    - With `hold-lock.php` holding `product:1` for 4 seconds, `locked( …, 1 )` returns null in under 1.8 seconds, and `@@SESSION.innodb_lock_wait_timeout` is what it was before.
    - A killed holder frees the lock at once.
    - Two processes locking `[a, b]` and `[b, a]` ten times each, with a new start file for each round, both finish with no failure.
    - One more test calls `locked( [b, a], … )` in this process, records the `FOR UPDATE` queries through the `query` filter, and asserts the order `a`, `b`.
  - Db with the `items` table missing: `locked()` returns null and never runs the work.
  - History: `append()` writes one entry per field with user, route, reason and UTC time; null and `''` stay different; `latest()`, `stateAt()` and `latestId()`; `lastType()` for a live value, a deleted value (the type before the deletion) and an unknown name (null); two entries in one `RestoreGroup` share the first entry's ID; `page()` filters by each field and pages by ID; `latestOf()` for 300 items runs a constant number of queries (compare `$wpdb->num_queries`).
  - RouteDetector: each route, in this order. A request inside `action_scheduler_before_execute` is `Scheduled` until `action_scheduler_after_execute` or `action_scheduler_failed_execution`; so is one where `wp_doing_cron()` is true. Those hook names belong to Action Scheduler, a library other plugins also ship, and don't match the WooCommerce boundary test. An admin-ajax `save_variations` request by a logged-in person records route `Admin`. An admin-ajax request with nobody logged in is `Code`.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** `Db::locked()`, whose rules were proven by live tests on 2026-12-23 (see the spec's **Tested assumptions**):

```php
public function locked( array $items, callable $work, int $waitSeconds = 10 ): mixed {
	if ( $this->ownsTransaction ) {
		throw new \LogicException( 'Db::locked() was called inside itself.' );
	}
	if ( $this->isBusy() ) {
		return null; // START TRANSACTION would commit the other code's work.
	}
	$items   = $this->inLockOrder( $items ); // unique, sorted by (string) key
	$was     = null;
	$locking = true;
	$this->afterCommit = array();
	$this->ownsTransaction = true;
	$errors = $this->wpdb->suppress_errors( true );
	try {
		$was = (int) $this->single( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$this->run( 'SET SESSION innodb_lock_wait_timeout = ' . max( 1, $waitSeconds ) );
		foreach ( $items as $key ) {
			// Outside the transaction, so it exists for everyone before it is locked.
			$this->run( 'INSERT IGNORE INTO %i (source, item) VALUES (%s, %s)', $this->table( 'items' ), $key->source, $key->item );
		}
		$this->run( 'START TRANSACTION' );
		$this->threadId = $this->connectionId(); // mysqli_thread_id( $wpdb->dbh )
		foreach ( $items as $key ) {
			$found = $this->single( 'SELECT item FROM %i WHERE source = %s AND item = %s FOR UPDATE', $this->table( 'items' ), $key->source, $key->item );
			if ( null === $found ) {
				throw new DbError( "No row to lock for {$key}." ); // Locking a missing row protects nothing.
			}
		}
		$this->assertSameConnection(); // WordPress reconnects silently, and a new connection has no locks.
		$locking = false;
		$result  = $work();
		$this->run( 'COMMIT' );
		$this->assertSameConnection();
	} catch ( DbError $e ) {
		$this->wpdb->query( 'ROLLBACK' );
		Log::event( $locking ? 'lock_failed' : 'write_failed', array( 'items' => array_map( 'strval', $items ), 'message' => $e->getMessage() ) );
		$this->afterCommit = array();
		return null;
	} catch ( \Throwable $e ) {
		$this->wpdb->query( 'ROLLBACK' );
		$this->afterCommit = array();
		throw $e;
	} finally {
		$this->ownsTransaction = false;
		if ( null !== $was ) {
			$this->wpdb->query( 'SET SESSION innodb_lock_wait_timeout = ' . $was ); // Shared with everything else on the page.
		}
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

  `run()`, `rows()` and `single()` clear `$wpdb->last_error` first and throw `DbError` when it is set afterwards or the result is false. They prepare the SQL only when arguments are given, and `%i` stands for each table name. Only `Db.php` builds SQL strings (Task 1 excludes the `WordPress.DB.PreparedSQL*` sniffs there and nowhere else). `insert()`, `update()` and `delete()` also call `assertSameConnection()` while `$ownsTransaction` is true. It compares `mysqli_thread_id( $wpdb->dbh )` with the number noted after `START TRANSACTION` and throws `DbError` if they differ, because `wpdb::query()` reconnects and runs the query again, and the new connection has no transaction and no locks. One write can still be saved alone this way. The next outside-change check then records the difference. `isBusy()` comes from a `query` filter registered in the constructor: it looks at the first 40 characters of each query and tracks `START TRANSACTION`, `BEGIN`, `SET autocommit`, `COMMIT` and `ROLLBACK` (but not `ROLLBACK TO`), ignoring this class's own.

  Use `Db::insert()` (which calls `$wpdb->insert()`) for entries and values, never hand-built `INSERT`: it refuses text that doesn't fit instead of cutting it. `append()` sets `restore_id` by updating the first entry of a group inside the same transaction, and queues `ChangeLog::add()` with `onCommit()`.

  `lastType()` runs `SELECT COALESCE( new_value, old_value ) FROM %i WHERE source = %s AND item = %s AND field = 'type' ORDER BY id DESC LIMIT 1` through `Db::single()`.

  `Log::event()` calls `error_log( 'reusable_values ' . wp_json_encode( array_merge( array( 'event' => $event ), $context ) ) )` with one `phpcs:ignore` that gives the reason. Everything in the plugin logs through it.

  `RouteDetector::route()` reads its inputs when it is called and returns the first match: `Scheduled` (the Action Scheduler flag is set, or `wp_doing_cron()`), `Rest` (`REST_REQUEST` is defined and true), `Admin` (`is_admin()` is true, which includes admin-ajax, but for `admin-ajax.php` only when a person is logged in), `Cli` (`WP_CLI` is true), `Code` otherwise. `is_admin()` comes before `WP_CLI`, so a test can simulate an admin screen with `set_current_screen()`.

  `latestOf()` joins the history to `SELECT MAX(id) … GROUP BY source, item, field`, in chunks of 200 items.

  `Plugin::boot()` builds the objects once and registers: activation hook → `Schema::install()` and the permission for the administrator role; `admin_init` priority 1 → `installIfNeeded()`, only if `current_user_can( 'manage_reusable_values' ) || current_user_can( 'activate_plugins' )` (`admin-post.php` and `profile.php` run `admin_init` for visitors and subscribers, and a visitor's request never writes); `cli_init` → the same without the check. `ChangeLog::announce()` runs on `shutdown` at priority 20 and fires `do_action( 'reusable_values_changed', $changes )` with a list of arrays with the keys `source`, `item`, `field`, `old`, `new`, `change_type`, and only if there are any.

- [x] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add the tables, item locks and permanent history`.

> **As built (`de6c37f`):** diverged — `Db` checks the connection number after every call too, and its reads use `query()` so that a lost connection raises `DbError`; `isBusy()` also covers autocommit switched off; `onCommit()` runs at once outside a transaction; `HistoryQuery::$types` holds enum cases; `latestOf()` has a key for every requested item; `History` builds its own variable-length placeholder lists; `RouteDetector` has its own tests; `Schema::install()` also converts a table that is not InnoDB, because the locks and transactions need it; reason: WordPress reconnects inside its own call, and hides a failed read from `get_results()`.

---

### Task 5: The value store

**Files:**

- Create: `reusable-values/src/Store/StoredValue.php`
- Create: `reusable-values/src/Store/Draft.php`
- Create: `reusable-values/src/Store/Outcome.php`
- Create: `reusable-values/src/Store/ValueStore.php`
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
	/** @var list<string> The names in the loop; empty unless an error is `loop`. */
	public readonly array $loop;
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
	/** Compares every value with the history and records differences. @return list<Change> Empty when the write failed. */
	public function recordOutsideChanges( Actor $actor ): array;
	/** For future table upgrades. @param callable(StoredValue):array<string,string> $convert */
	public function convertAll( callable $convert, Actor $actor ): void;
	public function forget(): void; // drops the request's copy of all()
}
```

  Create `Registration` in this task as a plain readonly record (`string $name, Type $type, string $default (as stored), Limits $limits, string $label, string $description`) in `reusable-values/src/Registry/Registration.php`. `setRequired()` needs it, and Task 6 builds them. This task has no `register()`, no `restoreBackup()` and no `RestoreItem`: Task 6 adds `register()`, and Task 13 adds `RestoreItem` and `restoreBackup()`.

  The row checks live in one private method, `refusal( Draft $draft, ?StoredValue $current ): array`, which returns the errors (empty when the draft is fine) in this order: name, label, description, limits, value against the limits, and `type_differs_from_deleted` (when `$current` is null and `History::lastType()` for the name is another type). `create()`, `update()` and `restoreVersion()` call it, and so will `register()` (Task 6) and `checkBackupItem()` (Task 13). The loop check is separate: each caller runs it inside its `$work`, after the version check, in a private `loopThrough( string $name, Type $type, string $value ): list<string>` that returns the names of the loop, or an empty list.

**Refusal codes** beyond the validator's: `name_invalid`, `name_taken`, `type_differs_from_deleted`, `label_blank`, `label_too_long` (200), `description_blank`, `description_too_long` (1,000), `limits_exclude_value`, `limits_order`, `limits_invalid`, `loop` (the names are in `Outcome::$loop`), `changed_since` (conflict), `gone`, `required`, `in_use`, `nothing_to_restore`, `type_fixed`, `not_saved` (database failure or tables missing).

**Error keys:** `create()`, `update()` and `restoreVersion()` put a refusal of the value under the key `value`, including `loop`. `restoreBackup()` (Task 13) uses the key `form`. A `loop` refusal always sets `Outcome::$loop`.

**Times and users:** `create()` sets `created_at`, `created_by`, `modified_at` and `modified_by`. `update()` and `restoreVersion()` set `modified_at` and `modified_by`. An outside change sets `modified_by` to 0.

- [x] **Step 1: Write the failing tests** (`ValueStoreTest`). One region per method:

  - `create()`: writes five entries of type `Create`, all from none, in the order of `Fields::ALL`, and the row's version is the last one's ID. Refuses each invalid field, a taken name, and a deleted name with another type (the type comes from `History::lastType()`); accepts a deleted name with the same type. Sets `created_at`, `created_by`, `modified_at` and `modified_by`.
  - `update()`: records only what changed; a save that changes nothing saves nothing, records nothing and keeps the version; a wrong version is refused with `current` set; limits that exclude the value are refused; changing value and limits together is judged by the new limits. For a required value, `update()` ignores the draft's limits, label and description, checks the value against the registration's limits and writes only `value`; a draft with a changed label saves the value and leaves the label. `update()` sets `modified_at` and `modified_by`.
  - `delete()`: five `Delete` entries to none; refused when required, used, or changed since. Call `all()`, then in another process save `a` containing `b`, then `delete( 'b' )` with the real inclusion check is refused with `in_use`.
  - `restoreVersion()`: restores only the value for an existing one, keeping later entries; brings a deleted one back with all five fields from that time; refuses a value outside the current limits; after an outside change of type, restoring puts type and limits back; a form opened before a deletion is refused after the value is brought back. A required value is checked against the registration's limits. It sets `modified_at` and `modified_by`.
  - Formatted text: saving `a` containing itself, or closing a loop through two others, is refused with `loop`: `errors['value']` is `loop` and `Outcome::$loop` lists the names, for `create()`, `update()` and `restoreVersion()`. The loop check and the usage check run after the version check, inside the lock.
  - Atomicity: use two triggers in turn, dropped in `finally`. The first fails the history insert only when `NEW.field = 'value'`, so for create and delete, earlier entries already exist. The second fails the insert, update or delete on the values table. After each, assert that the value row and the history row count are both unchanged, and that the outcome is `not_saved`. Do this for create, update and delete.
  - `convertAll()`: writes `Upgrade` entries, and `recordOutsideChanges()` afterwards finds nothing.
  - `recordOutsideChanges()` returns the `Change` objects it recorded, and an empty list when the write fails (`not_saved`).
  - A row put back by hand with the same fields but an old version: the next save is not refused with `changed_since`. It gets the version of the latest entry, and the form carries that version.

- [x] **Step 2: Write `OutsideChangeTest`.** For each of value, type, limits, label and description changed by `$wpdb->update()`: one `OutsideChange` entry with the user unknown, a new version, and nothing on a second check. A row inserted directly gives five entries from none; a row deleted directly gives five to none. A direct change made after a form opened makes the save fail with `changed_since`, and the entry stays. Limits rewritten as `{"max":"100","min":"0"}` record nothing. Every normal operation in turn, followed by a check, records nothing.

- [x] **Step 3: Write `ValueStoreConcurrencyTest`** with separate processes: six saves of different values at one version give one saved and five `changed_since`; six simultaneous checks after one direct edit give one entry; two processes saving `a` to contain `b` and `b` to contain `a` give exactly one saved. Repeat each three times. Both scripts (`save-value.php`, `check-values.php`) require `_common.php` (Task 1): it loads WordPress, prints `ready`, and waits for the file named in `START_FILE`. The test starts them with `startWp()`, waits for `ready` from each with `waitForLine()`, and then calls `release()`. The scripts add a `query` filter that sleeps 100 ms before each query that contains `FOR UPDATE` or reads the history table, so the requests overlap.

- [x] **Step 4: Run and see them fail.**

- [x] **Step 5: Write the code.** Every write goes through one method:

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
	try {
		$done = $this->db->locked(
			$keys,
			function () use ( $names, $actor, $work ): Outcome {
				$this->settled = array();
				$current       = array();
				foreach ( $names as $name ) {
					$current[ $name ] = $this->settle( $name, $actor );
				}
				$this->forget(); // The copy may be older than the lock.
				return $work( $current );
			}
		);
	} finally {
		$this->forget(); // Also after an exception.
	}
	return $done ?? Outcome::refused( array( 'form' => 'not_saved' ) );
}

/** @var list<Change> Outside changes recorded by the current write(). */
private array $settled = array();

/** Records a direct database change, if there was one, and returns the row as it is now. */
private function settle( string $name, Actor $actor ): ?StoredValue {
	$row     = $this->readRow( $name ); // Ends with FOR UPDATE, so other code waits until the commit.
	$changed = Fields::changed( $this->history->latest( ItemKey::value( $name ) ), $row?->fields() ?? array() );
	if ( array() === $changed ) {
		// A wrong version column would block every save, so put it right.
		return null === $row || $row->version === $this->history->latestId( ItemKey::value( $name ) ) ? $row : $this->stampVersion( $name );
	}
	array_push( $this->settled, ...$this->history->append( ItemKey::value( $name ), $changed, ChangeType::OutsideChange, Actor::unknown( $actor->route ) ) );
	return $this->stampVersion( $name ); // sets version to the latest entry ID and reads the row again
}
```

  A refusal is returned, never thrown, so the transaction commits and the outside change stays recorded. The version used in every comparison is `History::latestId()` under the lock; the column is a copy for display and forms. `readRow()` reads the table, not the request's copy, through `Db::rows()` with `%i` for the table name, and inside `settle()` it ends with `FOR UPDATE`. `Fields::changed()` treats every field of a missing row as none. The loop check and the `$usedIn` search run inside `$work`, after the version check.

  `recordOutsideChanges()` first compares all rows with `latestOf()` without a lock (names from the table and from `existingValueNames()`). It selects the names that differ and the names whose `version` differs from their latest entry's ID. Then it calls `write()` with those names and a `$work` that returns `Outcome::nothing()`. It returns `$this->settled` if the outcome has no `not_saved` error, and an empty list otherwise.

  `WpHtmlCleaner::clean()` is `wp_kses()` with `p, br, strong, b, em, i, ul, ol, li` and `a` with `href, title, target, rel`, protocols `http, https, mailto, tel`. `removesAnything()` reads the input and the cleaned text with `WP_HTML_Tag_Processor::next_token()`. It compares the token types, tag names, closing flags, decoded attributes and decoded text (`get_modifiable_text()`), joining neighboring text tokens. If they are all equal, nothing was removed, so a spelling change such as `&` to `&amp;`, `'` to `&apos;` in an attribute, a lone `>` to `&gt;`, a changed quote style or `<br />` is not "removed". Test samples include an apostrophe in `title`, `&` in `href` and a lone `>`. The text stored is always the cleaner's output, and is stable: cleaning it again changes nothing (property test over 30 samples).

- [x] **Step 6: Run, see them pass, `composer check`, and commit** `feat: add the value store with version checks and outside-change detection`.

> **As built (`4e965a7`):** diverged — an accepted save that changes nothing returns `saved` true and `changed` false; refusals about the whole request (`changed_since`, `gone`, `required`, `in_use`, `nothing_to_restore`, `not_saved`) are under `form`, type refusals under `type`, `name_taken` under `name`, and `limits_exclude_value` under `limits`; `convertAll()` throws `DbError` when it can't save; an unclosed tag at the end of a text counts as removed HTML; `Validator::trim()` is public; reason: the plan left these keys open, and a silent failed upgrade would later look like an outside change.

---

### Task 6: Registering and reading values from code

**Files:**

- Create: `reusable-values/functions.php`
- Create: `reusable-values/src/Registry/Registry.php`
- Create: `reusable-values/src/Registry/ReadValue.php`
- Create: `reusable-values/src/Registry/Reader.php`
- Create: `reusable-values/src/Registry/Sync.php`
- Create: `reusable-values/src/Access.php`
- Modify: `reusable-values/src/Plugin.php`
- Modify: `reusable-values/src/Store/ValueStore.php`
- Modify: `tests/integration/IntegrationTestCase.php`
- Test: `tests/integration/Registry/RegistryTest.php`
- Test: `tests/integration/Registry/ReaderTest.php`
- Test: `tests/integration/Registry/SyncTest.php`
- Test: `tests/integration/fixtures/register-values.php`

**Interfaces:**

- Consumes: `ValueStore`, `Validator`, `ChangeLog`, `History::existingValueNames()`, `Log::event()`, `Registration` (Task 5), `Outcome` (Task 5).
- Produces:

```php
function reusable_values_register( string $name, array $args ): bool; // uses Plugin::registry() only
function reusable_values_get( string $name ): int|string|array|null;  // uses Plugin::reader() only

final class Plugin { public static function registry(): Registry; public static function reader(): Reader; /* and the rest from earlier tasks */ }

final class Registry {
	/** @return array<string,Registration> */ public function all(): array;
	public function get( string $name ): ?Registration;
	public function open(): void;
	/** For tests only: drops every registration. */
	public function clear(): void;
}
/** Readonly record. */
final class ReadValue { public function __construct( public readonly string $stored, public readonly Type $type, public readonly Limits $limits ); }
final class Reader {
	/** The usable stored text, the registered default as stored, or null. Logs a problem once per request. */
	public function stored( string $name ): ?ReadValue;
	/** @return array<string,string> Name => problem code: damaged, missing, type_mismatch */
	public function problems(): array;
}
final class Sync {
	public function run( Actor $actor ): void;
	/** @return array<string,string> Name => code: type_differs_from_deleted or not_saved. Filled by run() from Outcome::$errors. */
	public function failures(): array;
}
final class Access {
	public const MANAGE = 'manage_reusable_values';
	public static function canManage(): bool;
	/** An admin page opened by a manager, or a command-line request. */
	public static function isAdminRequest(): bool;
}
```

`ValueStore::register( Registration $registration, Actor $actor ): Outcome` (added to the class from Task 5) is the only new store method. `IntegrationTestCase::cookiesFor( int $userId ): array` (Task 1) is the helper that logs in real requests. This task uses it. If Task 1 does not have it yet, add it here.

- [x] **Step 1: Write the failing tests.** `fixtures/register-values.php` is a must-use plugin used in two ways: tests in the same process call `do_action( 'reusable_values_init' )` through `Registry::open()` after adding their own callback; tests that need a real request use `wp_remote_get( 'http://wordpress/…' )` with the fixture copied to `wp-content/mu-plugins/` and removed in `tearDown()`. Tests build their own `Registry` and `Reader` with `new`. Tests that use the global functions call `Plugin::registry()->clear()` and `remove_all_actions( 'reusable_values_init' )` in `tearDown()`.

  Real requests as an administrator or an editor send `IntegrationTestCase::cookiesFor( $userId )` through the `cookies` argument, with `'redirection' => 0`. The helper creates a token with `WP_Session_Tokens::get_instance( $id )->create( time() + HOUR_IN_SECONDS )`. It builds two `WP_Http_Cookie` objects with `wp_generate_auth_cookie( $id, $exp, 'auth', $token )` for `AUTH_COOKIE` and the same call with `'logged_in'` for `LOGGED_IN_COOKIE`. `/wp-admin/` needs the `auth` cookie and user detection needs the `logged_in` cookie. One cookie alone gives a redirect to the login page, and the test then proves nothing.

  - Registry:
    - Registering outside `reusable_values_init` fails with `_doing_it_wrong` (expect it with a `doing_it_wrong_run` listener).
    - So do each of these inside the hook: an unknown type, invalid limits, a default that breaks its limits, a missing label, a missing description, a name where `Name::isValid()` is false (`Processing Days`), a label of 201 characters and a description of 1,001 characters. Each returns false and calls `_doing_it_wrong`.
    - The same settings twice succeed quietly. Different settings twice fail and keep the first.
    - A label given with `__()` is the site language's even when the person's language differs. Add `add_filter( 'gettext', fn( $t ) => $t . '@' . determine_locale() )`. Set the user meta `locale` to `de_DE` on the current user, register in `reusable_values_init` and assert that the stored label ends with `@en_US`. (`switch_to_locale()` returns false for a language that isn't installed, and `en_US` is always allowed, so the filter is the only way to see the locale.)
  - Reader:
    - Every type's PHP value.
    - Unregistered and missing gives null.
    - Registered and not yet created gives the default with no log and no problem.
    - A stored value outside the code's tighter limits gives the default, one log line per request and a `damaged` problem. The log line is JSON after the prefix `reusable_values` followed by a space. The test decodes it and checks the keys `event` (`value_unusable`), `name` and `problem`.
    - A type mismatch gives the default and `type_mismatch`.
    - A registered value whose row was removed directly (its latest history entries say it exists) gives the default and `missing`. A registered value that was deleted through the plugin (its history says it was deleted) gives the default and no problem.
    - With the tables dropped it returns defaults and no visible error.
    - After `ValueStore::update()` in the same request, the next `stored()` call returns the new value.
  - Sync:
    - An administrator's page creates the value with five `Register` entries by System. A visitor's page, a visitor's `admin-ajax.php` request and a logged-in editor's admin page create nothing. A command-line request does.
    - Changed limits, label and description are each recorded once as `RegistrationUpdate`, the value isn't touched, and a second request records nothing.
    - Registering never overwrites a stored value, even if the code's default changes. A required value has default 10. A user saves 20. The code now registers default 15. The next admin request keeps 20 and records no entry.
    - A value removed directly is recorded as `OutsideChange` and then created again.
    - A value deleted with another type isn't created, and an administrator sees a notice. After this refused registration, `failures()` holds the name and the code `type_differs_from_deleted`. A write that fails holds `not_saved`.
  - `reusable_values_changed` fires once per request after everything is saved. A registered value is saved as 10, then changed to 20 with `ValueStore::update()`. The listener reads the value with `reusable_values_get()` and must see 20, not the default and not 10.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** `Registry::open()` runs on `init` at priority 5:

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

  `Plugin::registry()` and `Plugin::reader()` build their object once and return it. `functions.php` calls only those two and holds no state of its own.

  `Access::isAdminRequest()` is `( defined( 'WP_CLI' ) && WP_CLI ) || ( is_admin() && ! wp_doing_ajax() && is_user_logged_in() && current_user_can( self::MANAGE ) )`. Sync runs on `admin_init` at priority 20 and, on the command line, on `wp_loaded`. It compares registrations with `ValueStore::all()` and takes a lock only for names that differ. `ValueStore::register()` runs inside `write()`: a missing value is created with `Register` (after the type rule for deleted names); an existing one of the same type gets `RegistrationUpdate` for limits, label and description that differ. It never compares or changes the default or the stored value of an existing row. Both use `Actor::system()`. `Sync::run()` keeps each refused or failed registration in `failures()`, as name => code, taken from `Outcome::$errors`. `Plugin` passes `Sync::failures( … )` to `Notices` as a callable.

  The `Reader` keeps no value copy. It reads `ValueStore::all()`, which `forget()` clears. It keeps only a per-request list of logged names and one `existingValueNames()` result, which it reads once. It uses the registration's limits for a required value and the stored limits otherwise. `missing` means: the latest history entries say the value exists (the name is in `History::existingValueNames()`), and no row exists. A value never created, or deleted through the plugin, is "not created yet" and gives no problem. Log each unusable value once per request:

```php
Log::event( 'value_unusable', array( 'name' => $name, 'problem' => $code ) );
```

  `Log::event()` writes `error_log( 'reusable_values ' . wp_json_encode( … ) )` with its one `phpcs:ignore`, so this task adds no ignore of its own.

- [x] **Step 4: Run, see them pass, `composer check`, and commit** `feat: let other plugins register and read values`.

> **As built (`48a256a`):** diverged — adds `Registry::register()` and `Reader::native()` for the two public functions; an unknown settings key is refused with a developer warning; `Sync::failures()` can also hold `type_fixed`; its hook-up to the notices moves to Task 11; reason: the public functions need them, and the notices don't exist yet.

---

### Task 7: The value shortcode

**Files:**

- Create: `reusable-values/src/Shortcode/ValueRenderer.php`
- Create: `reusable-values/src/Shortcode/ValueShortcode.php`
- Create: `reusable-values/src/Shortcode/Warning.php`
- Modify: `reusable-values/src/Plugin.php`
- Modify: `docs/superpowers/specs/2026-12-23-reusable-values-design.md`
- Test: `tests/integration/Shortcode/ValueShortcodeTest.php`

**Interfaces:**

- Consumes: `Reader`, `ShortcodeText`, `RangeBelow`, `Access`, `HtmlCleaner`.
- Produces:
  - `ValueRenderer::render( string $name, array $atts ): string` (safe HTML).
  - `Warning::html( string $message ): string`. It applies `esc_html()` to `$message`, so callers pass plain text. It returns an empty string for people who can't manage values, otherwise `<span class="reusable-values-warning" role="note">…</span>`.
  - `public static ValueRenderer::plain( Type $type, string $stored ): string`, the text people see in tables and the history (`8–10` for a range). For formatted text it replaces `<br>`, `</p>` and `</li>` with a space, calls `wp_strip_all_tags()`, decodes with `html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' )`, collapses white space and trims. Callers escape the result with `esc_html()`.

- [x] **Step 1: Write the failing tests.**

  - Every type through `do_shortcode()`, including a range (`8–10`, and `10` when equal) and escaping of `<b>` in short text.
  - `link="yes"` for email (`mailto:`) and web link, with and without `text`; ignored for other types.
  - `range_below="2"` with 10 gives `8–10`. Each failure case shows the plain value to a visitor and adds a warning for a manager. The code runs `RangeBelow` only if `array_key_exists( 'range_below', $atts )`. With the attribute absent, a manager sees no warning. With `range_below=""`, a manager sees a warning, because a present empty attribute is a failure.
  - Unknown or missing name: nothing for visitors, a warning for managers. `[reusable_value name="<b>x</b>"]` shows `&lt;b&gt;` to a manager, never `<b>`.
  - Formatted text: another value inside it is shown with its own attributes; `[gallery]` or a shortcode registered by the test inside a value isn't run, even when the output goes through `do_shortcode()` again; a shortcode inside a tag's attribute isn't replaced; one paragraph comes without `<p>`, and two come with them.
  - Square brackets in other types: a short-text value `See [gallery]` gives `See &#x5B;gallery&#x5D;`. A web link `https://example.org/?a[]=1` with `link="yes"` gives an `href` that contains `&#x5B;`.
  - `ValueRenderer::plain()`: `<ul><li>One</li><li>Two</li></ul>` gives `One Two`; two paragraphs give `A B`; `Tom &amp; Jo` gives `Tom & Jo`.
  - Damaged data that contains a loop ends and shows the rest.
  - Works in post content, a text widget, a block widget and a product description (through `the_content`, `widget_text_content`, `widget_block_content` and `woocommerce_short_description`).
  - Probe: a legacy text widget (option `widget_text` with `filter` false) that holds the shortcode. Render it with `the_widget( 'WP_Widget_Text', … )` and record whether the value shows.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** Formatted text:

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
	return str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), $html );
}
```

  `withIncluded()` replaces each `ShortcodeText::find()` result with `render()`, working from the last to the first so offsets stay right. `render()` keeps a stack of names being rendered and returns `''` (plus a warning for managers) for a repeat. Every type's output, including a link's `href`, goes through `withoutBrackets()`. Email output is not obfuscated. Warning messages are plain text: `Warning::html()` escapes them, so the code never calls `esc_html()` on a message first.

- [x] **Step 4: Settle the legacy text widget.** If the probe shows the value, core's legacy text widget runs the shortcode. Then delete "or old-style text widgets" from the sentence at the end of the spec's **Where the shortcode works** section (the line that starts "or old-style text widgets"), and keep the rest of the sentence correct. Task 11's help text then does not mention them. If the probe shows nothing, leave the spec as it is and keep the probe as a test that documents it.

- [x] **Step 5: Run, see them pass, `composer check`, and commit** `feat: add the reusable_value shortcode`.

> **As built (`811d05a`):** diverged — brackets are encoded as `&#x5B;` and `&#x5D;`, not `&#91;` and `&#93;`; a web link with brackets can't be stored, so that case is tested on the renderer directly; the old-style text widget works, so the spec no longer lists it as an exception; reason: WordPress decodes `&#91;` at the end of every `do_shortcode()` call, so a second call would have run the shortcode.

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
- Modify: `docs/superpowers/specs/2026-12-23-reusable-values-design.md`
- Test: `tests/integration/WooCommerce/WooCommerceSourceTest.php`
- Test: `tests/integration/WooCommerce/RecorderTest.php`
- Test: `tests/integration/WooCommerce/RecorderConcurrencyTest.php`
- Test: `tests/integration/scripts/woo-action.php`

**Interfaces:**

- Consumes: `Db`, `History`, `ItemKey`, `Actor`, `ChangeType`, `RouteDetector`, `Fields`, `Log`, `ValueStore`, `StoredValue`, `ValueRenderer`, `Access`, and the Task 1 script helper `tests/integration/scripts/_common.php`.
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
final class Sources {
	public function __construct( Source ...$sources );
	/** @return list<Source> */ public function all(): array;
	/** The source that owns a history source such as 'coupon'. */ public function owning( string $historySource ): ?Source;
	/** Only those where isVisible() is true. @return list<Source> */ public function visible(): array;
}
final class ValueSource implements Source { public function __construct( ValueStore $store, callable $editUrl ); } // callable( string $name ): ?string
final class Recorder { public function register(): void; public const SAVE_WAIT = 300; /* seconds */ public const GONE = 'deleted'; }
```

`ValueSource` implements `Source` for this plugin's values. `ids()` is `['value']`. `title()` is 'Reusable Values'. `isVisible()` is `Access::canManage()`. `items()` lists `ValueStore::all()` in name order. `read()` returns `StoredValue::fields()`. `display()` uses `ValueRenderer::plain()`. `editUrl()` calls the `$editUrl` callable. `Plugin::boot()` passes a closure that returns null; Task 11 changes it in `Plugin.php` to use `Page::url()`.

`Plugin::boot()` always registers `ValueSource` in `Sources`. It adds `WooCommerceSource` only when WooCommerce is active.

**Fields.** Products and variations: `current_price` (`_price`), `regular_price`, `sale_price`, `sale_start` (`_sale_price_dates_from`), `sale_end` (`_sale_price_dates_to`), `status`. A variable product and a grouped product have only `status`; the other fields are null. Coupons: `discount_type`, `amount` (`coupon_amount`), `expires`, `status`. `expires` reads `date_expires`, and `expiry_date` if no `date_expires` row exists. A legacy `expiry_date` is converted to a timestamp the way WooCommerce does, so a later save of the coupon isn't a false change. A missing meta row reads as `''`. A deleted item is `status` = `deleted` with every other field null. When several rows exist for one meta key, the one with the lowest `meta_id` is used.

**Baselines.** Every baseline uses `ChangeType::WooCommerceBaseline` and `Actor::system( $route )`. The catch-up check (Task 9) uses the same for an item with no history.

- [x] **Step 1: Write the failing tests.** `woo-action.php` requires `_common.php`, then performs one named action in its own process as a given user, because recording happens when a request ends. It simulates a route before it saves: `rest` with `define( 'REST_REQUEST', true )`, `admin` with `set_current_screen( 'edit-product' )`, `scheduled` with `do_action( 'action_scheduler_before_execute', 1 )`. `RouteDetector::route()` reads its inputs when called, not at boot, and checks in the order Scheduled, Rest, Admin, Cli, Code (Task 4 gives the same order). Port the cases from the live tests listed in the spec:

  - Baseline then change, both old and new values recorded, for the first change to: a product by code, by `edit_post()` with the edit screen's fields, and by REST `PUT`; a variation; a coupon by code and by `edit_post()`; trash; restoring from the trash (status `trash` to `draft`); permanent deletion; a scheduled publication (`wp_publish_post`); a scheduled sale starting (`wc_scheduled_sales()`).
  - The person's name and route are recorded, for each of `rest`, `admin` and `scheduled` as `woo-action.php` simulates them; WooCommerce's background queue is `scheduled`.
  - Every baseline is `WooCommerceBaseline` by the system for the route.
  - A new product from an `auto-draft` has no blank first entry and its first entries are `WooCommerceBaseline`; opening Add New and leaving records nothing. A new product made by code is noted through `transition_post_status`.
  - A placeholder price of 999,999,999,999,999 replaced in the same request is never recorded.
  - Changing a variation's price adds no price entry for its parent.
  - Changing a child's price adds no entry for its grouped parent.
  - A stock-only save (`set_stock_quantity` and `save()`) creates no `items` row, no entry and no `saving_at`.
  - Saving a page writes no `items` row.
  - A legacy coupon with only `expiry_date`: its baseline holds the converted timestamp in `expires`, and saving it again unchanged records nothing.
  - A field that is null in both the history and the stored values is not recorded. A field that changes from a value to null is recorded with new value none (a deleted item, a product changed to variable).
  - Direct meta edits record nothing here (the catch-up check finds them).
  - The save still succeeds, and the reason is logged, when the history table is missing and when its inserts fail.
  - Inside an open WooCommerce transaction (`wc_transaction_query( 'start' )`), the recorder doesn't commit it: rolling back undoes the caller's work.
  - `reusable_values_changed` fires once with the changes.
  - Concurrency: eight requests saving the same change record it once.
  - (a) With the item's lock held for 2.5 seconds, the save finishes its own work in under 2 seconds, and the old price and the new price are both recorded after the request ends.
  - (b) With the lock held for 8 seconds, the save finishes in under 2 seconds. The request ends within 5.5 seconds. The log names the reason. The history has no entry for the item. A later catch-up run records only the current values.
  - In both (a) and (b), the session's lock wait time is back to its earlier value afterwards.
  - Three items whose locks are held for 10 seconds: `finish()` returns after about 3 seconds, logs "N items left", and a catch-up run records them.
  - `woo-action.php` accepts `PAUSE_BEFORE_FINISH=<seconds>` (read by `_common.php`, which sleeps in a `shutdown` callback at priority 1). Task 9's test uses it.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** The recorder's rules, proven with a prototype on 2026-12-23:

```php
public function register(): void {
	// A hook named for coupons never runs: coupons share the general one with other WooCommerce data.
	// The WooCommerce before-save hooks begin only when a recorded field changed, so stock saves cost nothing.
	add_action(
		'woocommerce_before_data_object_save',
		function ( $object ): void {
			if ( $object instanceof \WC_Coupon && $this->hasRecordedChange( $object, self::COUPON_KEYS ) ) {
				$this->begin( $object->get_id() );
			}
		}
	);
	add_action(
		'woocommerce_before_product_object_save',
		function ( $product ): void {
			if ( $this->hasRecordedChange( $product, self::PRODUCT_KEYS ) ) {
				$this->begin( $product->get_id() );
			}
		}
	);
	// The WordPress hooks stay unconditional.
	add_action(
		'pre_post_update',
		function ( $id ): void {
			$this->begin( (int) $id );
		}
	);
	foreach ( array( 'wp_trash_post', 'untrash_post', 'before_delete_post' ) as $hook ) {
		add_action(
			$hook,
			function ( $id ): void {
				$this->begin( (int) $id );
			}
		);
	}
	add_action(
		'transition_post_status',
		function ( $new, $old, $post ): void {
			$this->begin( (int) $post->ID, (string) $old );
		},
		1,
		3
	);
	add_action(
		'woocommerce_after_product_object_save',
		function ( $product ): void {
			$this->noteIfBegun( $product->get_id() );
		}
	);
	add_action(
		'woocommerce_after_data_object_save',
		function ( $object ): void {
			if ( $object instanceof \WC_Coupon ) {
				$this->noteIfBegun( $object->get_id() );
			}
		}
	);
	add_action( 'shutdown', array( $this, 'finish' ), 5 );
}

private const PRODUCT_KEYS = array( 'price', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'status' );
private const COUPON_KEYS  = array( 'discount_type', 'amount', 'date_expires', 'status' );

/** @param list<string> $keys */
private function hasRecordedChange( \WC_Data $object, array $keys ): bool {
	return array() !== array_intersect_key( $object->get_changes(), array_flip( $keys ) );
}

/** The after-save hooks note an item only if its before-save hook began it. */
private function noteIfBegun( int $id ): void {
	$key = $this->keyFor( $id );
	if ( null !== $key && isset( $this->begun[ (string) $key ] ) ) {
		$this->note( $id );
	}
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
				$this->baseline( $key, $before ); // ChangeType::WooCommerceBaseline, Actor::system( $route )
			}
			return true;
		},
		1
	);
}
```

  `note()` stores the key, `Actor::current()` and route the first time an item is seen. `finish()` works through the noted items with a total waiting budget of three seconds (`max( 1, remaining )` for each lock; once the budget is used up, it logs how many items are left and stops, and the catch-up check records them). For each item, under its lock: read the stored values fresh; skip `auto-draft`; if there is no history and `before` has values, write them as the baseline first; then append what differs, as `WooCommerce` with the noted actor, or as `WooCommerceBaseline` by `Actor::system( $route )` when the item is new. An item that no longer exists is recorded as deleted.

  Wrap `begin()` and `finish()` in `try`/`catch ( \Throwable )` that logs through `Log::event()` and returns. If `Schema::isReady()` is false, the recorder logs once and does nothing.

  `baseline()` and every comparison use `Fields::changed()`. A field that is null in both the history and the stored values is not recorded. A field that changes from a value to null is recorded with new value none, as for a deleted item or a product changed to variable. `WooCommerceSource::read()` uses one query for posts and product types and one for meta, for up to 200 items. It is registered only when `class_exists( 'WooCommerce' )` on `plugins_loaded`.

- [x] **Step 4: Update the spec.** In **WooCommerce** history, in the sentences that say "A variable product has no price of its own, so its variations are recorded instead. Only the status of the variable product itself is recorded, because WooCommerce saves it again after each change to a variation." make them cover grouped products: "A variable or grouped product has no price of its own, so its variations or children are recorded instead. Only the status of the variable or grouped product itself is recorded, because WooCommerce saves it again after each change to a variation or child." Re-wrap the paragraph at 100 columns.

- [x] **Step 5: Run, see them pass, `composer check`, and commit** `feat: record WooCommerce price and coupon changes as they are saved`.

> **As built (`956d96e`):** diverged — the three-second budget counts only time spent waiting for locks; an item that is gone and was never recorded is skipped; restoring from the trash gives WooCommerce's previous status, not always draft; the skipped-items log line is `recorder_skipped` with `time_budget` and `items_left`; reason: counting all work dropped items from a large import with nobody holding a lock, and WordPress's cleanup of abandoned drafts would have filled the history.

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

- Consumes: `WooCommerceSource`, `Recorder::SAVE_WAIT` (seconds, 300), `History`, `Warning`, `Log`, `ChangeType`, `Actor`.
- Produces: `CatchUp::batch( string $cursor ): CatchUpStep` (readonly `string $next`, empty only when both phases are done; `int $recorded`; `bool $failed`, true when a database error occurred, except a lock timeout, which is not an error), `CatchUp::finishedAt(): ?int` from the option `reusable_values_catch_up_finished`, `CatchUp::BATCH = 200`; shortcodes `reusable_product_price` and `reusable_coupon_discount`.

- [x] **Step 1: Write the failing tests.**

  - CatchUp: the first run records baselines for every product, variation and coupon, as `WooCommerceBaseline` by `Actor::system( $route )`, and sets the finished time; a second run records nothing; a direct price edit is recorded as `WooCommerceCatchUp` with the user unknown; an item saved less than five minutes ago is left alone, and is checked when `saving_at` is older; an item in the history that is gone from the site is recorded as deleted; `auto-draft` items are skipped; a run that stops halfway restarts from the beginning; 450 items take three calls, and a batch with no differences takes no locks (count queries containing `FOR UPDATE`); eight simultaneous runs record a change once; a check run between someone's save and the end of their request keeps their name (`woo-action.php` is started with `PAUSE_BEFORE_FINISH=<seconds>`, the run happens during the pause).
  - Prices: `$995` and `$995.50`; regular and sale; `show="sale"` empty with no sale price and before a scheduled sale starts, and empty when the sale dates say it is on but `_price` still holds the regular price; the lowest and highest prices of a variable product, in the form `$10 – $20.50`, and one price when they are equal; a product with no price (stored `''`) shows nothing; an invalid `show` value (`show="bogus"`) shows the current price; store tax display settings; drafts, trashed products, unpublished parents, unknown IDs and non-numeric IDs follow the unknown-name rule; a coupon ID in `[reusable_product_price]` follows the unknown-name rule; brackets never appear in the output.
  - Coupons: `20%`, `12.5%`, `$20`; an amount stored as `20.00` shows `20%`; an unknown discount type and an unpublished coupon follow the unknown-name rule; a product ID in `[reusable_coupon_discount]` follows the unknown-name rule; the coupon's code is in neither the output nor the manager's warning.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** The first call uses the cursor `''`, which means `live:0`. The cursor is `live:<id>` and then `gone:<source>:<item>`. Each batch reads up to 200 items and their latest history in bulk without locks, then for each one that differs takes its lock, checks `saving_at`, reads both again and records what still differs. If a lock can't be had within one second, that item is left for the next check.

  The phases:
  - A live batch that reads fewer than 200 items goes on into the gone phase in the same call. If it has time left, it checks the gone items too.
  - The gone phase lists `items` rows with source `product`, `variation` or `coupon` whose latest `status` is not `deleted` and which are not on the site.
  - `next` is empty only when both phases are done. 450 items give three calls.
  - `failed` is true when a database error occurred, except a lock timeout, which is not an error.
  - An item with no history is recorded as `WooCommerceBaseline` by `Actor::system( $route )`.

  Prices:
  - A sale is on when `get_sale_price()` is not `''` and `get_price()` equals it. This is WooCommerce's own rule for variations (`class-wc-product-variable-data-store-cpt.php:455`). Do not use `is_on_sale()`, which checks dates: a sale can be on by date while `_price` still holds the regular price until the cron job runs.
  - Prices use `wc_get_price_to_display()` and `wc_price()` with `decimals` 0 when the rounded amount has no cents. If the stored price is `''`, show nothing (`wc_get_price_to_display()` of an empty price returns a number).
  - A variable product uses `get_variation_prices( true )`, and for `sale` only the variations whose sale is on. For a range, build `wc_price( $low, $args ) . ' – ' . wc_price( $high, $args )` (an en dash with spaces). Do not call `wc_format_price_range()`: it adds screen-reader text and forces two decimals. Equal low and high show one price.
  - A `show` value other than `current`, `regular` or `sale` counts as `current`.

  Coupons:
  - The coupon shortcode uses `percent`, `fixed_cart` and `fixed_product`.
  - Format the amount with `wc_format_decimal( $amount, false, true )` (trims zeros). Show a percent coupon as that text plus `%`. Show a fixed amount with `wc_price()` and the same zero-cent rule as prices.

- [x] **Step 4: Update the spec.** In **Shortcodes** under WooCommerce, replace "A product with no sale price shows nothing for `show="sale"`." with "`show="sale"` shows nothing for a product with no sale price, or whose sale isn't on, because customers don't pay that price." The sentence spans two lines in the file. Replace both lines and re-wrap the paragraph at 100 columns.

- [x] **Step 5: Run, see them pass, `composer check`, and commit** `feat: add the catch-up check and the price and discount shortcodes`.

> **As built (`21d22f9`):** diverged — both shortcodes are registered without WooCommerce too, where they follow the unknown-item rule; the discount type is read from the stored meta; the gone phase skips deleted items in SQL; adds `CatchUpStep`, `ShownItem` and `Plugin::catchUp()`; a caller must stop at the first failed step; the coupon shortcode also accepts the old type `percent_product`, which WooCommerce reads as `percent`; reason: a page never shows raw shortcode text, WooCommerce hides an unknown discount type, and the check would have slowed down with every deleted item.

---

### Task 10: Where a value is used

**Files:**

- Create: `reusable-values/src/Usage/UsageSearch.php`
- Create: `reusable-values/src/Usage/UsageHit.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Usage/UsageSearchTest.php`

**Interfaces:**

- Consumes: `ShortcodeText::names()` and `ShortcodeText::TAG`, `ValueStore::all()`, `Db::rows()`, and a `\wpdb` used only for `->posts` and `->esc_like()`.
- Produces: `UsageSearch::find( string $name ): array` of `UsageHit` (readonly `string $kind` — `content`, `widget` or `value`; `string $title`; `string $detail`, such as the post type and status; `?string $url`).

- [x] **Step 1: Write the failing tests.** Found in: a published, draft, pending, private and scheduled page; an excerpt; a product; a synced pattern; a template part; a block-editor paragraph where the quotes are encoded as `\u0022`; a text widget; a block widget; another formatted value. Not found: `processing-days` when only `processing-days-online` is used; an escaped `[[reusable_value …]]`; trashed posts; revisions. A value inside itself through another is listed once. Titles are returned as plain text. A custom HTML widget that holds the shortcode isn't listed, because it never shows a value. Also:
  - 201 matching posts: both batches are read, so the `ID > %d` loop reaches the 201st.
  - A formatted value that includes itself (damaged data) isn't listed for itself.
  - A short-text value that holds the literal text `[reusable_value name="x"]` isn't listed as using `x`, because it shows inert text.
  - A text widget that is only in `wp_inactive_widgets`, or in no sidebar, is listed and its `detail` says "inactive".
  - A widget with an empty title gets the title `(no title)`.

- [x] **Step 2: Run and see them fail.**

- [x] **Step 3: Write the code.** Post types are `get_post_types( array( 'public' => true ) )` plus `wp_block`, `wp_template` and `wp_template_part`; statuses `publish`, `draft`, `pending`, `private`, `future`. Select IDs, content and excerpt with `Db::rows()`: `WHERE ( post_content LIKE %s OR post_excerpt LIKE %s ) AND ID > %d ORDER BY ID LIMIT 200`, with the table name as `%i`. Pass the pattern as an argument, `'%' . $wpdb->esc_like( '[' . ShortcodeText::TAG ) . '%'`, never inside the SQL text. Let `ShortcodeText::names()` decide. The class holds no `$wpdb->get_*` call, so it needs no PHPCS exclusion.

  Scan only values of type `formatted-text`, and never list the searched value itself. Widgets are the options `widget_text` (read the key `text`) and `widget_block` (read the key `content`). A custom HTML widget is not searched. A widget is inactive if its id (`text-3`, `block-2`) appears only in `wp_inactive_widgets`, or in no sidebar of `wp_get_sidebars_widgets()`. Inactive widgets are included, and `detail` says "inactive", because they can be put back. An empty title becomes `__( '(no title)', 'reusable-values' )`.

- [x] **Step 4: Run, see them pass, `composer check`, and commit** `feat: find where a value is used`.

> **As built (`d9d8364`):** diverged — a post without a title is listed as "(no title)" too; post links are built directly, and templates, template parts and values have none; widgets in an orphaned sidebar count as inactive; adds `Plugin::usage()`; reason: `get_edit_post_link()` returns nothing when the current user can't edit the post, and WordPress treats orphaned sidebars as inactive.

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
- Create: `docs/user-guide.md`
- Modify: `reusable-values/src/Plugin.php`
- Modify: `tests/bootstrap.php`
- Test: `tests/integration/Admin/AdminTestCase.php`
- Test: `tests/integration/Admin/ValuesTabTest.php`
- Test: `tests/integration/Admin/NoticesTest.php`
- Test: `tests/integration/Admin/UsageAjaxTest.php`
- Test: `tests/unit/HelpMatchesGuideTest.php`
- Test: `tests/unit/MessagesTest.php`

**Interfaces:**

- Consumes: `ValueStore`, `Outcome` (with `$errors` and `$loop`), `Validator`, `Limits`, `InvalidLimits` (with `$reason` and `$field`), `UsageSearch`, `Registry`, `Reader::problems()`, `Sync::failures()` (read only; Task 6 owns it), `History`, `ValueRenderer::plain()`, `Access`, `ValueSource` (its edit-link callable).
- Produces: `Messages::text( string $code, array<string,int|string> $params = [] ): string`, `Messages::templates(): array<string,string>` (with `{min}`, `{max}`, `{max_length}` and `{names}` placeholders, given to the browser), `Messages::CODES` (one constant list of every error code); `interface Tab { public function slug(): string; public function title(): string; public function isVisible(): bool; public function actions(): array; public function handle(): void; public function render(): void; }` (`actions()` is `list<string>`, the posted actions the tab handles); `Page::__construct( Tab ...$tabs )`; `Page::tabs(): array`; `Page::url( array $args = [] ): string`; `Page::register(): void`; `Notices::__construct( callable $problems, callable $failures, History $history, callable $catchUpNeeded )`; `AdminTestCase::open( array $get, array $post = [] ): string`.
- `Plugin::boot()` is the only place that lists tabs. Tasks 12 and 13 add their tabs there. In `Plugin.php`, Task 11 replaces the `ValueSource` edit-link closure (Task 8 passes one that returns null) with one that returns `Page::url( array( 'edit' => $name ) )`.
- `AdminTestCase::setUp()` requires `ABSPATH . 'wp-admin/includes/admin.php'` (it has `submit_button()`) and calls `set_current_screen( 'toplevel_page_reusable-values' )`. It adds a `wp_die_handler` filter that throws `DieException`, and a `wp_redirect` filter that throws `RedirectException` holding the URL. `open()` sets `$_GET`, `$_POST`, `$_REQUEST` (the merge of both, because `check_admin_referer()` reads it) and `$_SERVER['REQUEST_METHOD']`, then runs `handle()` and `render()` and returns the HTML. `tearDown()` empties the superglobals and removes the filters.
- `tests/bootstrap.php` defines `ABSPATH` as `sys_get_temp_dir() . '/'` if it isn't defined, and `function __( $text ) { return $text; }` if `__` doesn't exist. Without them, unit runs load `Messages.php` and `Help.php`, whose `defined( 'ABSPATH' ) || exit;` ends the PHP process with status 0 and no failure.

**Page rules:**

- `add_menu_page` with `manage_reusable_values`, slug `reusable-values`, icon `dashicons-editor-quote`. Under the `<h1>` is the line "Text and numbers used in more than one place. Change them here and they change everywhere." **How reusable values work** is beside it.
- `load-{hook}` runs, in this order: `installIfNeeded`, the outside-change check for every value, then the current tab's `handle()`. Only the action that `handle()` recognizes is processed, after `check_admin_referer()` and `Access::canManage()`.
- A refused save shows the form again with what was typed, and the errors. A successful one redirects with a notice key (`added`, `saved`, `deleted`, `restored`, `unchanged`), never free text in the URL.
- A `loop` refusal shows `Messages::text( 'loop', array( 'names' => implode( ' → ', $outcome->loop ) ) )`. The error key is `value` for create, update and restore of a version.
- If the tables aren't ready, the page shows an error with the reason and no forms.

**List.** Columns: label (links to edit), current value (`plain()`, shortened to 100 characters), type, last changed (time in the site's zone, and by whom, from the latest history entry), and **Copy shortcode**. A `Required` tag on required values, and a `Problem` tag where `Reader::problems()` has one. Search filters by label, name and value on the server (`s` parameter). An empty list explains how to add the first value.

**Form.**

- Fields: name (add only), type (add only), value, limits, label, description, reason.
- The add form first shows only name and type, with a **Show fields** button. It loads the same page with `&type=whole-number` (or the chosen type), and the form then shows only that type's fields. No `change` handler submits the form, so the arrow keys can move through the type list. The page never prints a `wp_editor()` for another type.
- Value fields: number → one text input with `inputmode="numeric"`; range → two; short text → one-line input; formatted → `wp_editor()` with `media_buttons` false and `teeny` true; email and web link → text inputs (not `type="email"`, whose rules differ).
- The formatted editor allows only bold, italic, link and list. Use the `teeny_mce_buttons` filter, limited to this editor's ID, to return `bold,italic,link,bullist,numlist`. Pass `'quicktags' => array( 'buttons' => 'strong,em,link,ul,ol,li' )`. Otherwise teeny adds buttons whose tags the cleaner removes, and every save fails with `html_removed`.
- Each input has a `<label>`, the value's own description as the help text under it, and an error element `id="{field}-error"` tied by `aria-describedby`, with `aria-invalid` when wrong.
- An error summary with `role="alert"` and links to the fields is at the top and takes focus after a refused save.
- `ValueForm` builds `Limits` inside `try`/`catch`. On `InvalidLimits` it returns `Outcome::refused( array( 'limits' => $e->reason ) )`, with `$e->reason` being `limits_order` or `limits_invalid`. (`$e->code` is the exception's numeric code, always 0; do not use it.)
- For required values, limits, label and description are shown as text, with the reason they can't be edited.
- On `html_removed` the form shows the cleaned text and says what to do.
- On `changed_since`, for every field whose stored text differs from the posted text, the form shows the stored text under the field with the line "Someone else saved this field. Saving now replaces it." The form carries the new version.

**Browser script.**

- `admin.js` uses `validateValue()` on `input` and TinyMCE's `change keyup` events. It reads the limits inputs on each `input` event and passes them to `validateValue()`, so a value and its limits changed together are judged by the new limits. For a required value it passes the stored limits. The name input uses `isValidName()`.
- It writes the message to the error element, sets `aria-invalid`, and disables Save while any field is invalid (the server still decides). Untouched required fields don't show errors before the person has typed or left them, but Save is disabled.
- It fetches usage (`wp_ajax_reusable_values_usage`, nonce, permission) and fills the **Where it is used** list. Under the list, on the edit screen and in the popup, it shows: "The search covers post content and excerpts of public content types, synced patterns, block theme templates and template parts, and text and block widgets. It cannot see shortcodes in theme settings or encoded page-builder fields."
- Delete is enabled only when the answer is an empty list. A required value shows Delete disabled with "Delete is disabled. Plugin code depends on this value." A value in use shows Delete disabled with "Delete is disabled while the list above is not empty."
- If the request fails, it says so and offers **Try again**. **Copy shortcode** uses the clipboard API with a selection fallback and announces "Copied" through `wp.a11y.speak()`.

**Delete popup.** A native `<dialog>` with `aria-labelledby` and `aria-describedby`. It shows the label, name and current value, that the history is kept and that the value can be brought back from it, and the usage search limits quoted above. Buttons **Delete value** and **Cancel**; `showModal()`, focus on Cancel, Escape closes, focus returns to the Delete button. Without JavaScript, Delete stays disabled.

**Notices** (administrators who can manage values, on every admin page, only when there is something to say):

- values whose `Reader::problems()` isn't empty (this includes `type_mismatch`);
- outside changes with an ID above the option `reusable_values_outside_seen`, with a dismiss link (nonce) that sets the option to the highest ID shown;
- registration failures, from `Sync::failures()` (`type_differs_from_deleted`, `not_saved`);
- with WooCommerce on, the request to open the page so the check can run. `Plugin` passes `$catchUpNeeded`, a callable that returns true only when `CatchUp::finishedAt()` is null and `Source::isVisible()` is true for the current person. `Notices` doesn't name WooCommerce classes. A manager without `manage_woocommerce` never sees this notice.

**Help.** `Help::sections()` returns `array<string,array{title:string,html:string}>`: what the page does; adding a value; placing it on a page (with every shortcode, its options and where shortcodes don't work); restoring an earlier value; deleting; WooCommerce prices and coupons; backups; what the history can't see.

- Copy the facts from the spec sections "Where the shortcode works" and "Limits of the usage search". Do not paraphrase them. Do not mention old-style text widgets.
- It includes that someone with database access can edit the history, and that a direct change is noticed only when the page is opened or the value is saved.
- `docs/user-guide.md` has a `##` heading with the same title for each section, and the longer text, plus how to remove the tables on purpose.

- [x] **Step 1: Write the failing tests.**

  - Page and form: no permission stops with `wp_die`; a missing or wrong nonce changes nothing; add, edit and delete through posted forms; each refusal shows its message in the right element and keeps what was typed; the conflict screen shows the stored text only under fields that differ, with the line "Someone else saved this field. Saving now replaces it."; a required value's form has no limits inputs, and posted limits are ignored; escaping of `<script>` in every field, in the list, form, popup and notices; delete refused by the server when the value is in use; the version travels through the form.
  - Add form: with no `type` it shows only name and type and no editor; with `type=formatted` it prints one `wp_editor()` and no other type's fields; the type choice has a **Show fields** button.
  - Limits: min above max returns `limits_order`; text in max returns `limits_invalid`; `max_length` 0 returns `limits_invalid`. Each is shown under the limits field, and nothing is thrown.
  - A `loop` refusal shows the names in order, for create and for update.
  - The editor: its toolbar holds only bold, italic, link, bullet list and numbered list; a value made only with those buttons saves with no `html_removed`.
  - Outside change: after a direct change to a value, opening the page records one `OutsideChange` entry before the list is printed, and the list shows the new value. A second open records nothing. This test carries no `woocommerce` group, and runs with WooCommerce on and off.
  - Usage: permission, nonce, results.
  - Notices: each kind, dismissal, and none for an editor. One case for `Reader::problems()` and one for `Sync::failures()` (each fed through its constructor callable). The WooCommerce request shows only when the callable returns true.
  - `HelpMatchesGuideTest` compares the constant list `Help::TITLES` (section slug to English title, readable without WordPress) with the guide's `##` headings.
  - `MessagesTest` holds a literal list of the codes in Task 2's table, Task 5's refusal list, and the codes that Tasks 12 and 13 add. It asserts `Messages::CODES` has the same members. It asserts that `text()` returns a non-empty string for each code, that every key of `Messages::templates()` is in `CODES`, and that `Messages::CODES` isn't empty (so a silent early stop is caught).
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Write the code** to the rules above. Output is escaped where it is printed. Read each posted key by name with `wp_unslash()`. Update `tests/bootstrap.php` as described under Interfaces.
- [x] **Step 4: Open the page in the test site.** Empty the log first (`docker compose exec wordpress sh -c ': > /tmp/wp-debug.log'`). Log in and load the page:

  ```bash
  curl -s -o /dev/null -c jar.txt -b "wordpress_test_cookie=WP%20Cookie%20check" -d "log=admin&pwd=password&wp-submit=Log+In" http://localhost:8095/wp-login.php
  curl -s -b jar.txt "http://localhost:8095/wp-admin/admin.php?page=reusable-values"
  ```

  Check that the page loads and that `/tmp/wp-debug.log` has no PHP notices (`docker compose exec wordpress cat /tmp/wp-debug.log`). Delete `jar.txt` afterward.
- [x] **Step 5: Run, see them pass, `composer check`, and commit** `feat: add the admin page for adding, editing and deleting values`.

> **As built (`7b70353`):** diverged — `Page` gets its setup step through `Page::setup()`; adds `UsageHit::$valueName`, `History::latestEntryOf()`, `Reader::findProblems()` and `Plugin::page()`; the delete window has its own token field, `rv_delete_nonce`; a delete is refused when the usage search fails; the dismiss link returns to the plugin page; adds `tests/js/admin.test.js`, which the hook, CI and README commands run too; reason: the notices must not log on every admin page, two token fields on one page shared an id, and a failed search must not look like an unused value.

---

### Task 12: History, restoring and the WooCommerce tab

**Files:**

- Create: `reusable-values/src/Admin/HistoryTab.php`
- Create: `reusable-values/src/Admin/HistoryCsv.php`
- Create: `reusable-values/src/Admin/WooCommerceTab.php`
- Create: `reusable-values/src/Admin/CatchUpAjax.php`
- Create: `reusable-values/src/Admin/EntryView.php`
- Create: `reusable-values/src/Core/CsvCell.php`
- Create: `reusable-values/assets/catch-up.js`
- Modify: `reusable-values/src/Admin/ValueForm.php`
- Modify: `reusable-values/src/Admin/ValuesTab.php`
- Modify: `reusable-values/src/Admin/Help.php`
- Modify: `reusable-values/src/Store/History.php`
- Modify: `reusable-values/src/Source/Source.php`
- Modify: `reusable-values/src/Source/ValueSource.php`
- Modify: `reusable-values/src/WooCommerce/WooCommerceSource.php`
- Modify: `reusable-values/src/Plugin.php`
- Modify: `reusable-values/assets/admin.js`
- Modify: `reusable-values/assets/admin.css`
- Modify: `docs/user-guide.md`
- Modify: `.pre-commit-config.yaml`
- Modify: `.github/workflows/ci.yml`
- Test: `tests/unit/Core/CsvCellTest.php`
- Test: `tests/js/catch-up.test.js`
- Test: `tests/integration/Admin/HistoryTabTest.php`
- Test: `tests/integration/Admin/HistoryCsvTest.php`
- Test: `tests/integration/Admin/WooCommerceTabTest.php`
- Test: `tests/integration/Admin/CatchUpAjaxTest.php`

**Interfaces:**

- Consumes: `History::page()`, `HistoryQuery`, `Sources`, `Source`, `CatchUp`, `ValueStore::restoreVersion()`, `Page`, `Tab` (Task 11). The tabs are added only in `Plugin::boot()`; `Page.php` isn't changed.
- Produces:
  - `CsvCell::safe( string $text ): string`.
  - `EntryView`: one history entry as display text, shared by the table, the CSV and the value's own history. For a `WooCommerceCatchUp` entry it also shows the entry's reason (Task 9 writes it as `Previous check finished 2026-12-20 10:00 UTC`, or leaves it empty when no check ran before).
  - `HistoryCsv::write( HistoryQuery $query, callable $print ): void`. It prints the byte order mark, the header row, then the rows in chunks of 1,000. It builds each line with `fputcsv( $stream, $row, ',', '"', '' )` on `php://temp` (the `$escape` argument is required to avoid a deprecation in PHP 8.4).
  - `History::users(): list<array{id:int,name:string}>` (one `GROUP BY user_id` query).
  - `Source::items( int $afterId, int $limit, string $search = '' ): array`. A numeric `$search` matches the ID exactly. Other text matches `post_title LIKE %term%`, escaped with `$wpdb->esc_like()`. `WooCommerceSource` and `ValueSource` implement it.
  - `runCatchUp( post, onStatus )` in `assets/catch-up.js`: `post( cursor )` returns a promise of `{ next, recorded, failed }`; `onStatus` gets text messages; it resolves with `{ recorded, stopped }`.

**Boundary.** `Admin/WooCommerceTab.php` and `CatchUpAjax.php` don't call WooCommerce: they take a `Source` and callables. The visible title comes from `Source::title()`. Searching goes through `Source::items()`, never through a filter in PHP after loading every item.

**History rules.**

- `HistoryTab` and `HistoryCsv` always set `sources` to the IDs of the visible sources, intersected with the posted `source`. They never pass an empty list. The item and user choices list only items and users from those sources. The user choices are System (0) and each ID that `History::users()` returns. There is no "Unknown" choice.
- **Restore this value** shows in the History tab and in the edit screen's own history list. An entry gets it when its source is `value`, its field is `value`, its item exists, its new value is not none, and that value differs from the stored value.
- **Bring back** shows under the same rule, except that the item must not exist (an entry of a deleted item).
- Product and coupon entries, and other fields, get no button. The confirmation form (nonce, version, reason) shows the current value and the value to restore.

- [x] **Step 1: Write the failing tests.**

  - `CsvCell`: text starting with `=`, `+`, `-`, `@`, tab or a line break gets a leading `'`. The only exception matches `\A-\d+(\.\d+)?\z`. Provider cases that get the `'`: `-5+2`, `-5.`, `=1+1`, `+5`, `\r=1` and `-5\n=cmd`. Cases left unchanged: `-5`, `-5.25`, `0`, `a=b` and ordinary text.
  - History: filters by source, item, change type, user and date; 50 rows a page by ID; "none" and blank look different; System and deleted users in the user choices; the change type's plain label; the route; restores grouped by a link that filters to their number.
  - History dates: entries at 23:59:59 and 00:00:00 site time, and a day with a clock change, fall on the right day (the site's days are converted to UTC).
  - History paging: with exactly 50 entries and with 51, the last page has no Older link. A non-numeric `before` is ignored.
  - History permissions: rows about products and coupons, and those filter choices, are absent without `manage_woocommerce`, even with a hand-written URL. With no filter posted, a manager without `manage_woocommerce` sees no product or coupon row, on screen or in the CSV.
  - History catch-up entries: `EntryView` shows the reason of a `WooCommerceCatchUp` entry (the previous check's finish time), and the History tab prints it.
  - Restore: **Restore this value** appears on a value's `value` entries that hold a value other than the current one, and only there. It opens a confirmation form and restores. A deleted value's entries offer **Bring back**, and Delete entries (new value none) offer neither. Product and coupon rows have no button. Refusals show their message. A bad nonce and a missing permission are refused for Restore and for Bring back.
  - CSV: the same filters and permissions, a UTF-8 byte order mark, UTC and local time columns, all rows (test with 2,500), coupon codes absent (coupons appear as `Coupon 456`). The test calls `HistoryCsv::write()` with a recording `$print`. `HistoryTab::handle()` takes an injected `$finish` callable and a header sender, and the test passes recording ones, so no real header, output or exit happens. A bad nonce and a missing permission are refused for the CSV link.
  - WooCommerce tab: rows with live values, edit links and coupon codes on screen; hidden without `manage_woocommerce`; paged by 100 with `after={last id}` and a **First page** link; search by name and by exact ID goes through `Source::items( …, $search )`; a name with `%` or `_` matches literally; shows when the last check finished.
  - Catch-up requests: nonce and both permissions; returns `next`, `recorded` and `failed`.
  - Catch-up script (`tests/js/catch-up.test.js`, run with Node): it finishes after three batches; it stops on the second batch when `failed` is true and announces "The check could not finish. Open the page again to retry."; it stops on a network error with the same text; it never retries by itself; `recorded` is the total of all batches.

- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Write the code.**

  - `HistoryTab::handle()` clears output buffers, sends the CSV headers, calls `HistoryCsv::write()` in chunks through `php://output`, then calls the injected `$finish` callable. The default `$finish` is `exit`. All of this happens before any page output.
  - The catch-up starts from `admin.js` when any tab of the page opens and WooCommerce data is visible to the person. The loop is `runCatchUp( post, onStatus )` in `assets/catch-up.js`. The ajax answer holds `next`, `recorded` and `failed`. The script stops when `next` is empty, when `failed` is true, or when a request fails. After a stop with `failed` or a failed request it announces "The check could not finish. Open the page again to retry." It never retries by itself.
  - Progress is announced in a `role="status"` element. If it recorded anything and the person is on the History or WooCommerce tab, a **Show the new entries** link reloads.
  - Add the History and WooCommerce tabs to `Plugin::boot()`.
  - Update `Help::sections()` and `docs/user-guide.md` for **Restore this value**, **Bring back**, the History filters and the WooCommerce tab.
  - Change the Node test command in `.pre-commit-config.yaml` (the `js` hook) and in `.github/workflows/ci.yml` (the `js` job) to `node --test tests/js/validation.test.js tests/js/catch-up.test.js`.
- [x] **Step 4: Run, see them pass, `composer check`, `node --test tests/js/validation.test.js tests/js/catch-up.test.js`, and check the tabs in the test site.** Empty the log first (`docker compose exec wordpress sh -c ': > /tmp/wp-debug.log'`). Log in and load a tab:

  ```bash
  curl -s -o /dev/null -c jar.txt -b "wordpress_test_cookie=WP%20Cookie%20check" -d "log=admin&pwd=password&wp-submit=Log+In" http://localhost:8095/wp-login.php
  curl -s -b jar.txt "http://localhost:8095/wp-admin/admin.php?page=reusable-values"
  ```

  Check that `/tmp/wp-debug.log` has no PHP notices. Delete `jar.txt` afterward. Then commit `feat: add the history, restoring and WooCommerce tabs`.

> **As built (`61189ce`):** diverged — adds `Source::titles()`, `History::recentItems()` and a header-only or marked-incomplete CSV; the CSV's first column is `Entry ID`; the item filter holds `source:item` and lists the 200 items with the newest entries; `ValueForm` needed no change; the integration tests were written after the code and checked by breaking it; reason: a title query for each item was slow, a file that starts with `ID` can be misread by Excel, and an item number alone can't tell a product from a coupon.

---

### Task 13: Backup and restore

**Files:**

- Create: `reusable-values/src/Backup/Exporter.php`
- Create: `reusable-values/src/Backup/BackupFile.php`
- Create: `reusable-values/src/Backup/RestoreItem.php`
- Create: `reusable-values/src/Backup/RestorePreview.php`
- Create: `reusable-values/src/Backup/PreviewRow.php`
- Create: `reusable-values/src/Admin/BackupTab.php`
- Modify: `reusable-values/src/Store/ValueStore.php`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/Backup/ExporterTest.php`
- Test: `tests/integration/Backup/BackupFileTest.php`
- Test: `tests/integration/Backup/RestoreTest.php`
- Test: `tests/integration/Admin/BackupTabTest.php`

**Interfaces:**

- Consumes: `ValueStore::refusal()` (private, from Task 5; the new public method below calls it), `Sources`, `History::latestIdOfSource( 'value' )`, `History`, `Validator::isStorable( type, limits, value )`, `Inclusion::loopThrough()`, `Limits::fromArray()`, `Limits::fromJson()`, `Limits::toJson()`, `Outcome` with `$errors` and `$loop` (Task 5), `Tab` (Task 11: `slug`, `title`, `isVisible`, `actions()`, `handle`, `render`).
- Produces:
  - `RestoreItem` (readonly `string $name, Type $type, string $value, string $limits, string $label, string $description`, all as stored; `$limits` is the JSON text from `Limits::toJson()`).
  - `ValueStore::restoreBackup( array $chosen, int $seenLatestId, string $file, Actor $actor ): Outcome`. The error key is `form`.
  - `ValueStore::checkBackupItem( RestoreItem $item ): ?string`, a refusal code or null. `RestorePreview::of()` and `restoreBackup()` both call it.
  - `Exporter::write( callable $print ): void`.
  - `BackupFile::MAX_BYTES = 32 * MB`.
  - `BackupFile::parse( string $json ): BackupFile|string` (an error code). `BackupFile` keeps raw rows (strings) and builds a `RestoreItem` only for a row with a known type and valid limits. Any other row becomes a `cannot` row with reason `type_unknown` or `limits_invalid`. An invalid name is also a `cannot` row (reason `name_invalid`), not a refusal of the file.
  - `RestorePreview::of( BackupFile $file, ValueStore $store, History $history, Validator $validator ): RestorePreview` with `list<PreviewRow> $rows` and `int $seenLatestId`.
  - `PreviewRow`: `string $name`, `string $status` (`add`, `change`, `same`, `cannot`), `?string $reason`, `?string $note` (names of the other values in a loop), `bool $required`, `bool $checked`, and old and new display text.
  - `BackupTab::__construct( …, callable $isUploaded = is_uploaded_file(...) )`. Tests pass their own callable.

**Row checks:**

`checkBackupItem()` runs these in order and returns the first code:

1. `Name::isValid`.
2. The type is known.
3. A site value of another type gives `type_fixed`.
4. A deleted value of another type (from the history) gives `type_differs_from_deleted`.
5. `Limits::fromJson( type, limits )` returns null: `limits_invalid`.
6. For a non-required value, the label and description rules: `label_blank`, `label_too_long`, `description_blank`, `description_too_long`.
7. `Validator::isStorable( type, limits, value )`. Never call `check()` here: a stored range is `[8,10]`, and `check()` takes the typed form.
8. For a required value, use the limits from the code, ignore the file's limits, label and description, and compare only the value.

**File format:**

```json
{
  "format": "reusable-values-backup",
  "format_version": 1,
  "created_at": "2026-12-24T12:00:00Z",
  "plugin_version": "0.1.0",
  "values": [ { "name": "processing-days", "type": "whole-number", "value": "10", "limits": {"min": 0}, "label": "…", "description": "…" } ],
  "woocommerce": [ { "source": "coupon", "item": "456", "fields": { "amount": "20" } } ],
  "history": [ { "id": 1, "source": "value", "item": "processing-days", "field": "value", "old": null, "new": "10", "change_type": "Create", "user_id": 1, "user_name": "…", "created_at": "…Z", "reason": "", "route": "admin", "restore_id": null, "restore_file": null } ]
}
```

Format rules:

- `limits` is a JSON object that omits an absent bound. The exporter writes it as `(object) json_decode( $stored, true )`, so an empty set is `{}`. When the stored text is not a JSON object (a value damaged by a direct database edit), the exporter writes the raw string.
- The parser accepts `[]` as an empty set of limits and treats `null` as an absent bound.
- The exporter encodes with `JSON_INVALID_UTF8_SUBSTITUTE`, so one bad byte never turns the whole file into `false`.
- `BackupFile::MAX_BYTES` is the only size limit. `parse()` calls `wp_raise_memory_limit( 'admin' )` before `json_decode`.
- A restore reads only `values`. It never imports `history` or `woocommerce`.

- [x] **Step 1: Write the failing tests.**

  - Export: valid JSON with every value and entry (test with 2,500 entries). Without `manage_woocommerce`, the file has no `woocommerce` entries and no history entries with a source other than `value`, and still has every value entry. No coupon code anywhere in the file. Permission and nonce. A value with empty limits writes `{}`. A value with damaged limits (not JSON) and one with invalid UTF-8 in its text still export, and the output is valid JSON.
  - Parse (`BackupFileTest`): not JSON, another format name, a newer `format_version`, missing keys, wrong types, a name listed twice, and more than `MAX_BYTES` (a string built in memory) are each refused with a message. Unknown extra keys are ignored. A file of about 6 MB parses. `[]` and `null` bounds in limits are accepted. A file with one damaged row (unknown type, bad limits, or invalid name) still parses, and that row is `cannot` with the matching reason.
  - Preview: each status and reason, including a type that differs from the site's or from a deleted value's, a value outside its own limits, a required value outside the code's limits, and damaged limits. A range value is checked in its stored form (`[8,10]`). Required changes start unchecked and the rest checked. For a required value only the value is compared. Previewing changes nothing. Loops: a file where A contains B and B contains A shows both rows with their `add` or `change` status, unchecked, each with a note naming the other. A file where only A contains B shows A as `add`, checked, with no note. A loop with a value already on the site counts too (the file's A contains the site's B, and the site's B contains A).
  - Restore: only checked rows are written, all `RestoreBackup`, sharing one number and the file name. Everything or nothing when one write fails (trigger as in Task 5). Refused with a new preview when any value was added, edited, deleted or directly changed after the preview. A chosen set that forms a loop is refused with `errors['form']` = `loop` and the names in `$loop`, and one of the two alone is accepted. A required value's limits, label and description never change. A value missing from the file is left alone. A file with extra `history` and `woocommerce` entries leaves both tables unchanged except for the restore's own entries. An expired preview asks for the file again. A preview made by one person can't be confirmed by another.
  - `BackupTabTest`:
    - An upload without the permission, or without the nonce, changes nothing.
    - No file, or an upload error, shows a message. `UPLOAD_ERR_INI_SIZE` and `UPLOAD_ERR_FORM_SIZE` show a message that names `ini_get( 'upload_max_filesize' )`.
    - The preview output escapes `<script>` in name, label, description and values (use a hostile file).
    - The tab text contains the sentence "Store this file privately: it contains the names of users." and states the server's upload limit.
    - The confirm step ignores a token that does not match `/\A[A-Za-z0-9]{20}\z/`.
    - The confirm step ignores posted names that are not `add` or `change` rows of the stored preview.
    - The confirm step deletes the transient after use, so a replayed confirm shows "ask for the file again".
    - Zero checked rows give `nothing_to_restore`.
    - A refused loop shows a new preview with those rows marked.
    - A finished restore redirects with the notice key `backup-restored` and an integer count.
  - Round trip: export, delete two values, change one, restore, and the values match the file.

- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Write the code.**
  - The exporter prints piece by piece, never holding the whole history.
  - The upload is read from its temporary file, checked with the `$isUploaded` callable, and never moved into the uploads folder. The tab maps `UPLOAD_ERR_INI_SIZE` and `UPLOAD_ERR_FORM_SIZE` to the message that names the limit.
  - The parsed rows, the file name (`sanitize_file_name`, 255 characters) and `seenLatestId` go in a transient `reusable_values_preview_{user ID}_{random 20 characters}` for one hour. The confirm form carries only the random part and the checked names. Both are validated as the tests above say.
  - `RestorePreview::of()` runs `checkBackupItem()` on every row. It then runs the loop check once over the default-checked `add` and `change` rows (one map: all stored includes, formatted values only, overlaid with those values). A row in a loop keeps its status, becomes unchecked, and gets a `note` naming the others.
  - `restoreBackup()` runs in one `write()` over the chosen names. After settling, it compares `latestIdOfSource( 'value' )` with `$seenLatestId`. It calls `checkBackupItem()` on every chosen row. It builds one map as above, overlaid with the chosen values, and runs `Inclusion::loopThrough()` for each chosen name. A loop returns `errors['form']` = `loop` and `$loop`. Only then does it write, using one `RestoreGroup`.
  - `Plugin.php` adds the tab to `Page`. `BackupTab::actions()` lists its upload, confirm and download actions.
- [x] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add backup and restore`.

> **As built (`e87eadf`):** diverged — `RestorePreview::of()` takes no validator; a restore skips the loop check of each single add, because the whole set was checked; the preview lists each field that differs; adds `ValueStore::readAllOrFail()`; the download sends its headers only once the values are read; reason: the order of writing could refuse a valid restore, "Would be changed" could show the same text twice, and a failed read could pass for an empty site.

---

### Task 14: Privacy, README and guides

**Files:**

- Create: `reusable-values/src/Privacy.php`
- Create: `README.md`
- Create: `reusable-values/readme.txt`
- Modify: `docs/user-guide.md`
- Modify: `reusable-values/src/Plugin.php`
- Test: `tests/integration/PrivacyTest.php`
- Test: `tests/unit/DocsTest.php`

**Interfaces:**

- Consumes: `HistoryQuery` with `userId`, `History::page( $query, $limit, $beforeId )` (no offset), `EntryView`.
- Produces: WordPress personal-data exporter and eraser, both registered under the key `reusable-values`, each with a translatable friendly name.

**Export rules:**

- WordPress calls the exporter with `( $email_address, $page )`, and `$page` is 1-based. For page N, call `History::page()` N times, each time with the last ID of the previous result as `$beforeId`, and use the Nth result. `done` is true when the result holds fewer than 100 entries.
- Each exported entry has `group_id` `reusable-values`, a translated `group_label`, `item_id` `reusable-values-{entry id}` (WordPress merges items with equal IDs, so it must be unique), and `data` as a list of `name` and `value` pairs.
- A coupon shows as `Coupon 456`, the same label the CSV uses, never its code. The result does not depend on `current_user_can()`.
- The eraser returns `items_removed` false, `items_retained` true (false when the person has no entries), `messages` with one string, and `done` true. Without all four keys WordPress reports an error.
- Call `wp_add_privacy_policy_content()` on `admin_init`. It does nothing useful before that.

- [x] **Step 1: Write the failing tests.**
  - The exporter returns a person's entries in pages of 100 with `done`, and nothing for an unknown address. With 250 entries, pages 1 to 3 together hold each entry once, and `done` is true only on page 3. The data has the shape above, `item_id`s are unique, and one coupon entry's code appears nowhere in the output.
  - The eraser removes nothing and returns `items_retained` true with a message, or false when there are none. The response has all four keys.
  - Policy text: run `do_action( 'admin_init' )` as an administrator, then check that `WP_Privacy_Policy_Content::get_suggested_policy_text()` contains the plugin's text.
  - `DocsTest`: the README names both functions, both actions and all three shortcodes. The `Stable tag:` line of `readme.txt`, the `Version:` line of `reusable-values.php` and the `REUSABLE_VALUES_VERSION` constant are equal.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Write the code and the documents.** README: what it does, requirements, installing by copying `reusable-values/`, the shortcodes, using values from code (the spec's example, with the `function_exists` fallback), the `reusable_values_changed` payload, site plugins, development commands, license. It says that deactivating or deleting the plugin keeps the tables. Suggested privacy-policy text goes through `wp_add_privacy_policy_content()` on `admin_init`. Check every statement in the user guide against the finished screens.
- [x] **Step 4: Run, see them pass, `composer check`, and commit** `feat: add personal data export and the documentation`.

> **As built (`eff7e04`):** diverged — every exported value is escaped, entities included, because WordPress strips tags from the export; each entry also gives the name saved with it; the eraser reports a failed read and does not throw; entries of a deleted account can't be found by email, and the policy text says so; the policy test fires only this plugin's `admin_init` callback; reason: the export must show what was stored, one plugin's failure must not end everyone's erasure request, and WooCommerce's own callbacks stop with an error outside a real admin request.

---

### Task 15: Browser and security tests

**Files:**

- Create: `package.json`
- Create: `package-lock.json`
- Create: `playwright.config.js`
- Create: `tests/browser/helpers.js`
- Create: `tests/browser/scripts/reset.php`
- Create: `tests/browser/scripts/seed.php`
- Create: `tests/browser/values.spec.js`
- Create: `tests/browser/history.spec.js`
- Create: `tests/browser/woocommerce.spec.js`
- Create: `tests/browser/public.spec.js`
- Modify: `.github/workflows/ci.yml`
- Modify: `README.md`
- Test: `tests/integration/SecurityTest.php`

**Interfaces:**

- Consumes: the finished plugin and test site at `http://localhost:8095`. `Tab::actions(): list<string>` and `Page::tabs()` (Task 11): every posted or downloaded action name of a tab.
- Produces: `npx playwright test`, run on the host with Chromium only, one worker (the tests share one site).

**Package and config rules:**

- `package.json` is `private: true`, has no `type` field (a `"type": "module"` would break the CommonJS `module.exports` in `validation.js` and `tests/js/`) and no `version`. It uses exact version pins taken from `npm view`. `package-lock.json` is committed, because CI runs `npm ci`.
- `playwright.config.js` sets `workers: 1`, `fullyParallel: false`, `retries: 0` and `forbidOnly: true`, with one Chromium project and `permissions: ['clipboard-read', 'clipboard-write']`.
- Specs never use `test.skip`, so a skipped WooCommerce test can't count as a pass.
- Each spec uses one `test.describe` per feature. Each test has a doc comment "When …, the page should …" with `Rule under test: …`.
- Axe runs with `.include( '#wpbody-content .wrap' )`.

- [x] **Step 1: Write the browser tests.**

  - `helpers.js` has one `wp( script )` function that runs `docker compose run --rm -T cli php -d memory_limit=512M /usr/local/bin/wp --allow-root eval-file /app/tests/browser/scripts/<script>` (the same form as Task 1 Step 3). It signs in once with a saved state kept in `test-results/`.
  - `reset.php` repeats `IntegrationTestCase::setUp()`: it empties the three tables, deletes the options `reusable_values_%` except the database version, and deletes the posts of the test types. It also sets `show_avatars` to 0. `seed.php` creates what the specs need: a published page that uses a value, products, a coupon, and a synced pattern if a spec uses one.
  - A fixture in `helpers.js` attaches `page.on( 'console' )`, `page.on( 'pageerror' )`, `page.on( 'requestfailed' )` and `page.on( 'response' )` before the first `goto`. It counts a request only when its origin is `http://localhost:8095`, and ignores `/favicon.ico`. On the plugin's own page, any console error, page error, failed request or error response fails the test. On a WooCommerce edit screen, a test fails only when the message or its stack names `/plugins/reusable-values/`.
  - Invalid input shows the message beside the field and disables Save; correcting it enables Save. After an invalid input, the field has `aria-invalid="true"` and its `aria-describedby` names the error element. Add, edit, and see the value change on a public page.
  - A page saved by script with invalid data (Save enabled by hand) is still refused by the server.
  - Choosing a type: pressing ArrowDown in the type select does not leave the page. Only the **Show fields** button loads the fields for the type.
  - The formatted-text editor: type, make bold, save, and see it on a page.
  - Delete popup: Cancel has the focus; Cancel, and Escape, close it and delete nothing; focus returns; Delete works; a value in use can't be deleted and the page using it is listed.
  - The help link opens the Help tab. Copy shortcode puts the right text on the clipboard, and afterward `#a11y-speak-polite` contains "Copied".
  - The whole add form works with the keyboard alone, and `@axe-core/playwright` finds no serious or critical problem inside `#wpbody-content .wrap` of each tab.
  - WooCommerce through the real edit screens: a new product has no blank first entry; changing its price records the old and new price and the person's name; a coupon's amount likewise; quick edit too.
  - History: filter, restore an earlier value, download the CSV. Backup: download, change a value, restore with the preview.

- [x] **Step 2: Write `SecurityTest`.**
  - For every form action, ajax action and download: no permission and a bad nonce are both refused and change nothing. One data provider covers the full list. It is built from `Page::tabs()` and each tab's `actions()`, plus every `wp_ajax_reusable_values_*` key in `$wp_filter`. Each case asserts that the tables and options are unchanged and that no data appears in the response.
  - A second test fails when a `check_admin_referer(` or `check_ajax_referer(` call exists in `src/` for a name that is not in that list, so a new action can't be missed.
  - For every type, `"><script>alert(1)</script>` is either refused or shown escaped in each HTML place: the shortcode output, the list, the form, the history (including the `reason` field), the notices, the backup preview (use a hostile file) and the personal-data export.
  - The CSV is not HTML. Assert that the cell is quoted with the quote doubled (`"""><script>alert(1)</script>"`), and that the response has `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. For the backup file, assert the same two headers and that the text is JSON-escaped.
  - A coupon's code is absent from the public pages, the shortcode output, the one backup file, the CSV and the personal-data export.
- [x] **Step 3: Run them,** fix what they find in the plugin (each fix with its own test), and add the CI `browser` job. It has `permissions: contents: read`. It copies the `integration` job's site steps, then runs `npm ci`, `npx playwright install --with-deps chromium` and `npx playwright test`. On failure it uploads `playwright-report/`.
- [x] **Step 4: Run every suite from a clean site:** `docker compose down -v`; `docker compose run --rm -T php composer install`; `docker compose run --rm -T cli sh /app/docker/setup.sh`; `docker compose run --rm -T php composer check`; the integration command from Task 1; `node --test tests/js/validation.test.js tests/js/catch-up.test.js`; `npm ci`; `npx playwright install chromium`; `npx playwright test`. All pass.
- [x] **Step 5: Commit** `test: add browser and security tests`.

> **As built (`f459a21`):** diverged — `reset.php` deletes the posts before it empties the tables; the scan for unguarded actions also reads `wp_verify_nonce()`; adds `HistoryTab::ARGUMENTS`; the Store tab shows coupon codes to people who can manage WooCommerce, so the coupon check leaves it out; the fixes are a stylesheet rule that hides **Try again** and a help link that waits for WordPress to open the panel; reason: deleting a product writes history, the ajax classes verify tokens themselves, and the browser tests found both faults.

## Divergence index

<!-- generated by plan_map.py --write-index; do not edit -->

| Task | SHA | Divergence |
|---|---|---|
| 1 | `abd974e` | the start-file harness has its own tests (`HarnessTest`), keeps each script's output, error text and exit code (`ScriptState`, `errorsOf()`, `exitCodeOf()`), and `finishWp()`/`runWp()` return all standard output including the `ready` line; the `ABSPATH` guard comes after `namespace`; test posts are removed by an ID baseline that `setup.sh` stores; `run-without-woocommerce.sh` turns WooCommerce back on from an exit trap; also adds the `without-woocommerce` test group, a `composer validate` step in CI and more `phpcs.xml.dist` exclusions, each with its reason beside it; reason: a broken harness would make the later concurrency tests pass without testing anything, and PHP requires `namespace` right after `declare`. |
| 2 | `fa110cf` | `InvalidLimits` has `$reason` instead of `$code`; formatted text is stored trimmed after cleaning; `Limits::fromArray()` refuses any key that doesn't suit the type; reason: PHP can't redeclare `Exception::$code` as a readonly string, and untrimmed cleaner output would make `isStorable()` disagree with `check()`. |
| 3 | `2dc7f19` | `range_below` also refuses a leading zero and more than 15 digits; `names()` skips a shortcode with an empty name; a control character in a Task 2 test label was replaced and tests were added to Task 2's files; reason: these match the whole-number rule, and the mutation run needed valid coverage XML and found real gaps. Mutation run: 16 survivors, all equivalent, in `docs/mutation-survivors.md`. |
| 4 | `de6c37f` | `Db` checks the connection number after every call too, and its reads use `query()` so that a lost connection raises `DbError`; `isBusy()` also covers autocommit switched off; `onCommit()` runs at once outside a transaction; `HistoryQuery::$types` holds enum cases; `latestOf()` has a key for every requested item; `History` builds its own variable-length placeholder lists; `RouteDetector` has its own tests; `Schema::install()` also converts a table that is not InnoDB, because the locks and transactions need it; reason: WordPress reconnects inside its own call, and hides a failed read from `get_results()`. |
| 5 | `4e965a7` | an accepted save that changes nothing returns `saved` true and `changed` false; refusals about the whole request (`changed_since`, `gone`, `required`, `in_use`, `nothing_to_restore`, `not_saved`) are under `form`, type refusals under `type`, `name_taken` under `name`, and `limits_exclude_value` under `limits`; `convertAll()` throws `DbError` when it can't save; an unclosed tag at the end of a text counts as removed HTML; `Validator::trim()` is public; reason: the plan left these keys open, and a silent failed upgrade would later look like an outside change. |
| 6 | `48a256a` | adds `Registry::register()` and `Reader::native()` for the two public functions; an unknown settings key is refused with a developer warning; `Sync::failures()` can also hold `type_fixed`; its hook-up to the notices moves to Task 11; reason: the public functions need them, and the notices don't exist yet. |
| 7 | `811d05a` | brackets are encoded as `&#x5B;` and `&#x5D;`, not `&#91;` and `&#93;`; a web link with brackets can't be stored, so that case is tested on the renderer directly; the old-style text widget works, so the spec no longer lists it as an exception; reason: WordPress decodes `&#91;` at the end of every `do_shortcode()` call, so a second call would have run the shortcode. |
| 8 | `956d96e` | the three-second budget counts only time spent waiting for locks; an item that is gone and was never recorded is skipped; restoring from the trash gives WooCommerce's previous status, not always draft; the skipped-items log line is `recorder_skipped` with `time_budget` and `items_left`; reason: counting all work dropped items from a large import with nobody holding a lock, and WordPress's cleanup of abandoned drafts would have filled the history. |
| 9 | `21d22f9` | both shortcodes are registered without WooCommerce too, where they follow the unknown-item rule; the discount type is read from the stored meta; the gone phase skips deleted items in SQL; adds `CatchUpStep`, `ShownItem` and `Plugin::catchUp()`; a caller must stop at the first failed step; the coupon shortcode also accepts the old type `percent_product`, which WooCommerce reads as `percent`; reason: a page never shows raw shortcode text, WooCommerce hides an unknown discount type, and the check would have slowed down with every deleted item. |
| 10 | `d9d8364` | a post without a title is listed as "(no title)" too; post links are built directly, and templates, template parts and values have none; widgets in an orphaned sidebar count as inactive; adds `Plugin::usage()`; reason: `get_edit_post_link()` returns nothing when the current user can't edit the post, and WordPress treats orphaned sidebars as inactive. |
| 11 | `7b70353` | `Page` gets its setup step through `Page::setup()`; adds `UsageHit::$valueName`, `History::latestEntryOf()`, `Reader::findProblems()` and `Plugin::page()`; the delete window has its own token field, `rv_delete_nonce`; a delete is refused when the usage search fails; the dismiss link returns to the plugin page; adds `tests/js/admin.test.js`, which the hook, CI and README commands run too; reason: the notices must not log on every admin page, two token fields on one page shared an id, and a failed search must not look like an unused value. |
| 12 | `61189ce` | adds `Source::titles()`, `History::recentItems()` and a header-only or marked-incomplete CSV; the CSV's first column is `Entry ID`; the item filter holds `source:item` and lists the 200 items with the newest entries; `ValueForm` needed no change; the integration tests were written after the code and checked by breaking it; reason: a title query for each item was slow, a file that starts with `ID` can be misread by Excel, and an item number alone can't tell a product from a coupon. |
| 13 | `e87eadf` | `RestorePreview::of()` takes no validator; a restore skips the loop check of each single add, because the whole set was checked; the preview lists each field that differs; adds `ValueStore::readAllOrFail()`; the download sends its headers only once the values are read; reason: the order of writing could refuse a valid restore, "Would be changed" could show the same text twice, and a failed read could pass for an empty site. |
| 14 | `eff7e04` | every exported value is escaped, entities included, because WordPress strips tags from the export; each entry also gives the name saved with it; the eraser reports a failed read and does not throw; entries of a deleted account can't be found by email, and the policy text says so; the policy test fires only this plugin's `admin_init` callback; reason: the export must show what was stored, one plugin's failure must not end everyone's erasure request, and WooCommerce's own callbacks stop with an error outside a real admin request. |
| 15 | `f459a21` | `reset.php` deletes the posts before it empties the tables; the scan for unguarded actions also reads `wp_verify_nonce()`; adds `HistoryTab::ARGUMENTS`; the Store tab shows coupon codes to people who can manage WooCommerce, so the coupon check leaves it out; the fixes are a stylesheet rule that hides **Try again** and a help link that waits for WordPress to open the panel; reason: deleting a product writes history, the ajax classes verify tokens themselves, and the browser tests found both faults. |

## Changes after the branch review

The review of the finished branch found no critical fault. Its fixes changed these things that the tasks above describe differently:

- **Downloads (Tasks 12 and 13):** the CSV and the backup are built whole in a temporary stream and sent only when complete. There is no CSV marked incomplete any more. The length header is left out when PHP compresses the response.
- **Restoring from a file (Task 13):** the parser reads only the values of the plugin's own file, not its history. A file cut short, or a reformatted file too big for the memory, is refused with a message.
- **History restore (Task 12):** the confirmation lists every field that the restore writes.
- **Escaping (Tasks 7, 11 and 12):** plain text goes through `reusable_values_escape_text()`, so text such as `&amp;` shows and saves as typed. The user name is stored as text.
- **Store (Tasks 4 to 6):** a failed read is remembered for the request and is not reported as a missing row. `History::append()` works only inside `Db::locked()`. A history code that this version does not know shows as "Unknown". `Log::EVENTS` lists every log event.
- **Labels and limits (Tasks 5 and 11):** `LabelRules` and `Limits::fromTyped()` hold the shared rules, and the browser applies the same ones. A line break counts as one character.
- **Deleting (Task 10):** a failed read of the values makes the usage search fail, so the delete is refused.
- **Recorder (Task 8):** no hook can stop a WooCommerce save, and one item that fails does not stop the others.
- **Form (Task 11):** a red asterisk marks each required field, and the text beside the save button names the fields that are still empty and the ones to correct. This came from the first use of the page, not from the review.
- **Test site (Tasks 1 and 15):** the integration and browser tests have their own site on port 8096, selected by `docker/test.env`, and refuse to run on the site at port 8095, which is for trying things on. Commands above that run tests need `--env-file docker/test.env`.
- **Check cache (Task 1):** phpcs and PHPStan keep their results in `.check-cache/`, and PHPStan keeps its parsed files in the `phpstan` volume, because a run from nothing could pass the 300-second limit of the commit gate. Both checks take about 134 seconds from nothing and 25 after a change to one file. The commit hook now also runs when only a `.dist` settings file changes.
- **Tooling (Tasks 1 and 15):** CI pins Node and waits for the site. The token scan reads PHP tokens.

## Resume State

- Last completed task: Task 15: Browser and security tests
- Commit SHA: f459a21 (the later commits are changes after the review)
- Checkboxes: 75/75 ticked
- Next task: none (plan complete, branch review fixes applied, then changes from the first use of the page)
- Known-failing tests / caveats: none; CI passed on `c359494`; the release comes after the merge

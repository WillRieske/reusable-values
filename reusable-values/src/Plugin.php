<?php
/**
 * The plugin's start-up.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Admin\BackupTab;
use ReusableValues\Admin\CatchUpAjax;
use ReusableValues\Admin\EntryView;
use ReusableValues\Admin\HistoryCsv;
use ReusableValues\Admin\HistoryTab;
use ReusableValues\Admin\Notices;
use ReusableValues\Admin\Page;
use ReusableValues\Admin\UsageAjax;
use ReusableValues\Admin\ValueForm;
use ReusableValues\Admin\ValuesTab;
use ReusableValues\Admin\WooCommerceTab;
use ReusableValues\Backup\Exporter;
use ReusableValues\Core\Validator;
use ReusableValues\Registry\Reader;
use ReusableValues\Registry\Registry;
use ReusableValues\Registry\Sync;
use ReusableValues\Shortcode\ValueRenderer;
use ReusableValues\Shortcode\ValueShortcode;
use ReusableValues\Source\Source;
use ReusableValues\Source\Sources;
use ReusableValues\Source\ValueSource;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Usage\UsageSearch;
use ReusableValues\WooCommerce\CatchUp;
use ReusableValues\WooCommerce\CatchUpStep;
use ReusableValues\WooCommerce\CouponShortcode;
use ReusableValues\WooCommerce\PriceShortcode;
use ReusableValues\WooCommerce\Recorder;
use ReusableValues\WooCommerce\WooCommerceSource;

/**
 * Builds the plugin's objects once and registers their WordPress hooks.
 */
final class Plugin {

	/**
	 * The permission to manage values and their history.
	 */
	public const CAPABILITY = Access::MANAGE;

	/**
	 * The value store, built once by {@see self::boot()}.
	 *
	 * @var ValueStore|null
	 */
	private static ?ValueStore $store = null;

	/**
	 * The registrations, built once by {@see self::boot()}.
	 *
	 * @var Registry|null
	 */
	private static ?Registry $registry = null;

	/**
	 * The reader for code, built once by {@see self::boot()}.
	 *
	 * @var Reader|null
	 */
	private static ?Reader $reader = null;

	/**
	 * The sources of history, built once on `plugins_loaded`.
	 *
	 * @var Sources|null
	 */
	private static ?Sources $sources = null;

	/**
	 * The catch-up check, built on `plugins_loaded` when the store software is active.
	 *
	 * @var CatchUp|null
	 */
	private static ?CatchUp $catchUp = null;

	/**
	 * The search for where a value is used, built once by {@see self::boot()}.
	 *
	 * @var UsageSearch|null
	 */
	private static ?UsageSearch $usage = null;

	/**
	 * The admin page, built once by {@see self::boot()}.
	 *
	 * @var Page|null
	 */
	private static ?Page $page = null;

	/**
	 * Gives the value store.
	 *
	 * @throws \LogicException When the plugin has not started.
	 */
	public static function store(): ValueStore {
		return self::$store ?? throw new \LogicException( 'The plugin has not started.' );
	}

	/**
	 * Gives the admin page.
	 *
	 * @throws \LogicException When the plugin has not started.
	 */
	public static function page(): Page {
		return self::$page ?? throw new \LogicException( 'The plugin has not started.' );
	}

	/**
	 * Gives the search for where a value is used.
	 *
	 * @throws \LogicException When the plugin has not started.
	 */
	public static function usage(): UsageSearch {
		return self::$usage ?? throw new \LogicException( 'The plugin has not started.' );
	}

	/**
	 * Gives the registry of required values.
	 *
	 * @throws \LogicException When the plugin has not started.
	 */
	public static function registry(): Registry {
		return self::$registry ?? throw new \LogicException( 'The plugin has not started.' );
	}

	/**
	 * Gives the reader that code uses to read values.
	 *
	 * @throws \LogicException When the plugin has not started.
	 */
	public static function reader(): Reader {
		return self::$reader ?? throw new \LogicException( 'The plugin has not started.' );
	}

	/**
	 * Gives the sources of history.
	 *
	 * @throws \LogicException When the plugins have not finished loading.
	 */
	public static function sources(): Sources {
		return self::$sources ?? throw new \LogicException( 'The plugin has not started.' );
	}

	/**
	 * Gives the catch-up check, or null while the store software is not active.
	 */
	public static function catchUp(): ?CatchUp {
		return self::$catchUp;
	}

	/**
	 * Gives the catch-up check.
	 *
	 * @throws \LogicException When the store software is not active.
	 */
	private static function requireCatchUp(): CatchUp {
		return self::$catchUp ?? throw new \LogicException( 'The store software is not active.' );
	}

	/**
	 * Starts the plugin. This is the only place that lists the admin page's tabs.
	 *
	 * @param string $file The main plugin file, which WordPress needs for its activation hook.
	 */
	public static function boot( string $file ): void {
		global $wpdb;
		$db          = new Db( $wpdb );
		$schema      = new Schema( $db );
		$change_log  = new ChangeLog();
		$history     = new History( $db, $change_log );
		$validator   = new Validator( new WpHtmlCleaner() );
		self::$store = new ValueStore( $db, $history, $schema, $validator );
		self::$usage = new UsageSearch( self::$store, $db, $wpdb );
		$detector    = new RouteDetector();
		$detector->register();

		self::$registry = new Registry( self::$store, $validator );
		self::$reader   = new Reader( self::$store, $history, self::$registry, $validator );
		$sync           = new Sync( self::$store, self::$registry );
		( new ValueShortcode( new ValueRenderer( self::$reader, new WpHtmlCleaner() ) ) )->register();
		$registry = self::$registry;
		// Registered whether or not the store software is active, so that a page never shows the raw shortcode text: without the software they follow the unknown-name rule.
		( new PriceShortcode() )->register();
		( new CouponShortcode() )->register();

		$reader = self::$reader;
		// The notices look for problems without logging them, so a standing problem adds nothing to the log on each page.
		$problem = static fn(): array => $reader->findProblems();

		// The sources are built on plugins_loaded, after this runs, so the tabs ask for them when they need them.
		$sources     = static fn(): Sources => self::sources();
		$view        = new EntryView( $sources );
		$values_tab  = new ValuesTab( self::$store, $registry, $reader, $history, self::$usage, new ValueForm( self::$store, $registry ), $detector, $view );
		$history_tab = new HistoryTab( $history, self::$store, $sources, $view, new HistoryCsv( $history, $view ), $detector );
		$store_tab   = new WooCommerceTab(
			static fn(): ?Source => null === self::$sources ? null : self::$sources->owning( 'product' ),
			static fn(): ?int => self::$catchUp?->finishedAt()
		);
		$backup_tab  = new BackupTab( self::$store, $history, new Exporter( self::$store, $history, $sources ), $detector );
		self::$page  = new Page( $values_tab, $history_tab, $store_tab, $backup_tab );
		self::$page->setup(
			static function () use ( $schema, $detector ): void {
				$schema->installIfNeeded();
				// A change made directly in the database is recorded before the page shows any value.
				self::store()->recordOutsideChanges( Actor::unknown( $detector->route() ) );
				self::store()->forget();
			},
			static fn(): ?string => $schema->isReady() ? null : __( 'The plugin\'s database tables are missing or are not InnoDB tables, and they could not be created. Look for write_failed in the PHP error log for the reason, and ask your host or developer to check the database user\'s permissions.', 'reusable-values' )
		);
		self::$page->register();
		( new Privacy( $history, $view ) )->register();
		$usage = self::$usage;
		( new UsageAjax( static fn( string $name ): array => $usage->find( $name ) ) )->register();
		( new CatchUpAjax(
			static fn( string $cursor ): CatchUpStep => self::requireCatchUp()->batch( $cursor ),
			static fn(): bool => null !== self::$catchUp && null !== self::$sources && ( self::$sources->owning( 'product' )?->isVisible() ?? false )
		) )->register();
		( new Notices(
			$problem,
			array( $sync, 'failures' ),
			$history,
			static function (): bool {
				if ( null === self::$catchUp || null !== self::$catchUp->finishedAt() || null === self::$sources ) {
					return false;
				}
				return self::$sources->owning( 'product' )?->isVisible() ?? false;
			}
		) )->register();

		register_activation_hook(
			$file,
			static function () use ( $schema ): void {
				$schema->install();
				$role = get_role( 'administrator' );
				if ( null !== $role ) {
					$role->add_cap( self::CAPABILITY );
				}
			}
		);

		// admin-post.php and profile.php run admin_init for visitors and subscribers, and a visitor's request never writes.
		add_action(
			'admin_init',
			static function () use ( $schema ): void {
				if ( current_user_can( self::CAPABILITY ) || current_user_can( 'activate_plugins' ) ) {
					$schema->installIfNeeded();
				}
			},
			1
		);
		add_action( 'cli_init', array( $schema, 'installIfNeeded' ) );

		// Registered values are collected early, so that every later hook can read them.
		add_action( 'init', array( $registry, 'open' ), 5 );
		// Only an admin request writes: a manager's admin page, or the command line. The command line has no admin_init, so it syncs after loading.
		$run_sync = static function () use ( $sync, $detector ): void {
			if ( Access::isAdminRequest() ) {
				$sync->run( Actor::system( $detector->route() ) );
			}
		};
		add_action( 'admin_init', $run_sync, 20 );
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) {
			add_action( 'wp_loaded', $run_sync );
		}
		add_action( 'shutdown', array( $change_log, 'announce' ), 20 );

		// WooCommerce's main file has run by then, so its class tells whether it is active.
		add_action(
			'plugins_loaded',
			static function () use ( $db, $schema, $history, $detector, $wpdb ): void {
				$list = array( new ValueSource( self::store(), static fn( string $name ): string => Page::url( array( 'edit' => $name ) ) ) );
				if ( class_exists( 'WooCommerce' ) ) {
					$woo    = new WooCommerceSource( $db, $wpdb );
					$list[] = $woo;
					( new Recorder( $db, $history, $schema, $woo, $detector ) )->register();
					self::$catchUp = new CatchUp( $db, $history, $woo, $detector );
				}
				self::$sources = new Sources( ...$list );
			}
		);
	}
}

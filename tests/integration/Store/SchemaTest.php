<?php
/**
 * Tests for the plugin's tables.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Store;

use ReusableValues\Store\Db;
use ReusableValues\Store\Schema;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Checks that the three tables are created, upgraded and trusted only when they are InnoDB.
 */
final class SchemaTest extends IntegrationTestCase {

	/**
	 * The name of the activation action WordPress fires for this plugin.
	 */
	private const ACTIVATION = 'activate_reusable-values/reusable-values.php';

	/**
	 * The three short names of the tables.
	 */
	private const TABLES = array( 'values', 'history', 'items' );

	/**
	 * The database under test.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * Makes sure the tables exist before each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->db = new Db( $wpdb );
		$this->installTables();
	}

	/**
	 * Puts back what a test dropped or changed.
	 */
	protected function tearDown(): void {
		$this->installTables();
		parent::tearDown();
	}

	// region install

	/**
	 * When the tables are missing, install should create all three as InnoDB and store the version.
	 *
	 * Method under test: {@see Schema::install()}
	 */
	public function test_install_creates_the_three_tables_as_innodb(): void {
		// Arrange.
		$this->drop_tables();
		delete_option( 'reusable_values_db_version' );
		$schema = new Schema( $this->db );

		// Act.
		$result = $schema->install();

		// Assert.
		$this->assertTrue( $result );
		foreach ( self::TABLES as $which ) {
			$this->assertSame( 'InnoDB', $this->engine_of( $which ), "The {$which} table is not InnoDB." );
		}
		$this->assertSame( 1, (int) get_option( 'reusable_values_db_version' ) );
	}

	/**
	 * When install runs twice, it should succeed both times and keep the rows.
	 *
	 * Method under test: {@see Schema::install()}
	 */
	public function test_install_twice_is_safe(): void {
		// Arrange.
		$schema = new Schema( $this->db );
		$this->db->insert(
			'items',
			array(
				'source' => 'value',
				'item'   => 'kept',
			)
		);

		// Act.
		$first  = $schema->install();
		$second = $schema->install();

		// Assert.
		$this->assertTrue( $first );
		$this->assertTrue( $second );
		$this->assertSame( '1', $this->db->single( 'SELECT COUNT(*) FROM %i', $this->db->table( 'items' ) ) );
	}

	/**
	 * When a table is MyISAM, install should convert it to InnoDB.
	 *
	 * Method under test: {@see Schema::install()}
	 */
	public function test_install_converts_a_myisam_table(): void {
		// Arrange.
		$this->db->run( 'ALTER TABLE %i ENGINE=MyISAM', $this->db->table( 'items' ) );

		// Act.
		$result = ( new Schema( $this->db ) )->install();

		// Assert.
		$this->assertTrue( $result );
		$this->assertSame( 'InnoDB', $this->engine_of( 'items' ) );
	}

	// endregion install

	// region isReady

	/**
	 * When one table is missing, isReady should be false.
	 *
	 * Method under test: {@see Schema::isReady()}
	 */
	public function test_it_is_not_ready_when_a_table_is_missing(): void {
		// Arrange.
		$this->db->run( 'DROP TABLE %i', $this->db->table( 'history' ) );

		// Act.
		$ready = ( new Schema( $this->db ) )->isReady();

		// Assert.
		$this->assertFalse( $ready );
	}

	/**
	 * When one table is MyISAM, isReady should be false.
	 *
	 * Method under test: {@see Schema::isReady()}
	 */
	public function test_it_is_not_ready_when_a_table_is_not_innodb(): void {
		// Arrange.
		$this->db->run( 'ALTER TABLE %i ENGINE=MyISAM', $this->db->table( 'values' ) );

		// Act.
		$ready = ( new Schema( $this->db ) )->isReady();

		// Assert.
		$this->assertFalse( $ready );
	}

	/**
	 * When isReady said no and install then fixed it, the same object should say yes.
	 *
	 * Method under test: {@see Schema::isReady()}
	 */
	public function test_install_clears_the_remembered_answer(): void {
		// Arrange.
		$this->db->run( 'DROP TABLE %i', $this->db->table( 'items' ) );
		$schema = new Schema( $this->db );
		$before = $schema->isReady();

		// Act.
		$schema->install();
		$after = $schema->isReady();

		// Assert.
		$this->assertFalse( $before );
		$this->assertTrue( $after );
	}

	/**
	 * When all tables exist, isReady should be true and should not ask the database a second time.
	 *
	 * Method under test: {@see Schema::isReady()}
	 */
	public function test_the_answer_is_remembered_for_the_request(): void {
		// Arrange.
		global $wpdb;
		$schema = new Schema( $this->db );
		$schema->isReady();
		$before = $wpdb->num_queries;

		// Act.
		$ready = $schema->isReady();

		// Assert.
		$this->assertTrue( $ready );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	// endregion isReady

	// region installIfNeeded

	/**
	 * When a table is missing but the stored version is current, installIfNeeded should still create it.
	 *
	 * Method under test: {@see Schema::installIfNeeded()}
	 */
	public function test_install_if_needed_repairs_a_missing_table(): void {
		// Arrange.
		$schema = new Schema( $this->db );
		$schema->isReady();
		$this->db->run( 'DROP TABLE %i', $this->db->table( 'history' ) );

		// Act.
		$schema->installIfNeeded();

		// Assert.
		$this->assertTrue( $schema->isReady() );
	}

	/**
	 * When the stored version is older, installIfNeeded should install and store the new version.
	 *
	 * Method under test: {@see Schema::installIfNeeded()}
	 */
	public function test_install_if_needed_upgrades_an_older_version(): void {
		// Arrange.
		update_option( 'reusable_values_db_version', 0 );

		// Act.
		( new Schema( $this->db ) )->installIfNeeded();

		// Assert.
		$this->assertSame( 1, (int) get_option( 'reusable_values_db_version' ) );
	}

	/**
	 * When an anonymous visitor requests admin-post.php while a table is missing, nothing should be created.
	 *
	 * Method under test: {@see Schema::installIfNeeded()}
	 */
	public function test_an_anonymous_request_creates_nothing(): void {
		// Arrange.
		$this->db->run( 'DROP TABLE %i', $this->db->table( 'history' ) );

		// Act.
		$response = wp_remote_get( 'http://wordpress/wp-admin/admin-post.php', array( 'timeout' => 30 ) );

		// Assert.
		$this->assertNotInstanceOf( \WP_Error::class, $response );
		$this->assertFalse( ( new Schema( $this->db ) )->isReady() );
	}

	/**
	 * When an administrator requests admin-post.php while a table is missing, the table should be created.
	 *
	 * Method under test: {@see Schema::installIfNeeded()}
	 */
	public function test_an_administrator_request_creates_a_missing_table(): void {
		// Arrange.
		$this->db->run( 'DROP TABLE %i', $this->db->table( 'history' ) );
		$cookies = $this->cookiesFor( $this->asManager() );

		// Act.
		$response = wp_remote_get(
			'http://wordpress/wp-admin/admin-post.php',
			array(
				'timeout' => 30,
				'cookies' => $cookies,
			)
		);

		// Assert.
		$this->assertNotInstanceOf( \WP_Error::class, $response );
		$this->assertTrue( ( new Schema( $this->db ) )->isReady() );
	}

	/**
	 * When a WP-CLI command runs while a table is missing, the table should be created without any permission check.
	 *
	 * Method under test: {@see Schema::installIfNeeded()}
	 */
	public function test_a_command_line_run_creates_a_missing_table(): void {
		// Arrange.
		$this->db->run( 'DROP TABLE %i', $this->db->table( 'history' ) );

		// Act.
		$this->runWp( 'route.php', array( 'cli' ) );

		// Assert.
		$this->assertTrue( ( new Schema( $this->db ) )->isReady() );
	}

	/**
	 * When the tables cannot be created, installIfNeeded should try once in the request and log the failure once.
	 *
	 * Method under test: {@see Schema::installIfNeeded()}
	 */
	public function test_install_if_needed_does_not_retry_a_failed_install_in_the_same_request(): void {
		// Arrange.
		$this->drop_tables();
		delete_option( 'reusable_values_db_version' );
		$schema   = new Schema( $this->db );
		$attempts = 0;
		$refuse   = static function ( mixed $query ) use ( &$attempts ): mixed {
			if ( is_string( $query ) && 1 === preg_match( '/^\s*CREATE TABLE/i', $query ) ) {
				++$attempts;
				return 'SELECT * FROM rv_no_such_table';
			}
			return $query;
		};
		add_filter( 'query', $refuse );

		// Act.
		$events = array();
		try {
			$this->loggedEvents(
				static function () use ( $schema ): void {
					$schema->installIfNeeded();
					$schema->installIfNeeded();
					$schema->installIfNeeded();
				},
				$events
			);
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Assert.
		$this->assertSame( 1, $attempts );
		$this->assertCount( 1, $events );
		$this->assertSame( 'write_failed', $events[0]['event'] );
		$this->assertFalse( $schema->isReady() );
	}

	/**
	 * When an earlier install failed in the request, install should still try again, because activation asks for it by name.
	 *
	 * Method under test: {@see Schema::install()}
	 */
	public function test_install_itself_always_tries_again(): void {
		// Arrange.
		$this->drop_tables();
		delete_option( 'reusable_values_db_version' );
		$schema = new Schema( $this->db );
		$refuse = static fn( mixed $query ): mixed => is_string( $query ) && 1 === preg_match( '/^\s*CREATE TABLE/i', $query ) ? 'SELECT * FROM rv_no_such_table' : $query;
		add_filter( 'query', $refuse );
		$events = array();
		try {
			$this->loggedEvents( static fn(): bool => $schema->install(), $events );
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Act.
		$result = $schema->install();

		// Assert.
		$this->assertTrue( $result );
	}

	// endregion installIfNeeded

	// region activation

	/**
	 * When the plugin is activated, it should install the tables and give administrators the permission.
	 *
	 * Method under test: {@see \ReusableValues\Plugin::boot()}
	 */
	public function test_activation_installs_and_grants_the_permission(): void {
		// Arrange.
		$this->drop_tables();
		$role = get_role( 'administrator' );
		$this->assertNotNull( $role );
		$role->remove_cap( 'manage_reusable_values' );

		// Act.
		do_action( self::ACTIVATION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's own activation hook.

		// Assert.
		$this->assertTrue( ( new Schema( $this->db ) )->isReady() );
		$this->assertTrue( $role->has_cap( 'manage_reusable_values' ) );
	}

	// endregion activation

	/**
	 * Drops all three tables.
	 */
	private function drop_tables(): void {
		foreach ( self::TABLES as $which ) {
			$this->db->run( 'DROP TABLE IF EXISTS %i', $this->db->table( $which ) );
		}
	}

	/**
	 * Gives a table's storage engine.
	 *
	 * @param string $which The short table name.
	 */
	private function engine_of( string $which ): ?string {
		return $this->db->single( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->db->table( $which ) );
	}
}

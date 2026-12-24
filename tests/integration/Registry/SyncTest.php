<?php
/**
 * Tests for creating and updating required values from their registrations.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Registry;

use ReusableValues\Access;
use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Registry\Registry;
use ReusableValues\Registry\Sync;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryEntry;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

// The tests drop and recreate the plugin's tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Checks who may create required values, what is recorded when the code changes, and what is left alone.
 */
final class SyncTest extends IntegrationTestCase {

	use RegistersValues;

	/**
	 * The option the must-use fixture reads.
	 */
	private const OPTION = 'reusable_values_test_registrations';

	/**
	 * The store.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The history.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * The registry the sync reads.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * The sync under test.
	 *
	 * @var Sync
	 */
	private Sync $sync;

	/**
	 * The actor of the sync.
	 *
	 * @var Actor
	 */
	private Actor $actor;

	/**
	 * Where the fixture is copied to.
	 *
	 * @var string
	 */
	private string $fixture_target;

	/**
	 * The users made for real requests.
	 *
	 * @var list<int>
	 */
	private array $users = array();

	/**
	 * Builds the objects and makes sure the tables exist.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$db                   = new Db( $wpdb );
		$validator            = new Validator( new WpHtmlCleaner() );
		$this->history        = new History( $db, new ChangeLog() );
		$this->store          = new ValueStore( $db, $this->history, new Schema( $db ), $validator );
		$this->registry       = new Registry( $this->store, $validator );
		$this->sync           = new Sync( $this->store, $this->registry );
		$this->actor          = Actor::system( Route::Admin );
		$this->fixture_target = WPMU_PLUGIN_DIR . '/register-values.php';
		$this->listenForWarnings();
	}

	/**
	 * Removes the fixture, the users and the tables a test dropped.
	 */
	protected function tearDown(): void {
		$this->stopListening();
		if ( file_exists( $this->fixture_target ) ) {
			unlink( $this->fixture_target );
		}
		delete_option( self::OPTION );
		if ( array() !== $this->users ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $this->users as $id ) {
				wp_delete_user( $id );
			}
			$this->users = array();
		}
		$this->installTables();
		parent::tearDown();
	}

	// region run

	/**
	 * When an administrator opens an admin page, the plugin should create each registered value with five Register entries by System.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_an_administrators_page_creates_the_values(): void {
		// Arrange.
		$this->installFixture( array( 'prep-hours' => $this->settings() ) );
		$admin = $this->makeUser( 'administrator' );

		// Act.
		$this->get( '/wp-admin/options-general.php', $admin );

		// Assert.
		$entries = $this->entries( ChangeType::Register );
		$this->assertCount( 5, $entries );
		foreach ( $entries as $entry ) {
			$this->assertSame( 'prep-hours', $entry->item );
			$this->assertSame( 'System', $entry->userName );
			$this->assertSame( 0, $entry->userId );
			$this->assertSame( Route::Admin, $entry->route );
		}
		$this->assertSame( '10', $this->store->find( 'prep-hours' )?->value );
	}

	/**
	 * When a visitor, a visitor's admin-ajax request or an editor opens a page, the plugin should create nothing.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_visitors_and_editors_create_nothing(): void {
		// Arrange.
		$this->installFixture( array( 'prep-hours' => $this->settings() ) );
		$editor = $this->makeUser( 'editor' );

		// Act.
		$this->get( '/' );
		$this->get( '/wp-admin/admin-ajax.php?action=nothing' );
		$this->get( '/wp-admin/index.php', $editor );

		// Assert.
		$this->assertSame( array(), $this->entries( ChangeType::Register ) );
		$this->assertNull( $this->store->find( 'prep-hours' ) );
	}

	/**
	 * When an administrator calls admin-ajax.php, the plugin should create nothing.
	 *
	 * Method under test: {@see Access::isAdminRequest()}
	 */
	public function test_an_administrators_admin_ajax_request_creates_nothing(): void {
		// Arrange.
		$this->installFixture( array( 'prep-hours' => $this->settings() ) );
		$admin = $this->makeUser( 'administrator' );

		// Act.
		$this->get( '/wp-admin/admin-ajax.php?action=nothing', $admin );

		// Assert.
		$this->assertSame( array(), $this->entries( ChangeType::Register ) );
		$this->assertNull( $this->store->find( 'prep-hours' ) );
	}

	/**
	 * When a command-line request starts, the plugin should create the registered values.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_a_command_line_request_creates_the_values(): void {
		// Arrange.
		$this->installFixture( array( 'prep-hours' => $this->settings() ) );

		// Act.
		$handle = $this->startWp( 'harness-echo.php' );
		$output = $this->finishWp( $handle );

		// Assert.
		$this->assertStringStartsWith( 'ready', $output, $this->errorsOf( $handle ) );
		$entries = $this->entries( ChangeType::Register );
		$this->assertCount( 5, $entries );
		$this->assertSame( Route::Cli, $entries[0]->route );
	}

	/**
	 * When the first command-line request runs on a site whose tables are missing, the plugin should create the tables before it creates the registered values.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_the_first_command_line_request_creates_the_tables_before_the_values(): void {
		// Arrange.
		global $wpdb;
		$this->installFixture( array( 'prep-hours' => $this->settings() ) );
		foreach ( array( 'reusable_values', 'reusable_values_history', 'reusable_values_items' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $wpdb->prefix . $table ) );
		}
		delete_option( 'reusable_values_db_version' );

		// Act.
		$handle = $this->startWp( 'harness-echo.php' );
		$output = $this->finishWp( $handle );

		// Assert.
		$this->assertStringStartsWith( 'ready', $output, $this->errorsOf( $handle ) );
		$this->assertCount( 5, $this->entries( ChangeType::Register ) );
		$this->assertSame( '10', $this->store->find( 'prep-hours' )?->value );
	}

	/**
	 * When the code changes the limits, the label and the description, run should record each once as RegistrationUpdate and leave the value alone.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_changed_registration_fields_are_recorded_once(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'prep-hours', $this->settings() );
		$this->sync->run( $this->actor );
		$before = $this->store->find( 'prep-hours' );
		$later  = new Registry( $this->store, new Validator( new WpHtmlCleaner() ) );
		$this->registerInInit(
			$later,
			'prep-hours',
			$this->settings(
				array(
					'max'         => 50,
					'label'       => 'Hours of prep',
					'description' => 'Changed words.',
				)
			)
		);
		$second = new Sync( $this->store, $later );

		// Act.
		$second->run( $this->actor );
		$second->run( $this->actor );

		// Assert.
		$updates = $this->entries( ChangeType::RegistrationUpdate );
		$this->assertSame( array( 'limits', 'label', 'description' ), array_map( static fn( HistoryEntry $entry ): string => $entry->field, array_reverse( $updates ) ) );
		$after = $this->store->find( 'prep-hours' );
		$this->assertNotNull( $before );
		$this->assertNotNull( $after );
		$this->assertSame( '{"min":0,"max":50}', $after->limits );
		$this->assertSame( 'Hours of prep', $after->label );
		$this->assertSame( $before->value, $after->value );
		$this->assertSame( 'System', $updates[0]->userName );
	}

	/**
	 * When the code's default changes after staff saved another value, run should keep the saved value and record nothing.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_a_changed_default_never_overwrites_the_stored_value(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'prep-hours', $this->settings() );
		$this->sync->run( $this->actor );
		$created = $this->store->find( 'prep-hours' );
		$limits  = Limits::fromArray(
			Type::WholeNumber,
			array(
				'min' => 0,
				'max' => 100,
			)
		);
		$staff   = $this->store->update( new Draft( 'prep-hours', Type::WholeNumber, '20', $limits, 'Prep hours', 'How long the work takes.' ), (int) $created?->version, new Actor( 7, 'Pat', Route::Admin ) );
		$this->assertTrue( $staff->saved );
		$count = count( $this->entries() );
		$later = new Registry( $this->store, new Validator( new WpHtmlCleaner() ) );
		$this->registerInInit( $later, 'prep-hours', $this->settings( array( 'default' => 15 ) ) );

		// Act.
		( new Sync( $this->store, $later ) )->run( $this->actor );

		// Assert.
		$this->assertSame( '20', $this->store->find( 'prep-hours' )?->value );
		$this->assertCount( $count, $this->entries() );
	}

	/**
	 * When a required value was removed directly, run should record the outside change and create it again.
	 *
	 * Method under test: {@see Sync::run()}
	 */
	public function test_a_value_removed_directly_is_recorded_and_created_again(): void {
		// Arrange.
		global $wpdb;
		$this->registerInInit( $this->registry, 'prep-hours', $this->settings() );
		$this->sync->run( $this->actor );
		$wpdb->delete( $wpdb->prefix . 'reusable_values', array( 'name' => 'prep-hours' ) );
		$this->store->forget();

		// Act.
		$this->sync->run( $this->actor );

		// Assert.
		$this->assertNotSame( array(), $this->entries( ChangeType::OutsideChange ) );
		$this->assertSame( 10, count( $this->entries( ChangeType::Register ) ) );
		$this->assertSame( '10', $this->store->find( 'prep-hours' )?->value );
		$this->assertSame( array(), $this->sync->failures() );
	}

	/**
	 * When a value was deleted with another type, run should not create it and should say why.
	 *
	 * Method under test: {@see Sync::failures()}
	 */
	public function test_a_deleted_value_with_another_type_is_not_created(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'prep-hours', $this->settings() );
		$this->sync->run( $this->actor );
		$created = $this->store->find( 'prep-hours' );
		$this->store->setRequired( array() );
		$deleted = $this->store->delete( 'prep-hours', (int) $created?->version, static fn(): array => array(), $this->actor );
		$this->assertTrue( $deleted->saved );
		$text = new Registry( $this->store, new Validator( new WpHtmlCleaner() ) );
		$this->registerInInit(
			$text,
			'prep-hours',
			array(
				'type'        => 'short-text',
				'default'     => 'ten',
				'label'       => 'Prep hours',
				'description' => 'How long the work takes.',
			)
		);
		$sync = new Sync( $this->store, $text );

		// Act.
		$sync->run( $this->actor );

		// Assert.
		$this->assertNull( $this->store->find( 'prep-hours' ) );
		$this->assertSame( array( 'prep-hours' => 'type_differs_from_deleted' ), $sync->failures() );
	}

	/**
	 * When a stored value has another type than the registration, run should leave the row alone and report type_fixed.
	 *
	 * Method under test: {@see Sync::failures()}
	 */
	public function test_a_stored_value_with_another_type_is_reported_as_type_fixed(): void {
		// Arrange.
		$text = new Registry( $this->store, new Validator( new WpHtmlCleaner() ) );
		$this->registerInInit(
			$text,
			'prep-hours',
			array(
				'type'        => 'short-text',
				'default'     => 'ten',
				'label'       => 'Prep hours',
				'description' => 'How long the work takes.',
			)
		);
		( new Sync( $this->store, $text ) )->run( $this->actor );
		$before = $this->store->find( 'prep-hours' );
		$this->registerInInit( $this->registry, 'prep-hours', $this->settings() );

		// Act.
		$this->sync->run( $this->actor );

		// Assert.
		$this->assertSame( array( 'prep-hours' => 'type_fixed' ), $this->sync->failures() );
		$this->assertEquals( $before, $this->store->find( 'prep-hours' ) );
	}

	/**
	 * When the write fails because the tables are gone, run should keep not_saved for the name.
	 *
	 * Method under test: {@see Sync::failures()}
	 */
	public function test_a_failed_write_is_reported_as_not_saved(): void {
		// Arrange.
		global $wpdb;
		$this->registerInInit( $this->registry, 'prep-hours', $this->settings() );
		foreach ( array( 'reusable_values', 'reusable_values_history', 'reusable_values_items' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
		}

		// Act.
		$this->sync->run( $this->actor );

		// Assert.
		$this->assertSame( array( 'prep-hours' => 'not_saved' ), $this->sync->failures() );
	}

	// endregion run

	// region reusable_values_changed

	/**
	 * When a registered value is saved as 10 and changed to 20, the listener for the changed action should read 20 when it runs at the end of the request.
	 *
	 * Method under test: {@see \ReusableValues\ChangeLog::announce()}
	 */
	public function test_the_changed_action_sees_the_final_value(): void {
		// Arrange. The script does the work in its own request.

		// Act.
		$handle = $this->startWp( 'registered-change.php' );
		$output = $this->finishWp( $handle );

		// Assert.
		$this->assertStringContainsString( "seen 20\n", $output, $this->errorsOf( $handle ) );
		$this->assertSame( 1, substr_count( $output, 'seen ' ), 'The action should fire once.' );
	}

	// endregion reusable_values_changed

	// region Access

	/**
	 * When a manager and a visitor are asked, canManage should say yes only for the manager.
	 *
	 * Method under test: {@see Access::canManage()}
	 */
	public function test_only_a_manager_can_manage(): void {
		// Arrange.
		$this->asVisitor();
		$visitor = Access::canManage();
		$this->asManager();

		// Act.
		$manager = Access::canManage();

		// Assert.
		$this->assertFalse( $visitor );
		$this->assertTrue( $manager );
	}

	// endregion Access

	/**
	 * Copies the must-use fixture into the site and stores what it registers.
	 *
	 * @param array<string, array<string, mixed>> $registrations Name to settings.
	 */
	private function installFixture( array $registrations ): void {
		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			mkdir( WPMU_PLUGIN_DIR, 0755, true );
		}
		copy( __DIR__ . '/../fixtures/register-values.php', $this->fixture_target );
		update_option( self::OPTION, $registrations, false );
	}

	/**
	 * Creates a user with a role, to be removed after the test.
	 *
	 * @param string $role The role.
	 * @return int The user's ID.
	 */
	private function makeUser( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => $role . '-' . wp_generate_password( 8, false ) . '@example.test',
				'role'       => $role,
			)
		);
		$this->assertIsInt( $id );
		$this->users[] = $id;

		return $id;
	}

	/**
	 * Makes a real request to the site, logged in or not, and checks that it was answered.
	 *
	 * @param string   $path    The path, starting with a slash.
	 * @param int|null $user_id The user to log in, or null for a visitor.
	 */
	private function get( string $path, ?int $user_id = null ): void {
		$response = wp_remote_get(
			'http://wordpress' . $path,
			array(
				'cookies'     => null === $user_id ? array() : $this->cookiesFor( $user_id ),
				'redirection' => 0,
				'timeout'     => 60,
			)
		);
		$this->assertNotInstanceOf( \WP_Error::class, $response );
		$this->assertLessThan( 500, wp_remote_retrieve_response_code( $response ), $path );
		if ( null !== $user_id ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			$this->assertStringNotContainsString( 'wp-login.php', is_string( $location ) ? $location : '', 'The request was not logged in.' );
		}
	}

	/**
	 * Gives the history entries of one change type, newest first, or all of them.
	 *
	 * @param ChangeType|null $type The type.
	 * @return list<HistoryEntry>
	 */
	private function entries( ?ChangeType $type = null ): array {
		$query = new HistoryQuery( array(), null, null === $type ? array() : array( $type ) );
		return $this->history->page( $query, 500 );
	}
}

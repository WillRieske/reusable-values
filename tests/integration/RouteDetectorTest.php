<?php
/**
 * Tests for the route detection.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use ReusableValues\Core\Route;
use ReusableValues\RouteDetector;

// These are Action Scheduler's hook names, not ours.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Checks each route, and the order in which the rules apply.
 */
final class RouteDetectorTest extends IntegrationTestCase {

	/**
	 * The detector under test.
	 *
	 * @var RouteDetector
	 */
	private RouteDetector $detector;

	/**
	 * Builds a detector that listens for Action Scheduler.
	 */
	protected function setUp(): void {
		parent::setUp();
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		$this->detector = new RouteDetector();
		$this->detector->register();
	}

	/**
	 * Clears the pretend admin screen, filters and Action Scheduler state.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['current_screen'] );
		remove_all_filters( 'wp_doing_cron' );
		remove_all_filters( 'wp_doing_ajax' );
		do_action( 'action_scheduler_after_execute' );
		parent::tearDown();
	}

	// region route

	/**
	 * When no rule matches, route should be code. The test process is neither WP-CLI nor the admin.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_a_plain_request_is_code(): void {
		// Arrange & Act.
		$route = $this->detector->route();

		// Assert.
		$this->assertSame( Route::Code, $route );
	}

	/**
	 * When a request runs inside an Action Scheduler action, route should be scheduled until the action ends or fails.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_an_action_scheduler_run_is_scheduled_until_it_ends(): void {
		// Arrange.
		set_current_screen( 'dashboard' );

		// Act.
		do_action( 'action_scheduler_before_execute', 5 );
		$during = $this->detector->route();
		do_action( 'action_scheduler_after_execute', 5 );
		$after_end = $this->detector->route();
		do_action( 'action_scheduler_before_execute', 6 );
		do_action( 'action_scheduler_failed_execution', 6, new \Exception( 'No.' ), 'x' );
		$after_failure = $this->detector->route();

		// Assert.
		$this->assertSame( Route::Scheduled, $during );
		$this->assertSame( Route::Admin, $after_end );
		$this->assertSame( Route::Admin, $after_failure );
	}

	/**
	 * When WordPress is running its cron, route should be scheduled, even on an admin screen.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_cron_is_scheduled(): void {
		// Arrange.
		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_cron', '__return_true' );

		// Act.
		$route = $this->detector->route();

		// Assert.
		$this->assertSame( Route::Scheduled, $route );
	}

	/**
	 * When an admin screen is open, route should be admin.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_an_admin_screen_is_admin(): void {
		// Arrange.
		set_current_screen( 'dashboard' );

		// Act.
		$route = $this->detector->route();

		// Assert.
		$this->assertSame( Route::Admin, $route );
	}

	/**
	 * When a logged-in person makes an admin-ajax request such as saving variations, route should be admin.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_a_logged_in_ajax_request_is_admin(): void {
		// Arrange.
		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->asManager();

		// Act.
		$route = $this->detector->route();

		// Assert.
		$this->assertSame( Route::Admin, $route );
	}

	/**
	 * When nobody is logged in on an admin-ajax request, route should be code.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_an_anonymous_ajax_request_is_code(): void {
		// Arrange.
		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->asVisitor();

		// Act.
		$route = $this->detector->route();

		// Assert.
		$this->assertSame( Route::Code, $route );
	}

	/**
	 * When the request is a REST request, route should be rest. When it runs under WP-CLI, route should be cli, and an admin screen should win over that.
	 *
	 * Method under test: {@see RouteDetector::route()}
	 */
	public function test_rest_cli_and_an_admin_screen_under_wp_cli(): void {
		// Arrange & Act.
		$rest  = $this->runWp( 'route.php', array( 'rest' ) );
		$cli   = $this->runWp( 'route.php', array( 'cli' ) );
		$admin = $this->runWp( 'route.php', array( 'admin' ) );

		// Assert.
		$this->assertSame( "ready\nroute=rest\n", $rest );
		$this->assertSame( "ready\nroute=cli\n", $cli );
		$this->assertSame( "ready\nroute=admin\n", $admin );
	}

	// endregion route
}

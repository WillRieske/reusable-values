<?php
/**
 * Base class for the integration tests: a real WordPress site, a clean slate, and helpers that
 * run `wp eval-file` scripts as separate processes.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\Schema;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;
use WP_Session_Tokens;

/**
 * Integration tests share one site and one database, so the suite runs serially. Each test
 * starts with the plugin's tables and options emptied and the test posts removed.
 */
abstract class IntegrationTestCase extends TestCase {

	/**
	 * How long a script may run before it is killed, in seconds.
	 */
	private const SCRIPT_SECONDS = 60;

	/**
	 * The option setup.sh sets: the highest post ID the site had before any test ran.
	 */
	private const BASELINE_OPTION = 'rv_test_baseline_post_id';

	/**
	 * The post types the tests create.
	 */
	private const TEST_POST_TYPES = array( 'page', 'post', 'product', 'product_variation', 'shop_coupon', 'wp_block', 'wp_template', 'wp_template_part' );

	/**
	 * The users {@see self::asManager()} created, removed after each test.
	 *
	 * @var list<int>
	 */
	private array $created_users = array();

	/**
	 * Start files {@see self::release()} made, removed after each test.
	 *
	 * @var list<string>
	 */
	private array $start_files = array();

	/**
	 * Empties the plugin's tables and options, removes the posts earlier tests created, and logs out.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;

		foreach ( array( 'reusable_values', 'reusable_values_history', 'reusable_values_items' ) as $table ) {
			$name = $wpdb->prefix . $table;
			if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
				$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $name ) );
			}
		}

		// The plugin's options, and the previews and locks it keeps in transients. tests/browser/scripts/reset.php deletes the same.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ) AND option_name <> 'reusable_values_db_version'",
				$wpdb->options,
				$wpdb->esc_like( 'reusable_values_' ) . '%',
				$wpdb->esc_like( '_transient_reusable_values_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_reusable_values_' ) . '%'
			)
		);

		$this->removeTestPosts();

		wp_cache_flush();
		wp_set_current_user( 0 );
	}

	/**
	 * Removes the posts of the types the tests create, above the ID the site had before any test ran.
	 */
	protected function removeTestPosts(): void {
		global $wpdb;
		$baseline = (int) get_option( self::BASELINE_OPTION, 0 );
		if ( $baseline <= 0 ) {
			$this->fail( self::BASELINE_OPTION . ' is missing, so test posts cannot be cleaned up; run docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/setup.sh.' );
		}
		$types = implode( ',', array_fill( 0, count( self::TEST_POST_TYPES ), '%s' ) );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_type IN ({$types})", array_merge( array( $wpdb->posts, $baseline ), self::TEST_POST_TYPES ) ) );
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}

	/**
	 * Logs out and removes what the test made outside the database cleanup.
	 */
	protected function tearDown(): void {
		wp_set_current_user( 0 );
		if ( array() !== $this->created_users ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $this->created_users as $id ) {
				wp_delete_user( $id );
			}
			$this->created_users = array();
		}
		foreach ( $this->start_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->start_files = array();
		parent::tearDown();
	}

	/**
	 * Runs a script with `wp eval-file` to the end and returns what it printed.
	 *
	 * The output holds every line the script printed, starting with `ready` from `_common.php`.
	 *
	 * @param string                $script The file name inside tests/integration/scripts.
	 * @param list<string>          $args   Arguments the script reads from `$args`.
	 * @param array<string, string> $env    Environment values added to this process's own.
	 * @param string                $memory PHP's memory limit for the process. WordPress takes its own maximum from it, so a script that must live under 256M gives that here.
	 */
	protected function runWp( string $script, array $args = array(), array $env = array(), string $memory = '512M' ): string {
		return $this->finishWp( $this->startWp( $script, $args, $env, $memory ) );
	}

	/**
	 * Starts a script with `wp eval-file` and returns at once.
	 *
	 * Give the result to {@see self::waitForLine()}, {@see self::finishWp()} or both. A script
	 * that waits on a start file goes on when {@see self::release()} creates it; put its path in
	 * `$env` as `START_FILE`.
	 *
	 * @param string                $script The file name inside tests/integration/scripts.
	 * @param list<string>          $args   Arguments the script reads from `$args`.
	 * @param array<string, string> $env    Environment values added to this process's own.
	 * @param string                $memory PHP's memory limit for the process.
	 * @return array{process: resource, pipes: array<int, resource>, state: ScriptState}
	 */
	protected function startWp( string $script, array $args = array(), array $env = array(), string $memory = '512M' ): array {
		$command = array_merge(
			array( 'php', '-d', 'memory_limit=' . $memory, '/usr/local/bin/wp', '--allow-root', '--path=/var/www/html', 'eval-file', '/app/tests/integration/scripts/' . $script ),
			$args
		);

		$process = proc_open(
			$command,
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			array_merge( getenv(), $env )
		);
		if ( ! is_resource( $process ) ) {
			$this->fail( "Could not start {$script}." );
		}
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$state = new ScriptState( $script, microtime( true ) + self::SCRIPT_SECONDS );

		return array(
			'process' => $process,
			'pipes'   => $pipes,
			'state'   => $state,
		);
	}

	/**
	 * Reads a started script's output until it has printed a line that equals `$line`.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 * @param string                                                                    $line   The whole line, without its line break.
	 * @param int                                                                       $seconds How long to wait.
	 */
	protected function waitForLine( array $handle, string $line, int $seconds = 30 ): void {
		$state    = $handle['state'];
		$deadline = min( microtime( true ) + $seconds, $state->deadline );
		while ( true ) {
			$this->pump( $handle );
			if ( $this->hasLine( $state, $line ) ) {
				return;
			}
			if ( ! $this->isRunning( $handle ) ) {
				$this->pump( $handle );
				if ( $this->hasLine( $state, $line ) ) {
					return;
				}
				$this->fail( "{$state->script} ended before it printed '{$line}'. Output: {$state->out} Errors: {$state->err}" );
			}
			if ( microtime( true ) > $deadline ) {
				$this->kill( $handle );
				$this->fail( "{$state->script} did not print '{$line}' in time. Output: {$state->out} Errors: {$state->err}" );
			}
			usleep( 5000 );
		}
	}

	/**
	 * Waits for a started script to end, closes it and returns everything it printed.
	 *
	 * The script is killed, and the test fails, when it runs for more than 60 seconds in all.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	protected function finishWp( array $handle ): string {
		$state = $handle['state'];
		while ( $this->isRunning( $handle ) ) {
			if ( microtime( true ) > $state->deadline ) {
				$this->kill( $handle );
				$this->fail( "{$state->script} ran for more than " . self::SCRIPT_SECONDS . " seconds. Output: {$state->out} Errors: {$state->err}" );
			}
			$this->pump( $handle );
			usleep( 5000 );
		}
		$this->pump( $handle );
		fclose( $handle['pipes'][1] );
		fclose( $handle['pipes'][2] );
		proc_close( $handle['process'] );

		return $state->out;
	}

	/**
	 * Gives what a started script has printed to standard output so far, without waiting.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	protected function outputSoFar( array $handle ): string {
		$this->pump( $handle );

		return $handle['state']->out;
	}

	/**
	 * Gives what a script printed to standard error, for failure messages.
	 *
	 * {@see self::finishWp()} returns only standard output, so a PHP fatal error or an early exit shows up
	 * as a content mismatch; add this text to the assertion message to see the cause.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	protected function errorsOf( array $handle ): string {
		return $handle['state']->err;
	}

	/**
	 * Gives the exit status of a script that {@see self::finishWp()} has waited for, or null when it is not known.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	protected function exitCodeOf( array $handle ): ?int {
		return $handle['state']->exit_code;
	}

	/**
	 * Kills a started script at once, as a crash would, and closes it.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	protected function killWp( array $handle ): void {
		$this->kill( $handle );
	}

	/**
	 * Creates the plugin's tables when a test or an earlier test's cleanup left them missing.
	 */
	protected function installTables(): void {
		global $wpdb;
		( new Schema( new Db( $wpdb ) ) )->install();
	}

	/**
	 * Runs code while the error log goes to a file, and decodes every line this plugin wrote.
	 *
	 * @template T
	 * @param callable(): T             $work   The code.
	 * @param list<array<string,mixed>> $events Filled with the decoded event of each line, in order.
	 * @param-out list<array<string,mixed>> $events
	 * @return T What the code returned.
	 */
	protected function loggedEvents( callable $work, array &$events ): mixed {
		$file     = (string) tempnam( sys_get_temp_dir(), 'rvlog' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back below.
		try {
			$result = $work();
		} finally {
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back.
		}
		$events = array();
		foreach ( explode( "\n", (string) file_get_contents( $file ) ) as $line ) {
			if ( 1 === preg_match( '/reusable_values (\{.*\})$/', $line, $found ) ) {
				$decoded = json_decode( $found[1], true );
				if ( is_array( $decoded ) ) {
					/**
					 * The context keys are strings, because each line is a JSON object.
					 *
					 * @var array<string,mixed> $decoded
					 */
					$events[] = $decoded;
				}
			}
		}
		unlink( $file );

		return $result;
	}

	/**
	 * Lets the scripts that wait on a start file go on, by creating the file.
	 *
	 * @param string $start_file The path the scripts got in the environment variable START_FILE.
	 */
	protected function release( string $start_file ): void {
		$this->start_files[] = $start_file;
		file_put_contents( $start_file, '1' );
	}

	/**
	 * Gives the cookies that log a user in for a real HTTP request.
	 *
	 * A request to `/wp-admin/` needs the `auth` cookie, and user detection needs the `logged_in`
	 * cookie. One of them alone gives a redirect to the login page.
	 *
	 * @param int $user_id The user to log in.
	 * @return array<string, string> Cookie name to value.
	 */
	protected function cookiesFor( int $user_id ): array {
		$expiration = time() + HOUR_IN_SECONDS;
		$token      = WP_Session_Tokens::get_instance( $user_id )->create( $expiration );

		return array(
			(string) constant( 'AUTH_COOKIE' )      => wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token ),
			(string) constant( 'LOGGED_IN_COOKIE' ) => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token ),
		);
	}

	/**
	 * Creates a user with a role, without logging them in. The user is removed after the test.
	 *
	 * @param string $role The role, such as `editor`.
	 * @return int The user's ID.
	 */
	protected function makeUser( string $role = 'administrator' ): int {
		$id = wp_insert_user(
			array(
				'user_login' => $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => $role . '-' . wp_generate_password( 8, false ) . '@example.test',
				'role'       => $role,
			)
		);
		$this->assertIsInt( $id );
		$this->created_users[] = $id;

		return $id;
	}

	/**
	 * Creates an administrator, makes them the current user and returns their ID.
	 *
	 * The user is removed after the test.
	 */
	protected function asManager(): int {
		return $this->asRole( 'administrator' );
	}

	/**
	 * Creates a user with a role and makes them the current user. The user is removed after the test.
	 *
	 * @param string $role The role, such as `editor`.
	 * @return int The user's ID.
	 */
	protected function asRole( string $role ): int {
		$id = $this->makeUser( $role );
		wp_set_current_user( $id );

		return $id;
	}

	/**
	 * Creates a value through the store and checks that it was saved.
	 *
	 * @param string                   $name        The name.
	 * @param Type                     $type        The type.
	 * @param string|array<int,string> $value       What was typed.
	 * @param string                   $label       The label.
	 * @param array<string,int>        $limits      The limits; none means the type's defaults.
	 * @param string                   $description The description.
	 * @param ValueStore|null          $store       The store; none means the plugin's own.
	 * @param Actor|null               $actor       Who creates it; none means the admin page's current user.
	 * @return StoredValue The value as stored.
	 */
	protected function createValue( string $name, Type $type, string|array $value, string $label = 'A label', array $limits = array(), string $description = 'A description.', ?ValueStore $store = null, ?Actor $actor = null ): StoredValue {
		$outcome = ( $store ?? Plugin::store() )->create(
			new Draft( $name, $type, $value, Limits::fromArray( $type, $limits ), $label, $description ),
			$actor ?? Actor::current( Route::Admin )
		);
		$this->assertTrue( $outcome->saved, 'The test value ' . $name . ' could not be created: ' . implode( ', ', array_keys( $outcome->errors ) ) );
		$this->assertNotNull( $outcome->current, 'The test value ' . $name . ' was saved without a current value.' );

		return $outcome->current;
	}

	/**
	 * Makes the current user a visitor who is not logged in.
	 */
	protected function asVisitor(): void {
		wp_set_current_user( 0 );
	}

	/**
	 * Tells whether a started script is still running, and keeps its exit status when it has ended.
	 *
	 * PHP reports a process's exit status only on the first check after it ends, so it is saved here.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	private function isRunning( array $handle ): bool {
		$status = proc_get_status( $handle['process'] );
		if ( ! $status['running'] && null === $handle['state']->exit_code && -1 !== $status['exitcode'] ) {
			$handle['state']->exit_code = $status['exitcode'];
		}

		return $status['running'];
	}

	/**
	 * Tells whether a script's output so far holds a whole line that equals `$line`.
	 *
	 * @param ScriptState $state The script's state.
	 * @param string      $line  The line, without its line break.
	 */
	private function hasLine( ScriptState $state, string $line ): bool {
		return str_contains( "\n" . $state->out, "\n" . $line . "\n" );
	}

	/**
	 * Moves what a started script has written so far into its saved output.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	private function pump( array $handle ): void {
		$handle['state']->out .= (string) stream_get_contents( $handle['pipes'][1] );
		$handle['state']->err .= (string) stream_get_contents( $handle['pipes'][2] );
	}

	/**
	 * Kills a started script and closes it.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, state: ScriptState} $handle From {@see self::startWp()}.
	 */
	private function kill( array $handle ): void {
		proc_terminate( $handle['process'], 9 );
		fclose( $handle['pipes'][1] );
		fclose( $handle['pipes'][2] );
		proc_close( $handle['process'] );
	}
}

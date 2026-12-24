<?php
/**
 * Checks the helpers that every later integration test relies on.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

/**
 * A harness that quietly fails would make later tests prove nothing, so it is tested first.
 */
final class HarnessTest extends IntegrationTestCase {

	// region runWp

	/**
	 * When a script is run with arguments and environment values, runWp should return what it printed.
	 *
	 * Method under test: {@see IntegrationTestCase::runWp()}
	 */
	public function test_run_wp_passes_arguments_and_environment(): void {
		// Arrange & Act.
		$output = $this->runWp( 'harness-echo.php', array( 'one', 'two' ), array( 'HARNESS_VALUE' => 'seven' ) );

		// Assert.
		$this->assertSame( "ready\nargs=one,two\nenv=seven\ndone\n", $output );
	}

	// endregion runWp

	// region startWp, waitForLine, release and finishWp

	/**
	 * When a script waits on a start file, it should stay quiet until release creates the file.
	 *
	 * Method under test: {@see IntegrationTestCase::release()}
	 */
	public function test_a_script_waits_for_the_start_file(): void {
		// Arrange.
		$start_file = sys_get_temp_dir() . '/rv-start-' . wp_generate_password( 10, false );
		$handle     = $this->startWp( 'harness-echo.php', array( 'x' ), array( 'START_FILE' => $start_file ) );

		// Act.
		$this->waitForLine( $handle, 'ready' );
		usleep( 300000 );
		$before = $this->outputSoFar( $handle );
		$this->release( $start_file );
		$output = $this->finishWp( $handle );

		// Assert.
		$this->assertSame( "ready\n", $before, 'The script went on before the start file existed.' );
		$this->assertSame( "ready\nargs=x\nenv=\ndone\n", $output, $this->errorsOf( $handle ) );
		$this->assertFileExists( $start_file );
	}

	/**
	 * When PAUSE_BEFORE_FINISH is set, the process should sleep at the end of the request.
	 *
	 * Method under test: {@see IntegrationTestCase::startWp()}
	 */
	public function test_the_script_pauses_before_it_finishes(): void {
		// Arrange: the script prints its own clock after its work and again after the shutdown pause.
		$env = array( 'HARNESS_TIMING' => '1' );

		// Act.
		$with    = $this->runWp( 'harness-echo.php', array(), $env + array( 'PAUSE_BEFORE_FINISH' => '1.5' ) );
		$without = $this->runWp( 'harness-echo.php', array(), $env );

		// Assert.
		$this->assertGreaterThanOrEqual( 1.5, $this->secondsBetweenMarks( $with ) );
		$this->assertLessThan( 1.5, $this->secondsBetweenMarks( $without ) );
	}

	/**
	 * When a script fails, finishWp should still return its output, and the errors and exit status should be readable.
	 *
	 * Method under test: {@see IntegrationTestCase::errorsOf()}
	 */
	public function test_a_failing_script_shows_its_errors_and_exit_status(): void {
		// Arrange.
		$handle = $this->startWp( 'harness-fail.php' );

		// Act.
		$output = $this->finishWp( $handle );

		// Assert.
		$this->assertSame( "ready\n", $output );
		$this->assertStringContainsString( 'boom', $this->errorsOf( $handle ) );
		$this->assertSame( 4, $this->exitCodeOf( $handle ) );
	}

	// endregion startWp, waitForLine, release and finishWp

	// region cookiesFor and asManager

	/**
	 * When a request carries the cookies of an administrator, the admin screen should open; without them, it should redirect.
	 *
	 * Method under test: {@see IntegrationTestCase::cookiesFor()}
	 */
	public function test_cookies_log_a_user_in_for_a_real_request(): void {
		// Arrange.
		$manager = $this->asManager();
		$cookies = array();
		foreach ( $this->cookiesFor( $manager ) as $name => $value ) {
			$cookies[] = new \WP_Http_Cookie(
				array(
					'name'  => $name,
					'value' => $value,
				)
			);
		}
		$url = 'http://wordpress/wp-admin/';

		// Act.
		$with    = wp_remote_get(
			$url,
			array(
				'cookies'     => $cookies,
				'redirection' => 0,
				'timeout'     => 30,
			)
		);
		$without = wp_remote_get(
			$url,
			array(
				'redirection' => 0,
				'timeout'     => 30,
			)
		);

		// Assert.
		$this->assertSame( 200, wp_remote_retrieve_response_code( $with ), is_wp_error( $with ) ? $with->get_error_message() : '' );
		$this->assertSame( 302, wp_remote_retrieve_response_code( $without ) );
	}

	/**
	 * When asManager and asVisitor are called in turn, the current user should follow.
	 *
	 * Method under test: {@see IntegrationTestCase::asManager()}
	 */
	public function test_as_manager_and_as_visitor_switch_the_current_user(): void {
		// Arrange & Act.
		$id = $this->asManager();

		// Assert.
		$this->assertSame( $id, get_current_user_id() );
		$this->asVisitor();
		$this->assertSame( 0, get_current_user_id() );
	}

	// endregion cookiesFor and asManager

	/**
	 * Gives the time between the `work` and `end` lines of harness-echo.php's timing output.
	 *
	 * @param string $output What the script printed with HARNESS_TIMING set.
	 */
	private function secondsBetweenMarks( string $output ): float {
		$this->assertSame( 1, preg_match( '/^work=([\d.]+)$/m', $output, $work ), $output );
		$this->assertSame( 1, preg_match( '/^end=([\d.]+)$/m', $output, $end ), $output );

		return (float) ( $end[1] ?? 0 ) - (float) ( $work[1] ?? 0 );
	}
}

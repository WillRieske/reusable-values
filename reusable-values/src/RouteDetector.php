<?php
/**
 * Works out how the current request reached the plugin.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Route;

/**
 * Finds the route of a request when it is asked, never earlier.
 */
final class RouteDetector {

	/**
	 * Whether Action Scheduler is running an action in this request.
	 *
	 * @var bool
	 */
	private bool $inScheduledAction = false;

	/**
	 * Listens for the start and end of Action Scheduler's actions.
	 *
	 * The hook names belong to Action Scheduler, a library other plugins also ship, so they don't count as WooCommerce.
	 */
	public function register(): void {
		add_action( 'action_scheduler_before_execute', array( $this, 'actionStarted' ) );
		add_action( 'action_scheduler_after_execute', array( $this, 'actionEnded' ) );
		add_action( 'action_scheduler_failed_execution', array( $this, 'actionEnded' ) );
	}

	/**
	 * Notes that a scheduled action started.
	 */
	public function actionStarted(): void {
		$this->inScheduledAction = true;
	}

	/**
	 * Notes that a scheduled action ended or failed.
	 */
	public function actionEnded(): void {
		$this->inScheduledAction = false;
	}

	/**
	 * Gives the first route that matches: scheduled, REST, admin, command line, or code.
	 *
	 * An admin-ajax request counts as the admin only when someone is logged in.
	 */
	public function route(): Route {
		if ( $this->inScheduledAction || wp_doing_cron() ) {
			return Route::Scheduled;
		}
		// The WordPress stubs define the constant as true; a real request defines it only for REST.
		if ( defined( 'REST_REQUEST' ) && constant( 'REST_REQUEST' ) ) { // @phpstan-ignore booleanAnd.rightAlwaysTrue
			return Route::Rest;
		}
		if ( is_admin() && ( ! wp_doing_ajax() || get_current_user_id() > 0 ) ) {
			return Route::Admin;
		}
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) {
			return Route::Cli;
		}
		return Route::Code;
	}
}

<?php
/**
 * Helpers for the tests that register values the way a plugin's code does.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Registry;

use ReusableValues\Registry\Registry;

/**
 * Registers inside the `reusable_values_init` action, the only place registering is allowed.
 */
trait RegistersValues {

	/**
	 * The names of the functions `_doing_it_wrong()` was called for.
	 *
	 * @var list<string>
	 */
	private array $wrong = array();

	/**
	 * Listens for developer warnings and keeps them from raising PHP notices.
	 */
	protected function listenForWarnings(): void {
		$this->wrong = array();
		add_action( 'doing_it_wrong_run', array( $this, 'noteWarning' ) );
		add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
	}

	/**
	 * Stops listening and drops every callback on the init action.
	 */
	protected function stopListening(): void {
		remove_action( 'doing_it_wrong_run', array( $this, 'noteWarning' ) );
		remove_filter( 'doing_it_wrong_trigger_error', '__return_false' );
		remove_all_actions( 'reusable_values_init' );
	}

	/**
	 * Notes one developer warning.
	 *
	 * @param string $function_name The function the warning is about.
	 */
	public function noteWarning( string $function_name ): void {
		$this->wrong[] = $function_name;
	}

	/**
	 * Registers one value inside the init action and gives the result.
	 *
	 * @param Registry             $registry The registry.
	 * @param string               $name     The name.
	 * @param array<string, mixed> $args     The settings.
	 */
	protected function registerInInit( Registry $registry, string $name, array $args ): bool {
		$result   = false;
		$callback = static function () use ( $registry, $name, $args, &$result ): void {
			$result = $registry->register( $name, $args );
		};
		add_action( 'reusable_values_init', $callback );
		$registry->open();
		remove_action( 'reusable_values_init', $callback );

		return $result;
	}

	/**
	 * Gives settings that register, with changes on top.
	 *
	 * @param array<string, mixed> $changes What to replace or add.
	 * @return array<string, mixed>
	 */
	protected function settings( array $changes = array() ): array {
		return array_merge(
			array(
				'type'        => 'whole-number',
				'default'     => 10,
				'min'         => 0,
				'max'         => 100,
				'label'       => 'Processing days',
				'description' => 'How long an order takes.',
			),
			$changes
		);
	}
}

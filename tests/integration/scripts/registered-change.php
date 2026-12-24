<?php
/**
 * Registers a value, saves it as 10, changes it to 20, and lets a listener on `reusable_values_changed`
 * print what `reusable_values_get()` returns when the announcement is made at the end of the request.
 *
 * It prints `seen` and the value, or `seen null`.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

add_action(
	'reusable_values_init',
	static function (): void {
		reusable_values_register(
			'prep-hours',
			array(
				'type'        => 'whole-number',
				'default'     => 10,
				'label'       => 'Prep hours',
				'description' => 'How long the work takes.',
			)
		);
	}
);
\ReusableValues\Plugin::registry()->open();

$reusable_values_store    = \ReusableValues\Plugin::store();
$reusable_values_actor    = new \ReusableValues\Store\Actor( 1, 'Script', \ReusableValues\Core\Route::Cli );
$reusable_values_register = \ReusableValues\Plugin::registry()->get( 'prep-hours' );
if ( null !== $reusable_values_register ) {
	$reusable_values_created = $reusable_values_store->register( $reusable_values_register, $reusable_values_actor );
}
if ( isset( $reusable_values_created ) && null !== $reusable_values_register && null !== $reusable_values_created->current ) {
	$reusable_values_store->update(
		new \ReusableValues\Store\Draft( 'prep-hours', \ReusableValues\Core\Type::WholeNumber, '20', $reusable_values_register->limits, 'Prep hours', 'How long the work takes.' ),
		$reusable_values_created->current->version,
		$reusable_values_actor
	);
}

add_action(
	'reusable_values_changed',
	static function (): void {
		fwrite( STDOUT, 'seen ' . wp_json_encode( reusable_values_get( 'prep-hours' ) ) . "\n" );
	}
);

<?php
/**
 * Checks that the test site really runs the plugin.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use ReflectionClass;
use ReusableValues\Plugin;

/**
 * The plugin needs no WooCommerce, so this test has no group.
 */
final class PluginLoadsTest extends IntegrationTestCase {

	/**
	 * When the test site is set up, the plugin should be active and its main class loadable.
	 *
	 * Method under test: {@see Plugin::boot()}
	 */
	public function test_the_plugin_is_active_and_loaded(): void {
		// Arrange.
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		// Act.
		$active = is_plugin_active( 'reusable-values/reusable-values.php' );

		// Assert.
		$this->assertTrue( $active, 'reusable-values is not active; run docker/setup.sh.' );
		$this->assertTrue( ( new ReflectionClass( Plugin::class ) )->hasMethod( 'boot' ) );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', (string) constant( 'REUSABLE_VALUES_VERSION' ) );
		$this->assertSame( WP_PLUGIN_DIR . '/reusable-values/reusable-values.php', constant( 'REUSABLE_VALUES_FILE' ) );
	}
}

<?php
/**
 * Checks that the test site really runs the plugin.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReusableValues\Plugin;

/**
 * The plugin needs no WooCommerce, so the tests here are not in the `woocommerce` group.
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
		$this->assertTrue( $active, 'reusable-values is not active; run docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/setup.sh.' );
		$this->assertTrue( ( new ReflectionClass( Plugin::class ) )->hasMethod( 'boot' ) );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', (string) constant( 'REUSABLE_VALUES_VERSION' ) );
		$this->assertSame( WP_PLUGIN_DIR . '/reusable-values/reusable-values.php', constant( 'REUSABLE_VALUES_FILE' ) );
	}

	/**
	 * When WooCommerce is not active, the price and discount shortcodes should still exist, show nothing to visitors, warn managers, and leave no catch-up check.
	 *
	 * It runs only with WooCommerce off: phpunit.integration.xml.dist leaves its group out of the ordinary run.
	 *
	 * Method under test: {@see Plugin::boot()}
	 */
	#[Group( 'without-woocommerce' )]
	public function test_the_woocommerce_shortcodes_are_safe_without_woocommerce(): void {
		// Arrange.
		$this->assertFalse( class_exists( 'WooCommerce' ), 'WooCommerce is active; run this through docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/run-without-woocommerce.sh.' );

		// Act.
		$visitor = array( do_shortcode( '[reusable_product_price id="1"]' ), do_shortcode( '[reusable_coupon_discount id="1"]' ) );
		$this->asManager();
		$manager = array( do_shortcode( '[reusable_product_price id="1"]' ), do_shortcode( '[reusable_coupon_discount id="1"]' ) );

		// Assert.
		$this->assertTrue( shortcode_exists( 'reusable_product_price' ) );
		$this->assertTrue( shortcode_exists( 'reusable_coupon_discount' ) );
		$this->assertSame( array( '', '' ), $visitor );
		foreach ( $manager as $html ) {
			$this->assertStringContainsString( 'class="reusable-values-warning"', $html );
		}
		$this->assertNull( Plugin::catchUp() );
	}
}

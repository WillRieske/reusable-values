<?php
/**
 * Tests for the notices as the plugin wires them: the real callables, on the real admin hook.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Access;
use ReusableValues\Core\Type;
use ReusableValues\WooCommerce\CatchUp;

/**
 * Fires `admin_notices` and reads what the plugin printed.
 */
final class NoticesWiringTest extends AdminTestCase {

	/**
	 * When the check of the store has not finished and the person has both permissions, the notice should ask them to open the page.
	 *
	 * Method under test: {@see \ReusableValues\Admin\Notices::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_the_check_notice_shows_until_the_check_finishes(): void {
		// Arrange.
		$this->asManager();
		set_current_screen( 'dashboard' );
		delete_option( CatchUp::FINISHED_OPTION );

		// Act.
		$waiting = $this->notices();
		update_option( CatchUp::FINISHED_OPTION, time(), false );
		$done = $this->notices();
		delete_option( CatchUp::FINISHED_OPTION );

		// Assert.
		$this->assertStringContainsString( 'Open Reusable Values', $waiting );
		$this->assertStringNotContainsString( 'Open Reusable Values', $done );
	}

	/**
	 * When a manager lacks the store's own permission, the notice should not ask them to run the check.
	 *
	 * Method under test: {@see \ReusableValues\Admin\Notices::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_manager_without_the_store_permission_never_sees_the_check_notice(): void {
		// Arrange.
		$this->asRole( 'editor' );
		wp_get_current_user()->add_cap( Access::MANAGE );
		delete_option( CatchUp::FINISHED_OPTION );
		$this->assertTrue( Access::canManage() );
		$this->assertFalse( current_user_can( 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- The store's own permission.

		// Act.
		$html = $this->notices();

		// Assert.
		$this->assertStringNotContainsString( 'Open Reusable Values', $html );
	}

	/**
	 * When a stored value is damaged, the real notice should name it and say why.
	 *
	 * Method under test: {@see \ReusableValues\Admin\Notices::render()}
	 */
	public function test_a_damaged_value_is_named_by_the_real_notice(): void {
		// Arrange.
		global $wpdb;
		$this->asManager();
		$this->createValue( 'amount', Type::WholeNumber, '5', 'Amount' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => 'five' ), array( 'name' => 'amount' ) );
		\ReusableValues\Plugin::store()->forget();

		// Act.
		$html = $this->notices();

		// Assert.
		$this->assertStringContainsString( 'amount', $html );
		$this->assertStringContainsString( 'damaged', $html );
	}

	/**
	 * Fires the admin notices and gives what they printed.
	 */
	private function notices(): string {
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action.
		return (string) ob_get_clean();
	}
}

<?php
/**
 * Puts the test site back to a clean slate for the browser tests.
 *
 * It repeats what `IntegrationTestCase::setUp()` does: it deletes the posts of the types the tests create, empties the
 * plugin's three tables, and deletes the plugin's options except the database version. The tables and options are
 * emptied last, when the request ends, because deleting products and coupons makes the plugin write history at that
 * point. It also turns the avatars off, so that no page asks another server for a picture.
 *
 * Run it with `wp eval-file`, which rejects a strict_types declaration, so the file has none.
 *
 * @package ReusableValues
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

global $wpdb;

if ( '1' !== getenv( 'RV_TEST_SITE' ) ) {
	fwrite( STDERR, "This is not the test site, and this script empties the site it runs on. Add --env-file docker/test.env after docker compose.\n" );
	exit( 1 );
}

$reusable_values_baseline = (int) get_option( 'rv_test_baseline_post_id', 0 );
if ( $reusable_values_baseline <= 0 ) {
	fwrite( STDERR, "rv_test_baseline_post_id is missing; run docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/setup.sh.\n" );
	exit( 1 );
}
$reusable_values_types = array( 'page', 'post', 'product', 'product_variation', 'shop_coupon', 'wp_block', 'wp_template', 'wp_template_part' );
$reusable_values_marks = implode( ',', array_fill( 0, count( $reusable_values_types ), '%s' ) );
$reusable_values_ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_type IN ({$reusable_values_marks})", array_merge( array( $wpdb->posts, $reusable_values_baseline ), $reusable_values_types ) ) );
foreach ( $reusable_values_ids as $reusable_values_id ) {
	wp_delete_post( (int) $reusable_values_id, true );
}

update_option( 'show_avatars', 0 );

// The plugin notes each deleted product and coupon and writes the history when the request ends (the `shutdown` action,
// priority 5). The tables and options are emptied after that, or the deletions above would be the first thing in the history.
add_action(
	'shutdown',
	static function () use ( $wpdb, $reusable_values_ids ): void {
		foreach ( array( 'reusable_values', 'reusable_values_history', 'reusable_values_items' ) as $reusable_values_table ) {
			$reusable_values_name = $wpdb->prefix . $reusable_values_table;
			if ( $reusable_values_name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $reusable_values_name ) ) ) ) {
				$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $reusable_values_name ) );
			}
		}

		// The options of the plugin, and the previews and locks it keeps in transients.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ) AND option_name <> 'reusable_values_db_version'",
				$wpdb->options,
				$wpdb->esc_like( 'reusable_values_' ) . '%',
				$wpdb->esc_like( '_transient_reusable_values_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_reusable_values_' ) . '%'
			)
		);
		wp_cache_flush();

		echo 'RESET ' . count( $reusable_values_ids ) . " posts removed\n";
	},
	100
);

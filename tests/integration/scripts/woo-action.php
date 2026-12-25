<?php
/**
 * Performs one WooCommerce action in its own process, as a given user and on a given route.
 *
 * The recorder writes when a request ends, so each action needs a request of its own.
 *
 * Arguments: the action, the route (`none`, `rest`, `admin` or `scheduled`), the user's ID (0 for nobody),
 * then the action's own arguments. Each action prints what it made as `key=value` lines.
 *
 * Actions: `product-code <id> <price>`, `product-edit-post <id> <price>`, `product-rest <id> <price>`,
 * `product-edit-sale <id>` (sets sale price 8 in a window), `variation-code <id> <price>`,
 * `coupon-code <id> <amount>`, `coupon-edit-post <id> <amount>`, `coupon-touch-expiry <id>`,
 * `trash <id>`, `untrash <id>`, `delete <id>`, `publish-scheduled <id>`, `sale-starts`, `create-product <price>`,
 * `create-from-auto-draft <price>`, `open-add-new`, `placeholder <id>`, `stock <id>`, `page <id>`,
 * `transaction-rollback <id> <price>`, `meta-edit <id> <price>`, `many <price> <id>...`, `to-variable <id>`,
 * `catch-up` (runs the catch-up check from the start to the end and prints `recorded` and `failed`).
 *
 * Environment: LOG_FILE (where the plugin's log lines go), BREAK=history_insert (makes inserts into the
 * history fail), BREAK=missing_table (drops the history table first), BREAK=slow_history (makes each insert
 * into the history take 100 ms once the request is ending), BREAK=throw_in_begin (makes the note that a save began
 * throw), BREAK=throw_first_record (makes the first insert at the end of the request throw), BREAK=throw_after_save
 * (makes the read of the saved post throw while the recorder's after-save hook runs), BREAK=open_transaction (opens a
 * transaction as the request ends), plus START_FILE and PAUSE_BEFORE_FINISH from
 * `_common.php`. At the end it prints `acted_after`, `lock_wait`, `announced`, `ended_after` (when the request's
 * own work ended) and `finish_took` (how long the recorder took) lines.
 *
 * @package ReusableValues
 */

// No strict_types declaration: WP-CLI runs this file through eval(), where it is not allowed.

require __DIR__ . '/_common.php';

// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- WP-CLI's eval-file command provides $args.
/** @var list<string> $args */

// phpcs:disable WordPress.PHP.IniSet.Risky, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

if ( is_string( getenv( 'LOG_FILE' ) ) && '' !== getenv( 'LOG_FILE' ) ) {
	ini_set( 'error_log', (string) getenv( 'LOG_FILE' ) );
}

global $wpdb;

if ( 'history_insert' === getenv( 'BREAK' ) ) {
	add_filter(
		'query',
		static function ( $query ) use ( $wpdb ) {
			if ( 0 === strpos( ltrim( (string) $query ), 'INSERT INTO `' . $wpdb->prefix . 'reusable_values_history`' ) ) {
				return 'INSERT INTO `no_such_table_for_the_test` (a) VALUES (1)';
			}
			return $query;
		}
	);
}

if ( 'slow_history' === getenv( 'BREAK' ) ) {
	// Only at the end of the request, so the work the recorder does there takes long while no lock is held by anyone.
	add_filter(
		'query',
		static function ( $query ) use ( $wpdb ) {
			if ( did_action( 'shutdown' ) > 0 && 0 === strpos( ltrim( (string) $query ), 'INSERT INTO `' . $wpdb->prefix . 'reusable_values_history`' ) ) {
				usleep( 100000 );
			}
			return $query;
		}
	);
}

if ( 'throw_in_begin' === getenv( 'BREAK' ) ) {
	// The note that a save began is the first write to the items table, and runs inside the item's lock.
	add_filter(
		'query',
		static function ( $query ) use ( $wpdb ) {
			if ( 0 === strpos( ltrim( (string) $query ), 'UPDATE `' . $wpdb->prefix . 'reusable_values_items`' ) ) {
				throw new RuntimeException( 'Broken for the test.' );
			}
			return $query;
		}
	);
}

if ( 'throw_first_record' === getenv( 'BREAK' ) ) {
	// The first insert into the history once the request is ending fails with an error that is not the database's. Later inserts work.
	$reusable_values_thrown = false;
	add_filter(
		'query',
		static function ( $query ) use ( $wpdb, &$reusable_values_thrown ) {
			if ( ! $reusable_values_thrown && did_action( 'shutdown' ) > 0 && 0 === strpos( ltrim( (string) $query ), 'INSERT INTO `' . $wpdb->prefix . 'reusable_values_history`' ) ) {
				$reusable_values_thrown = true;
				throw new RuntimeException( 'Broken for the test.' );
			}
			return $query;
		}
	);
}

if ( 'throw_after_save' === getenv( 'BREAK' ) ) {
	// Between a save and the recorder's after-save hook, the post leaves the cache and reading it fails, as a broken filter would.
	// The thrower matches the saved post's ID as well as the table. If WordPress changes the wording of that query, nothing
	// throws, no line is logged, and the test that uses this fails loudly instead of passing without covering the hook.
	foreach ( array( 'woocommerce_after_product_object_save', 'woocommerce_after_data_object_save' ) as $reusable_values_hook ) {
		add_action(
			$reusable_values_hook,
			static function ( $saved ) use ( $wpdb, $reusable_values_hook ): void {
				$id = $saved->get_id();
				clean_post_cache( $id );
				$thrower = static function ( $query ) use ( $wpdb, $id ) {
					if ( false !== strpos( (string) $query, 'FROM ' . $wpdb->posts . ' WHERE ID = ' . $id . ' ' ) ) {
						throw new RuntimeException( 'Broken for the test.' );
					}
					return $query;
				};
				add_filter( 'query', $thrower );
				add_action(
					$reusable_values_hook,
					static function () use ( $thrower ): void {
						remove_filter( 'query', $thrower );
					},
					99
				);
			},
			1
		);
	}
}

if ( 'open_transaction' === getenv( 'BREAK' ) ) {
	// Code that opens a transaction and never ends it, as the request ends.
	add_action(
		'shutdown',
		static function () use ( $wpdb ): void {
			$wpdb->query( 'START TRANSACTION' );
		},
		1
	);
}

if ( 'missing_table' === getenv( 'BREAK' ) ) {
	$wpdb->query( "DROP TABLE `{$wpdb->prefix}reusable_values_history`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

// What the plugin announced, printed after it announced it.
add_action(
	'reusable_values_changed',
	static function ( $changes ): void {
		fwrite( STDOUT, 'announced=' . wp_json_encode( $changes ) . "\n" );
	}
);
add_action(
	'shutdown',
	static function () use ( $wpdb ): void {
		fwrite( STDOUT, 'lock_wait=' . $wpdb->get_var( 'SELECT @@SESSION.innodb_lock_wait_timeout' ) . "\n" );
	},
	30
);

list( $reusable_values_action, $reusable_values_route, $reusable_values_user ) = array_slice( $args, 0, 3 );
$reusable_values_rest = array_slice( $args, 3 );

wp_set_current_user( (int) $reusable_values_user );
if ( 'rest' === $reusable_values_route ) {
	define( 'REST_REQUEST', true );
}
if ( 'admin' === $reusable_values_route ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	set_current_screen( 'product' ); // The edit screen of one product; WooCommerce redirects the products list when the store has no product.
	if ( class_exists( 'WooCommerce' ) ) {
		include_once (string) constant( 'WC_ABSPATH' ) . 'includes/admin/class-wc-admin-meta-boxes.php';
	}
}
if ( 'scheduled' === $reusable_values_route ) {
	do_action( 'action_scheduler_before_execute', 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own hook.
}
require_once ABSPATH . 'wp-admin/includes/post.php';

/**
 * Submits the product edit screen's form for one product, as WordPress does.
 *
 * @param array<string,mixed> $fields The form's fields.
 */
function reusable_values_submit_form( array $fields ): void {
	$_POST                           = $fields;
	$_POST['woocommerce_meta_nonce'] = wp_create_nonce( 'woocommerce_save_data' );
	$_REQUEST                        = $_POST;
	edit_post( $_POST );
}

/**
 * Loads a product, or stops the script when there is none.
 *
 * @param int $id The product's ID.
 */
function reusable_values_product( int $id ): WC_Product {
	$product = wc_get_product( $id );
	if ( ! $product instanceof WC_Product ) {
		fwrite( STDERR, "No product {$id}.\n" );
		exit( 4 );
	}
	return $product;
}

$reusable_values_started = microtime( true );
$reusable_values_first   = (int) ( $reusable_values_rest[0] ?? 0 );

switch ( $reusable_values_action ) {
	case 'product-code':
		$reusable_values_product = reusable_values_product( $reusable_values_first );
		$reusable_values_product->set_regular_price( $reusable_values_rest[1] );
		$reusable_values_product->save();
		break;

	case 'product-edit-post':
		reusable_values_submit_form(
			array(
				'post_ID'        => $reusable_values_first,
				'post_type'      => 'product',
				'post_title'     => get_the_title( $reusable_values_first ),
				'post_status'    => 'publish',
				'product-type'   => 'simple',
				'_regular_price' => $reusable_values_rest[1],
				'_sale_price'    => '',
			)
		);
		break;

	case 'product-rest':
		$reusable_values_request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $reusable_values_first );
		$reusable_values_request->set_body_params( array( 'regular_price' => $reusable_values_rest[1] ) );
		$reusable_values_response = rest_do_request( $reusable_values_request );
		fwrite( STDOUT, 'rest_status=' . $reusable_values_response->get_status() . "\n" );
		break;

	case 'product-edit-sale':
		reusable_values_submit_form(
			array(
				'post_ID'                => $reusable_values_first,
				'post_type'              => 'product',
				'post_title'             => get_the_title( $reusable_values_first ),
				'post_status'            => 'publish',
				'product-type'           => 'simple',
				'_regular_price'         => '10',
				'_sale_price'            => '8',
				'_sale_price_dates_from' => '2030-01-01',
				'_sale_price_dates_to'   => '2030-02-01',
			)
		);
		break;

	case 'variation-code':
		$reusable_values_product = reusable_values_product( $reusable_values_first );
		$reusable_values_product->set_regular_price( $reusable_values_rest[1] );
		$reusable_values_product->save();
		break;

	case 'coupon-code':
		$reusable_values_coupon = new WC_Coupon( $reusable_values_first );
		$reusable_values_coupon->set_amount( $reusable_values_rest[1] );
		$reusable_values_coupon->save();
		break;

	case 'coupon-edit-post':
		reusable_values_submit_form(
			array(
				'post_ID'       => $reusable_values_first,
				'post_type'     => 'shop_coupon',
				'post_title'    => get_the_title( $reusable_values_first ),
				'post_status'   => 'publish',
				'discount_type' => 'fixed_cart',
				'coupon_amount' => $reusable_values_rest[1],
				'expiry_date'   => '',
			)
		);
		break;

	case 'coupon-touch-expiry':
		// Sets the expiry to what it already is, as a new object, so that WooCommerce saves it again.
		$reusable_values_coupon  = new WC_Coupon( $reusable_values_first );
		$reusable_values_expires = $reusable_values_coupon->get_date_expires( 'edit' );
		$reusable_values_coupon->set_date_expires( null === $reusable_values_expires ? null : $reusable_values_expires->getTimestamp() );
		$reusable_values_coupon->save();
		break;

	case 'trash':
		wp_trash_post( $reusable_values_first );
		break;

	case 'untrash':
		wp_untrash_post( $reusable_values_first );
		break;

	case 'delete':
		wp_delete_post( $reusable_values_first, true );
		break;

	case 'publish-scheduled':
		wp_publish_post( $reusable_values_first );
		break;

	case 'sale-starts':
		wc_scheduled_sales();
		break;

	case 'create-product':
		$reusable_values_product = new WC_Product_Simple();
		$reusable_values_product->set_name( 'Created by a test' );
		$reusable_values_product->set_regular_price( $reusable_values_rest[0] );
		$reusable_values_product->save();
		fwrite( STDOUT, 'id=' . $reusable_values_product->get_id() . "\n" );
		break;

	case 'open-add-new':
		$reusable_values_post = get_default_post_to_edit( 'product', true );
		fwrite( STDOUT, 'id=' . $reusable_values_post->ID . "\n" );
		break;

	case 'create-from-auto-draft':
		$reusable_values_post = get_default_post_to_edit( 'product', true );
		fwrite( STDOUT, 'id=' . $reusable_values_post->ID . "\n" );
		reusable_values_submit_form(
			array(
				'post_ID'        => $reusable_values_post->ID,
				'post_type'      => 'product',
				'post_title'     => 'Made on the edit screen',
				'post_status'    => 'publish',
				'product-type'   => 'simple',
				'_regular_price' => $reusable_values_rest[0],
			)
		);
		break;

	case 'placeholder':
		$reusable_values_product = reusable_values_product( $reusable_values_first );
		$reusable_values_product->set_regular_price( '999999999999999' );
		$reusable_values_product->save();
		$reusable_values_product->set_regular_price( '30' );
		$reusable_values_product->save();
		break;

	case 'stock':
		$reusable_values_product = reusable_values_product( $reusable_values_first );
		$reusable_values_product->set_manage_stock( true );
		$reusable_values_product->set_stock_quantity( 7 );
		$reusable_values_product->save();
		break;

	case 'page':
		wp_update_post(
			array(
				'ID'         => $reusable_values_first,
				'post_title' => 'A page changed by a test',
			)
		);
		break;

	case 'transaction-rollback':
		wc_transaction_query( 'start' );
		$reusable_values_product = reusable_values_product( $reusable_values_first );
		$reusable_values_product->set_regular_price( $reusable_values_rest[1] );
		$reusable_values_product->save();
		wc_transaction_query( 'rollback' );
		break;

	case 'meta-edit':
		update_post_meta( $reusable_values_first, '_regular_price', $reusable_values_rest[1] );
		break;

	case 'many':
		foreach ( array_slice( $reusable_values_rest, 1 ) as $reusable_values_id ) {
			$reusable_values_product = reusable_values_product( (int) $reusable_values_id );
			$reusable_values_product->set_regular_price( $reusable_values_rest[0] );
			$reusable_values_product->save();
		}
		break;

	case 'catch-up':
		$reusable_values_catch_up = \ReusableValues\Plugin::catchUp();
		if ( null === $reusable_values_catch_up ) {
			fwrite( STDERR, "No catch-up check.\n" );
			exit( 4 );
		}
		$reusable_values_cursor   = '';
		$reusable_values_recorded = 0;
		$reusable_values_failed   = 0;
		do {
			$reusable_values_step      = $reusable_values_catch_up->batch( $reusable_values_cursor );
			$reusable_values_cursor    = $reusable_values_step->next;
			$reusable_values_recorded += $reusable_values_step->recorded;
			$reusable_values_failed   += $reusable_values_step->failed ? 1 : 0;
		} while ( '' !== $reusable_values_cursor && ! $reusable_values_step->failed );
		fwrite( STDOUT, 'recorded=' . $reusable_values_recorded . "\n" );
		fwrite( STDOUT, 'failed=' . $reusable_values_failed . "\n" );
		break;

	case 'to-variable':
		reusable_values_submit_form(
			array(
				'post_ID'      => $reusable_values_first,
				'post_type'    => 'product',
				'post_title'   => get_the_title( $reusable_values_first ),
				'post_status'  => 'publish',
				'product-type' => 'variable',
			)
		);
		break;
}

fwrite( STDOUT, 'acted_after=' . round( microtime( true ) - $reusable_values_started, 2 ) . "\n" );

// Marks the end of the request's own work, and how long the recorder took at the end.
add_action(
	'shutdown',
	static function () use ( $reusable_values_started ): void {
		fwrite( STDOUT, 'ended_after=' . round( microtime( true ) - $reusable_values_started, 2 ) . "\n" );
	},
	29
);
$reusable_values_before_finish = microtime( true );
add_action(
	'shutdown',
	static function () use ( &$reusable_values_before_finish ): void {
		$reusable_values_before_finish = microtime( true );
	},
	4
);
add_action(
	'shutdown',
	static function () use ( &$reusable_values_before_finish ): void {
		fwrite( STDOUT, 'finish_took=' . round( microtime( true ) - $reusable_values_before_finish, 2 ) . "\n" );
	},
	6
);

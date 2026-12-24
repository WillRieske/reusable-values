<?php
/**
 * Base class for the tests that open the plugin's admin page inside the test process.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\ValuesTab;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Draft;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Sets the admin screen up like a real request: the admin functions loaded, the current screen set, and `wp_die()` and redirects turned into exceptions.
 */
abstract class AdminTestCase extends IntegrationTestCase {

	/**
	 * Users made by {@see self::asRole()}, removed after each test.
	 *
	 * @var list<int>
	 */
	private array $role_users = array();

	/**
	 * Loads the admin functions, sets the screen, and turns dying and redirecting into exceptions.
	 */
	protected function setUp(): void {
		parent::setUp();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'toplevel_page_reusable-values' );
		add_filter( 'wp_die_handler', array( $this, 'dieHandler' ) );
		add_filter( 'wp_redirect', array( $this, 'redirectFilter' ) );
		$this->installTables();
		Plugin::registry()->clear();
		Plugin::store()->forget();
	}

	/**
	 * Empties the request variables and removes the filters and the users.
	 */
	protected function tearDown(): void {
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		remove_filter( 'wp_die_handler', array( $this, 'dieHandler' ) );
		remove_filter( 'wp_redirect', array( $this, 'redirectFilter' ) );
		Plugin::registry()->clear();
		Plugin::store()->forget();
		if ( array() !== $this->role_users ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $this->role_users as $id ) {
				wp_delete_user( $id );
			}
			$this->role_users = array();
		}
		parent::tearDown();
	}

	/**
	 * Gives the function WordPress calls instead of printing a death screen.
	 *
	 * @return callable(string|\WP_Error, string, array<string,mixed>): never
	 */
	public function dieHandler(): callable {
		return static function ( $message ): never {
			throw new DieException( is_string( $message ) ? $message : 'died' );
		};
	}

	/**
	 * Throws instead of redirecting.
	 *
	 * @param string $location The address.
	 * @throws RedirectException Always.
	 */
	public function redirectFilter( string $location ): string {
		throw new RedirectException( $location );
	}

	/**
	 * Handles a request to the page and gives the HTML it prints.
	 *
	 * The request variables are set the way WordPress sets them, with slashes added, and `$_REQUEST` is the merge that `check_admin_referer()` reads.
	 *
	 * @param array<string,string> $get  The query string. The `page` is added.
	 * @param array<string,string> $post The posted fields. A request with none is a GET.
	 * @return string The HTML.
	 * @throws DieException      When the request is stopped.
	 * @throws RedirectException When the request redirects.
	 */
	protected function open( array $get, array $post = array() ): string {
		$_GET                      = wp_slash( array_merge( array( 'page' => 'reusable-values' ), $get ) );
		$_POST                     = wp_slash( $post );
		$_REQUEST                  = array_merge( $_GET, $_POST );
		$_SERVER['REQUEST_METHOD'] = array() === $post ? 'GET' : 'POST';

		$page = Plugin::page();
		$page->handle();
		ob_start();
		try {
			$page->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Gives the fields of a posted form, with the one-time token.
	 *
	 * @param string               $action The action, such as `add`.
	 * @param array<string,string> $fields The other fields.
	 * @return array<string,string>
	 */
	protected function form( string $action, array $fields ): array {
		return array_merge(
			array(
				'rv_action'                      => $action,
				ValuesTab::nonceField( $action ) => wp_create_nonce( 'reusable-values-' . $action ),
			),
			$fields
		);
	}

	/**
	 * Reads HTML with XPath.
	 *
	 * @param string $html The HTML.
	 */
	protected function xpath( string $html ): \DOMXPath {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new \DOMXPath( $document );
	}

	/**
	 * Gives the text of the first node an XPath finds, or null when there is none.
	 *
	 * @param \DOMXPath $path  The reader.
	 * @param string    $query The XPath.
	 */
	protected function textAt( \DOMXPath $path, string $query ): ?string {
		$nodes = $path->query( $query );
		$node  = false === $nodes ? null : $nodes->item( 0 );
		return $node instanceof \DOMElement ? trim( $node->textContent ) : null;
	}

	/**
	 * Gives how many nodes an XPath finds.
	 *
	 * @param \DOMXPath $path  The reader.
	 * @param string    $query The XPath.
	 */
	protected function countAt( \DOMXPath $path, string $query ): int {
		$nodes = $path->query( $query );
		return false === $nodes ? 0 : $nodes->length;
	}

	/**
	 * Gives an attribute of the first node an XPath finds, or null.
	 *
	 * @param \DOMXPath $path      The reader.
	 * @param string    $query     The XPath.
	 * @param string    $attribute The attribute's name.
	 */
	protected function attributeAt( \DOMXPath $path, string $query, string $attribute ): ?string {
		$nodes = $path->query( $query );
		$node  = false === $nodes ? null : $nodes->item( 0 );
		return $node instanceof \DOMElement && $node->hasAttribute( $attribute ) ? $node->getAttribute( $attribute ) : null;
	}

	/**
	 * Creates a value through the store, as the signed-in manager.
	 *
	 * @param string                   $name        The name.
	 * @param Type                     $type        The type.
	 * @param string|array<int,string> $value    What was typed.
	 * @param string                   $label       The label.
	 * @param array<string,int>        $limits      The limits.
	 * @param string                   $description The description.
	 */
	protected function createValue( string $name, Type $type, string|array $value, string $label = 'A label', array $limits = array(), string $description = 'A description.' ): void {
		$outcome = Plugin::store()->create(
			new Draft( $name, $type, $value, Limits::fromArray( $type, $limits ), $label, $description ),
			Actor::current( Route::Admin )
		);
		$this->assertTrue( $outcome->saved, 'The test value could not be created.' );
	}

	/**
	 * Creates a user with a role and makes them the current user. The user is removed after the test.
	 *
	 * @param string $role The role, such as `editor`.
	 */
	protected function asRole( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => $role . '-' . wp_generate_password( 8, false ) . '@example.test',
				'role'       => $role,
			)
		);
		$this->assertIsInt( $id );
		$this->role_users[] = $id;
		wp_set_current_user( $id );

		return $id;
	}
}

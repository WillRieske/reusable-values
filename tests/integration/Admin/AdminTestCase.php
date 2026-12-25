<?php
/**
 * Base class for the tests that open the plugin's admin page inside the test process.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\ValuesTab;
use ReusableValues\Plugin;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Sets the admin screen up like a real request: the admin functions loaded, the current screen set, and `wp_die()` and redirects turned into exceptions.
 */
abstract class AdminTestCase extends IntegrationTestCase {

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
}

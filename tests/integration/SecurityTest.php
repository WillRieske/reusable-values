<?php
/**
 * Security tests: every request that writes or downloads is refused without the permission or with a bad token, hostile
 * text is never run as HTML, and a coupon's code never leaves the store.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Admin\CatchUpAjax;
use ReusableValues\Admin\HistoryTab;
use ReusableValues\Admin\Notices;
use ReusableValues\Admin\Page;
use ReusableValues\Admin\UsageAjax;
use ReusableValues\Admin\ValuesTab;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Tests\Integration\Admin\AdminTestCase;
use ReusableValues\Tests\Integration\Admin\HistoryFixtures;
use ReusableValues\Tests\Integration\Admin\RedirectException;
use ReusableValues\Tests\Integration\Backup\BackupFixtures;

// The tests read and compare the plugin's tables directly, and the scan reads the plugin's own source files.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.WP.AlternativeFunctions

/**
 * Sends real requests to the test site as a manager, as an editor and with bad tokens, and reads the pages the plugin prints.
 *
 * The requests go to the site's web server, because a refusal that ends the request (`wp_die()`) and the headers of a download
 * are only real there.
 */
final class SecurityTest extends AdminTestCase {

	use BackupFixtures;
	use HistoryFixtures;

	/**
	 * The text that tries to leave an attribute and start a script.
	 */
	private const HOSTILE = '"><script>alert(1)</script>';

	/**
	 * The same text, as an HTML escape makes it.
	 */
	private const ESCAPED = '&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;';

	/**
	 * The web server, as the test container reaches it.
	 */
	private const SITE = 'http://wordpress';

	/**
	 * Text that only the data of the fixtures holds. No refusal may show it.
	 */
	private const SECRET = 'SECRET-FIXTURE-TEXT';

	/**
	 * The session cookies of the users the test made, by role.
	 *
	 * @var array<string,array<string,string>>
	 */
	private array $sessions = array();

	/**
	 * The user IDs of the users the test made, by role.
	 *
	 * @var array<string,int>
	 */
	private array $people = array();

	/**
	 * What the fixtures made: the version of `alpha`, the entry to restore, the deleted value's entry and version, and the preview token.
	 *
	 * @var array<string,mixed>
	 */
	private array $fixture = array();

	/**
	 * Makes an editor and a manager, with sessions for real requests, then the values the requests act on.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->people['editor']  = $this->asRole( 'editor' );
		$this->people['manager'] = $this->asManager();
		foreach ( $this->people as $role => $id ) {
			$this->sessions[ $role ] = $this->cookiesFor( $id );
		}
	}

	/**
	 * Takes the session cookies out of the request variables.
	 */
	protected function tearDown(): void {
		unset( $_COOKIE[ (string) constant( 'LOGGED_IN_COOKIE' ) ] );
		parent::tearDown();
	}

	// region the full list of guarded requests

	/**
	 * Gives every form action, ajax action and download that checks a token: the posted actions of the tabs, every ajax action of the plugin, and the two links.
	 *
	 * The list is built from the page's tabs and from WordPress's hooks, so a new action cannot be left out of it.
	 *
	 * @return array<string,array{0:string,1:string}> Case name to kind and name.
	 */
	public static function guardedRequests(): array {
		global $wp_filter;
		$cases = array();
		foreach ( Plugin::page()->tabs() as $tab ) {
			foreach ( $tab->actions() as $action ) {
				$cases[ 'form ' . $action ] = array( 'form', $action );
			}
		}
		$cases['download the history as CSV']       = array( 'link', 'csv' );
		$cases['dismiss the outside-change notice'] = array( 'link', 'dismiss' );
		foreach ( array_keys( is_array( $wp_filter ) ? $wp_filter : array() ) as $hook ) {
			if ( str_starts_with( (string) $hook, 'wp_ajax_reusable_values_' ) ) {
				$cases[ 'ajax ' . substr( (string) $hook, strlen( 'wp_ajax_' ) ) ] = array( 'ajax', substr( (string) $hook, strlen( 'wp_ajax_' ) ) );
			}
		}

		return $cases;
	}

	/**
	 * When a request has no permission or a bad token, handle should refuse it, change nothing and show no data.
	 *
	 * Method under test: {@see \ReusableValues\Admin\Page::handle()}
	 *
	 * @param string $kind    `form`, `link` or `ajax`.
	 * @param string $name    The action.
	 */
	#[DataProvider( 'guardedRequests' )]
	public function test_a_request_without_permission_or_with_a_bad_token_is_refused( string $kind, string $name ): void {
		// Arrange.
		$this->makeFixtures();
		$this->warmUp();
		$before = $this->snapshot();

		foreach ( array( 'an editor with a valid token', 'a manager with a bad token', 'a manager with no token' ) as $who ) {
			// Act.
			$response = match ( $who ) {
				'an editor with a valid token' => $this->send( $kind, $name, 'editor', 'valid' ),
				'a manager with a bad token'   => $this->send( $kind, $name, 'manager', 'bad' ),
				default                        => $this->send( $kind, $name, 'manager', 'none' ),
			};

			// Assert.
			$this->assertSame( 403, $response['code'], "{$who} sent {$kind} {$name}, and the site did not refuse it." );
			$this->assertSame( $before, $this->snapshot(), "{$who} sent {$kind} {$name}, and something changed." );
			$this->assertStringNotContainsString( self::SECRET, $response['body'], "{$who} sent {$kind} {$name}, and data appeared in the answer." );
		}
	}

	/**
	 * When a request has the permission and a good token, handle should accept it, so that the refusals are not refusals for another reason.
	 *
	 * Method under test: {@see \ReusableValues\Admin\Page::handle()}
	 *
	 * @param string $kind    `form`, `link` or `ajax`.
	 * @param string $name    The action.
	 */
	#[DataProvider( 'guardedRequests' )]
	public function test_the_same_request_with_the_permission_and_a_good_token_is_accepted( string $kind, string $name ): void {
		// Arrange.
		$this->makeFixtures();
		$this->warmUp();
		$before = $this->snapshot();

		// Act.
		$response = $this->send( $kind, $name, 'manager', 'valid' );

		// Assert. The check of the store's prices is for the store's data, which needs WooCommerce, so without it even a manager is refused.
		if ( 'reusable_values_catch_up' === $name && ! class_exists( 'WooCommerce' ) ) {
			$this->assertSame( 403, $response['code'] );
			return;
		}
		$this->assertContains( $response['code'], array( 200, 302 ), "{$kind} {$name} was not accepted with a good token: " . substr( $response['body'], 0, 300 ) );
		$changes = array( 'add', 'edit', 'delete', 'restore', 'bring-back', 'backup-confirm', 'dismiss' );
		if ( in_array( $name, $changes, true ) ) {
			$this->assertNotSame( $before, $this->snapshot(), "{$kind} {$name} was accepted and changed nothing." );
		}
		match ( $name ) {
			'csv'             => $this->assertStringContainsString( 'text/csv', (string) $response['headers']['content-type'] ),
			'backup-download' => $this->assertStringContainsString( 'reusable-values-backup', $response['body'] ),
			'backup-upload'   => $this->assertStringContainsString( 'name="rv_token"', $response['body'] ),
			'reusable_values_usage'    => $this->assertStringContainsString( '"hits"', $response['body'] ),
			'reusable_values_catch_up' => $this->assertStringContainsString( '"next"', $response['body'] ),
			default           => null,
		};
	}

	/**
	 * When an editor sends the dismiss link to a page that WordPress lets editors open, dismiss should refuse to act on it, with a valid token.
	 *
	 * WordPress's own menu check stops an editor at the plugin's page, so only a page every editor may open tests the plugin's own permission check.
	 *
	 * Method under test: {@see Notices::dismiss()}
	 */
	public function test_the_dismiss_link_does_nothing_for_an_editor_on_a_page_editors_may_open(): void {
		// Arrange.
		$this->makeFixtures();
		$this->warmUp();
		$before = $this->snapshot();
		$path   = static fn( string $token ): string => '/wp-admin/index.php?' . http_build_query(
			array(
				'rv_dismiss' => '5',
				'_wpnonce'   => $token,
			)
		);

		// Act.
		$editor  = $this->http( 'GET', $path( $this->tokenFor( 'editor', 'reusable-values-dismiss' ) ), 'editor' );
		$after   = $this->snapshot();
		$manager = $this->http( 'GET', $path( $this->tokenFor( 'manager', 'reusable-values-dismiss' ) ), 'manager' );

		// Assert. The manager's request proves that the same link, sent to the same page, does act when the permission is there.
		$this->assertSame( 200, $editor['code'], 'The editor was sent on, so the link was acted on.' );
		$this->assertSame( $before, $after, 'The editor\'s link changed something.' );
		$this->assertSame( 302, $manager['code'] );
		$this->assertNotSame( $before, $this->snapshot(), 'The manager\'s link changed nothing, so the test link does not work.' );
	}

	/**
	 * When an editor's request reaches the plugin's page handler, handle should refuse every posted action and the CSV download with a valid token.
	 *
	 * WordPress's menu check stops an editor before the handler runs, so this calls the handler itself to test the plugin's own permission check.
	 *
	 * Method under test: {@see \ReusableValues\Admin\Page::handle()}
	 *
	 * @param string $kind `form` or `link`.
	 * @param string $name The action.
	 */
	#[DataProvider( 'pageRequests' )]
	public function test_the_page_handler_refuses_an_editor_with_a_valid_token( string $kind, string $name ): void {
		// Arrange.
		$this->makeFixtures();
		$this->warmUp();
		$before = $this->snapshot();
		$get    = array(
			'page' => 'reusable-values',
			'tab'  => 'history',
		);
		$post   = array();
		if ( 'link' === $kind ) {
			$get['rv_csv']   = '1';
			$get['_wpnonce'] = $this->tokenFor( 'editor', HistoryTab::CSV_NONCE );
		} else {
			$request    = $this->formRequest( $name );
			$get['tab'] = $request['tab'];
			$post       = $request['fields'] + array( ValuesTab::nonceField( $name ) => $this->tokenFor( 'editor', 'reusable-values-' . $name ) );
			foreach ( array_keys( $post ) as $key ) {
				if ( str_ends_with( (string) $key, '[]' ) ) {
					$post[ substr( (string) $key, 0, -2 ) ] = array( $post[ $key ] );
					unset( $post[ $key ] );
				}
			}
		}
		$_COOKIE[ (string) constant( 'LOGGED_IN_COOKIE' ) ] = $this->sessions['editor'][ (string) constant( 'LOGGED_IN_COOKIE' ) ];
		wp_set_current_user( $this->people['editor'] );
		$_GET                      = wp_slash( $get );
		$_POST                     = wp_slash( $post );
		$_REQUEST                  = array_merge( $_GET, $_POST );
		$_SERVER['REQUEST_METHOD'] = array() === $post ? 'GET' : 'POST';
		$died                      = false;

		// Act.
		ob_start();
		try {
			Plugin::page()->handle();
		} catch ( \ReusableValues\Tests\Integration\Admin\DieException ) {
			$died = true;
		} finally {
			$printed = (string) ob_get_clean();
		}

		// Assert.
		$this->assertTrue( $died, "The page handler did not refuse an editor's {$kind} {$name}." );
		$this->assertSame( $before, $this->snapshot(), "An editor's {$kind} {$name} changed something." );
		$this->assertStringNotContainsString( self::SECRET, $printed );
	}

	/**
	 * Gives the posted actions of the tabs and the CSV download, which the page handler guards.
	 *
	 * @return array<string,array{0:string,1:string}> Case name to kind and name.
	 */
	public static function pageRequests(): array {
		return array_filter(
			self::guardedRequests(),
			static fn( array $row ): bool => 'form' === $row[0] || 'csv' === $row[1]
		);
	}

	/**
	 * When the plugin's source checks a token, the name checked should be one of the names in the list of guarded requests.
	 *
	 * Rule under test: every token check in `src/` belongs to a request that the tests send without permission and with bad tokens.
	 */
	public function test_every_token_check_in_the_source_belongs_to_a_guarded_request(): void {
		// Arrange.
		$covered = array( HistoryTab::CSV_NONCE, 'reusable-values-dismiss', UsageAjax::NONCE, CatchUpAjax::NONCE );
		$seen    = array();

		// Act.
		$files    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/reusable-values/src', \FilesystemIterator::SKIP_DOTS ) );
		$problems = array();
		foreach ( $files as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() );
			foreach ( self::tokenChecks( $source ) as $name ) {
				$seen[] = $name;
				if ( ! in_array( $name, $covered, true ) && 'prefix:reusable-values-' !== $name ) {
					$problems[] = $file->getFilename() . ' checks the token ' . $name;
				}
			}
		}

		// Assert.
		$this->assertContains( 'prefix:reusable-values-', $seen, 'The scan did not find the posted actions\' token checks, so it is not reading the source.' );
		$this->assertGreaterThanOrEqual( 7, count( $seen ), 'The scan found too few token checks, so it is not reading the source.' );
		$this->assertSame( array(), $problems, 'Add each new action to the data provider and to send().' );
	}

	/**
	 * When a source file mentions a token check only in a comment or a string, or names a method of the same name, the scan should not count it.
	 *
	 * Rule under test: the scan behind {@see self::test_every_token_check_in_the_source_belongs_to_a_guarded_request()} reads calls, not text.
	 */
	public function test_the_token_scan_reads_calls_and_not_comments_or_strings(): void {
		// Arrange.
		$source = <<<'PHP'
<?php
class Example {
	const NAME = 'reusable-values-named';
	public function run( $action ) {
		// check_admin_referer( 'in-a-line-comment' );
		/* check_ajax_referer( 'in-a-block-comment' ); */
		$text = "wp_verify_nonce( 'in-a-string' )";
		$this->check_admin_referer( 'a-method' );
		check_admin_referer( 'with\'quote' );
		check_admin_referer( 'back\\slash' );
		check_admin_referer( self::NAME );
		check_admin_referer( 'reusable-values-' . $action );
		wp_verify_nonce( $_POST['x'], 'second-argument' );
		check_ajax_referer( $other );
	}
}
PHP;

		// Act.
		$names = self::tokenChecks( $source );

		// Assert.
		$this->assertSame(
			array(
				"with'quote",
				'back\\slash',
				'reusable-values-named',
				'prefix:reusable-values-',
				'second-argument',
				'an expression this scan does not understand: $other',
			),
			$names
		);
	}

	/**
	 * Finds the token names that a source file checks.
	 *
	 * It reads `check_admin_referer()`, `check_ajax_referer()` and `wp_verify_nonce()` calls from the file's PHP tokens, so a call named in a comment or in a string is
	 * not a call. A name that a constant of the same file holds is looked up. A name built from the plugin's prefix and the posted action, as in
	 * `'reusable-values-' . $action`, is given as that prefix, because the data provider holds one case for each posted action of the tabs.
	 *
	 * @param string $source The file's text.
	 * @return list<string> The names, and `prefix:` followed by the prefix for the built ones.
	 */
	private static function tokenChecks( string $source ): array {
		$tokens = array_values(
			array_filter(
				\PhpToken::tokenize( $source ),
				static fn ( \PhpToken $token ): bool => ! $token->isIgnorable()
			)
		);
		$names  = array();
		foreach ( $tokens as $at => $token ) {
			$next     = $tokens[ $at + 1 ] ?? null;
			$previous = $tokens[ $at - 1 ] ?? null;
			if ( ! $token->is( T_STRING ) || ! in_array( $token->text, array( 'check_admin_referer', 'check_ajax_referer', 'wp_verify_nonce' ), true ) || null === $next || '(' !== $next->text ) {
				continue;
			}
			if ( null !== $previous && in_array( $previous->id, array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW ), true ) ) {
				continue;
			}
			$arguments = self::argumentsAt( $tokens, $at + 2 );
			$argument  = $arguments[ 'wp_verify_nonce' === $token->text ? 1 : 0 ] ?? array();
			$names[]   = self::nameOf( $argument, $tokens );
		}

		return $names;
	}

	/**
	 * Reads the name that a token check's argument gives.
	 *
	 * @param list<\PhpToken> $argument The argument's tokens, without whitespace and comments.
	 * @param list<\PhpToken> $tokens   All tokens of the file, where a constant is looked up.
	 * @return string The name, `prefix:` and the prefix for a name built with `$action`, or a note that the expression is not understood.
	 */
	private static function nameOf( array $argument, array $tokens ): string {
		$text = implode( '', array_map( static fn ( \PhpToken $token ): string => $token->text, $argument ) );
		if ( 1 === count( $argument ) && $argument[0]->is( T_CONSTANT_ENCAPSED_STRING ) ) {
			return self::unquoted( $argument[0]->text );
		}
		if ( 3 === count( $argument ) && 'self' === $argument[0]->text && $argument[1]->is( T_DOUBLE_COLON ) && $argument[2]->is( T_STRING ) ) {
			foreach ( $tokens as $at => $token ) {
				if ( $token->is( T_CONST ) && ( $tokens[ $at + 1 ]->text ?? '' ) === $argument[2]->text && '=' === ( $tokens[ $at + 2 ]->text ?? '' ) && $tokens[ $at + 3 ]->is( T_CONSTANT_ENCAPSED_STRING ) ) {
					return self::unquoted( $tokens[ $at + 3 ]->text );
				}
			}
		}
		if ( 3 === count( $argument ) && $argument[0]->is( T_CONSTANT_ENCAPSED_STRING ) && '.' === $argument[1]->text && '$action' === $argument[2]->text ) {
			return 'prefix:' . self::unquoted( $argument[0]->text );
		}

		return 'an expression this scan does not understand: ' . $text;
	}

	/**
	 * Gives the text of a quoted string literal.
	 *
	 * @param string $literal The literal as written, with its quotes.
	 * @return string What it holds. A single-quoted string unescapes only `\\` and `\'`.
	 */
	private static function unquoted( string $literal ): string {
		$inner = substr( $literal, 1, -1 );

		return "'" === $literal[0] ? str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner ) : stripcslashes( $inner );
	}

	/**
	 * Splits the tokens after a call's opening parenthesis into its top-level arguments, up to the closing one.
	 *
	 * @param list<\PhpToken> $tokens The file's tokens, without whitespace and comments.
	 * @param int             $start  The index just after the opening parenthesis.
	 * @return list<list<\PhpToken>>
	 */
	private static function argumentsAt( array $tokens, int $start ): array {
		$depth     = 1;
		$arguments = array();
		$current   = array();
		for ( $at = $start, $end = count( $tokens ); $at < $end; $at++ ) {
			$text = $tokens[ $at ]->text;
			if ( in_array( $text, array( '(', '[', '{' ), true ) || $tokens[ $at ]->is( T_CURLY_OPEN ) || $tokens[ $at ]->is( T_DOLLAR_OPEN_CURLY_BRACES ) ) {
				++$depth;
			} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
				--$depth;
				if ( 0 === $depth ) {
					break;
				}
			} elseif ( ',' === $text && 1 === $depth ) {
				$arguments[] = $current;
				$current     = array();
				continue;
			}
			$current[] = $tokens[ $at ];
		}
		$arguments[] = $current;

		return $arguments;
	}

	// endregion the full list of guarded requests

	// region the requests

	/**
	 * Makes the values the requests act on: `alpha` with two versions, and `beta`, which is deleted.
	 */
	private function makeFixtures(): void {
		$this->createValue( 'alpha', Type::ShortText, self::SECRET . ' one', self::SECRET . ' label', array(), self::SECRET . ' description' );
		$stored = Plugin::store()->find( 'alpha' );
		$this->assertNotNull( $stored );
		$updated = Plugin::store()->update( new Draft( 'alpha', Type::ShortText, self::SECRET . ' two', Limits::fromArray( Type::ShortText, array() ), self::SECRET . ' label', self::SECRET . ' description' ), $stored->version, Actor::current( Route::Admin ), 'Second' );
		$this->assertTrue( $updated->saved );
		$this->createValue( 'beta', Type::ShortText, self::SECRET . ' beta', 'Beta label' );
		$beta = Plugin::store()->find( 'beta' );
		$this->assertNotNull( $beta );
		$deleted = Plugin::store()->delete( 'beta', $beta->version, static fn(): array => array(), Actor::current( Route::Admin ) );
		$this->assertTrue( $deleted->saved );
		Plugin::store()->forget();

		$alpha = Plugin::store()->find( 'alpha' );
		$this->assertNotNull( $alpha );
		$history                        = $this->historyReader();
		$this->fixture['alpha_version'] = $alpha->version;
		$this->fixture['restore_entry'] = $this->oldestValueEntry( $history, 'alpha' );
		$this->fixture['beta_entry']    = $this->oldestValueEntry( $history, 'beta' );
		$this->fixture['beta_version']  = $history->latestId( new \ReusableValues\Store\ItemKey( 'value', 'beta' ) );
		$this->fixture['token']         = '';
	}

	/**
	 * Gives the ID of the oldest entry of a value's `value` field.
	 *
	 * @param History $history The history.
	 * @param string  $name    The value's name.
	 */
	private function oldestValueEntry( History $history, string $name ): int {
		$oldest = 0;
		foreach ( $history->page( new HistoryQuery( array( 'value' ), $name ), 50 ) as $entry ) {
			if ( 'value' === $entry->field && null !== $entry->newValue ) {
				$oldest = $entry->id;
			}
		}
		$this->assertGreaterThan( 0, $oldest, "The fixture value {$name} has no entry that holds a value." );

		return $oldest;
	}

	/**
	 * Opens the plugin's page once as the manager, so that what the page does on every load is done before the first snapshot.
	 */
	private function warmUp(): void {
		foreach ( array( 'values', 'history', 'backup' ) as $tab ) {
			$response = $this->http( 'GET', '/wp-admin/admin.php?page=reusable-values&tab=' . $tab, 'manager' );
			$this->assertSame( 200, $response['code'], 'The plugin page did not open as the manager.' );
		}
		// The preview that the confirmation acts on is kept in a transient, so it is made before the first snapshot.
		$this->previewToken();
	}

	/**
	 * Gives the plugin's tables and options as one text, to compare before and after a request.
	 */
	private function snapshot(): string {
		global $wpdb;
		$parts = array();
		foreach ( array( 'reusable_values', 'reusable_values_history', 'reusable_values_items' ) as $table ) {
			$parts[ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY 1', $wpdb->prefix . $table ), ARRAY_A );
		}
		$parts['options'] = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s OR option_name LIKE %s ORDER BY option_name',
				$wpdb->options,
				'%' . $wpdb->esc_like( 'reusable_values' ) . '%',
				'%' . $wpdb->esc_like( 'rv_' ) . '%'
			),
			ARRAY_A
		);

		return (string) wp_json_encode( $parts );
	}

	/**
	 * Gives a token for a user's session, the way the user's own page would hold it.
	 *
	 * @param string $role   `manager` or `editor`.
	 * @param string $action The token's action.
	 */
	private function tokenFor( string $role, string $action ): string {
		$_COOKIE[ (string) constant( 'LOGGED_IN_COOKIE' ) ] = $this->sessions[ $role ][ (string) constant( 'LOGGED_IN_COOKIE' ) ];
		$previous = get_current_user_id();
		wp_set_current_user( $this->people[ $role ] );
		$token = wp_create_nonce( $action );
		wp_set_current_user( $previous );
		unset( $_COOKIE[ (string) constant( 'LOGGED_IN_COOKIE' ) ] );

		return $token;
	}

	/**
	 * Sends one guarded request.
	 *
	 * @param string $kind  `form`, `link` or `ajax`.
	 * @param string $name  The action.
	 * @param string $role  Who sends it: `manager` or `editor`.
	 * @param string $token `valid`, `bad` or `none`.
	 * @return array{code:int,headers:array<string,string>,body:string}
	 */
	private function send( string $kind, string $name, string $role, string $token ): array {
		$use  = function ( string $action ) use ( $role, $token ): ?string {
			return match ( $token ) {
				'valid' => $this->tokenFor( $role, $action ),
				'bad'   => 'badtoken12',
				default => null,
			};
		};
		$with = static fn( array $fields, string $field, ?string $value ): array => null === $value ? $fields : array_merge( $fields, array( $field => $value ) );

		if ( 'ajax' === $kind ) {
			$action = 'reusable_values_usage' === $name ? UsageAjax::NONCE : CatchUpAjax::NONCE;
			$fields = array(
				'action' => $name,
				'name'   => 'alpha',
				'cursor' => '',
			);

			return $this->http( 'POST', '/wp-admin/admin-ajax.php', $role, $with( $fields, 'nonce', $use( $action ) ) );
		}
		if ( 'link' === $kind ) {
			if ( 'csv' === $name ) {
				$query = array(
					'page'   => 'reusable-values',
					'tab'    => 'history',
					'rv_csv' => '1',
				);

				return $this->http( 'GET', '/wp-admin/admin.php?' . http_build_query( $with( $query, '_wpnonce', $use( HistoryTab::CSV_NONCE ) ) ), $role );
			}
			$query = array(
				'page'       => 'reusable-values',
				'rv_dismiss' => '5',
			);

			return $this->http( 'GET', '/wp-admin/admin.php?' . http_build_query( $with( $query, '_wpnonce', $use( 'reusable-values-dismiss' ) ) ), $role );
		}

		$request = $this->formRequest( $name );

		return $this->http(
			'POST',
			'/wp-admin/admin.php?page=reusable-values&tab=' . $request['tab'],
			$role,
			$with( $request['fields'], ValuesTab::nonceField( $name ), $use( 'reusable-values-' . $name ) ),
			$request['file']
		);
	}

	/**
	 * Gives the tab, the posted fields (without the token) and the file of a posted action's request.
	 *
	 * @param string $name The action.
	 * @return array{tab:string,fields:array<string,string>,file:?array{field:string,name:string,text:string}}
	 */
	private function formRequest( string $name ): array {
		$tab = match ( $name ) {
			'restore', 'bring-back'                                   => 'history',
			'backup-download', 'backup-upload', 'backup-confirm'      => 'backup',
			default                                                   => 'values',
		};
		$fields = array( Page::ACTION_FIELD => $name );
		$file   = null;
		switch ( $name ) {
			case 'add':
				$fields += array(
					'rv_name'        => 'gamma',
					'rv_type'        => 'short-text',
					'rv_value'       => 'Gamma text',
					'rv_label'       => 'Gamma',
					'rv_description' => 'The third value.',
				);
				break;
			case 'edit':
				$fields += array(
					'rv_name'        => 'alpha',
					'rv_type'        => 'short-text',
					'rv_value'       => 'Changed by the request',
					'rv_label'       => 'Alpha',
					'rv_description' => 'Alpha is changed.',
					'rv_version'     => (string) $this->fixture['alpha_version'],
				);
				break;
			case 'delete':
				$fields += array(
					'rv_name'    => 'alpha',
					'rv_version' => (string) $this->fixture['alpha_version'],
				);
				break;
			case 'restore':
				$fields += array(
					'rv_entry'   => (string) $this->fixture['restore_entry'],
					'rv_version' => (string) $this->fixture['alpha_version'],
				);
				break;
			case 'bring-back':
				$fields += array(
					'rv_entry'   => (string) $this->fixture['beta_entry'],
					'rv_version' => (string) $this->fixture['beta_version'],
				);
				break;
			case 'backup-download':
				break;
			case 'backup-upload':
				$file = array(
					'field' => 'rv_backup_file',
					'name'  => 'backup.json',
					'text'  => $this->fileOf( array( $this->rowOf( 'alpha', 'short-text', 'From the file' ) ) ),
				);
				break;
			case 'backup-confirm':
				$fields += array(
					'rv_token'   => $this->previewToken(),
					'rv_names[]' => 'alpha',
				);
				break;
			default:
				$this->fail( "No request is defined for the action {$name}. Add it to SecurityTest::send()." );
		}

		return array(
			'tab'    => $tab,
			'fields' => $fields,
			'file'   => $file,
		);
	}

	/**
	 * Uploads a backup file as the manager and gives the token of the preview that waits for the confirmation.
	 */
	private function previewToken(): string {
		if ( '' !== $this->fixture['token'] ) {
			return (string) $this->fixture['token'];
		}
		$response = $this->http(
			'POST',
			'/wp-admin/admin.php?page=reusable-values&tab=backup',
			'manager',
			array(
				Page::ACTION_FIELD => 'backup-upload',
				'_wpnonce'         => $this->tokenFor( 'manager', 'reusable-values-backup-upload' ),
			),
			array(
				'field' => 'rv_backup_file',
				'name'  => 'backup.json',
				'text'  => $this->fileOf( array( $this->rowOf( 'alpha', 'short-text', 'From the file' ) ) ),
			)
		);
		preg_match( '/name="rv_token" value="([A-Za-z0-9]{20})"/', $response['body'], $found );
		$token = $found[1] ?? '';
		$this->assertNotSame( '', $token, 'The preview gave no token.' );
		$this->fixture['token'] = $token;

		return $token;
	}

	/**
	 * Sends a real request to the site.
	 *
	 * @param string                                           $method `GET` or `POST`.
	 * @param string                                           $path   The path and query, starting with a slash.
	 * @param string                                           $role   Whose session to send: `manager`, `editor` or `visitor`.
	 * @param array<string,string>                             $fields The posted fields.
	 * @param array{field:string,name:string,text:string}|null $file   A file to upload with the fields.
	 * @return array{code:int,headers:array<string,string>,body:string}
	 */
	private function http( string $method, string $path, string $role, array $fields = array(), ?array $file = null ): array {
		$args = array(
			'method'      => $method,
			'redirection' => 0,
			'timeout'     => 60,
			'cookies'     => array(),
			// The site answers to its own address, or WordPress sends a visitor to the address it expects.
			'headers'     => array( 'Host' => 'localhost:' . getenv( 'RV_PORT' ) ),
		);
		foreach ( $this->sessions[ $role ] ?? array() as $name => $value ) {
			$args['cookies'][] = new \WP_Http_Cookie(
				array(
					'name'  => $name,
					'value' => $value,
				)
			);
		}
		if ( 'POST' === $method ) {
			if ( null === $file ) {
				$args['body'] = $fields;
			} else {
				$boundary                        = 'rvboundary' . wp_generate_password( 16, false );
				$args['headers']['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
				$args['body']                    = self::multipart( $boundary, $fields, $file );
			}
		}
		$response = wp_remote_request( self::SITE . $path, $args );
		$this->assertNotInstanceOf( \WP_Error::class, $response, $path );
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => wp_remote_retrieve_body( $response ),
		);
	}

	/**
	 * Builds the body of a multipart form with one file.
	 *
	 * @param string                                      $boundary The boundary text.
	 * @param array<string,string>                        $fields   The ordinary fields.
	 * @param array{field:string,name:string,text:string} $file The file.
	 */
	private static function multipart( string $boundary, array $fields, array $file ): string {
		$body = '';
		foreach ( $fields as $name => $value ) {
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
		}
		$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$file['field']}\"; filename=\"{$file['name']}\"\r\nContent-Type: application/json\r\n\r\n{$file['text']}\r\n";

		return $body . "--{$boundary}--\r\n";
	}

	// endregion the requests

	// region hostile text

	/**
	 * Gives every type, with a hostile text for its value.
	 *
	 * @return array<string,array{0:Type,1:string|array<int,string>}>
	 */
	public static function hostileValues(): array {
		return array(
			'whole number'   => array( Type::WholeNumber, self::HOSTILE ),
			'number range'   => array( Type::NumberRange, array( self::HOSTILE, '2' ) ),
			'short text'     => array( Type::ShortText, self::HOSTILE ),
			'formatted text' => array( Type::FormattedText, self::HOSTILE ),
			'email'          => array( Type::Email, self::HOSTILE . '@example.test' ),
			'web link'       => array( Type::WebLink, 'https://example.test/' . self::HOSTILE ),
		);
	}

	/**
	 * Gives every type, with a valid value.
	 *
	 * @return array<string,array{0:Type,1:string|array<int,string>}>
	 */
	public static function validValues(): array {
		return array(
			'whole number'   => array( Type::WholeNumber, '5' ),
			'number range'   => array( Type::NumberRange, array( '1', '2' ) ),
			'short text'     => array( Type::ShortText, 'plain' ),
			'formatted text' => array( Type::FormattedText, '<p>plain</p>' ),
			'email'          => array( Type::Email, 'a@example.test' ),
			'web link'       => array( Type::WebLink, 'https://example.test/' ),
		);
	}

	/**
	 * When hostile text is saved as a value, render should show it escaped everywhere, or the store should have refused it.
	 *
	 * Method under test: {@see \ReusableValues\Admin\ValuesTab::render()}
	 *
	 * @param Type                     $type    The type.
	 * @param string|array<int,string> $hostile The hostile value of the type.
	 */
	#[DataProvider( 'hostileValues' )]
	public function test_a_hostile_value_is_refused_or_shown_escaped_in_every_place( Type $type, string|array $hostile ): void {
		// Arrange.
		$limits  = Limits::fromArray( $type, array() );
		$outcome = Plugin::store()->create( new Draft( 'hostile', $type, $hostile, $limits, 'A label', 'A description.' ), Actor::current( Route::Admin ), 'Hostile value' );

		// Act.
		$html = $this->placesShowing( 'hostile' );

		// Assert. A refused value leaves nothing to show. A saved one is escaped wherever it is printed, or was cleaned of its markup.
		$this->assertSafe( $html );
		$stored = Plugin::store()->find( 'hostile' );
		if ( ! $outcome->saved ) {
			$this->assertNull( $stored, 'A refused value was stored.' );
			return;
		}
		$this->assertNotNull( $stored );
		if ( self::HOSTILE === $stored->value ) {
			$this->assertStringContainsString( self::ESCAPED, implode( "\n", $html ) );
		} else {
			$this->assertStringNotContainsString( '<script', $stored->value );
		}
	}

	/**
	 * When the form is sent with hostile text that the server refuses, render should show the text escaped, with its error.
	 *
	 * Method under test: {@see \ReusableValues\Admin\ValueForm::render()}
	 *
	 * @param Type                     $type    The type.
	 * @param string|array<int,string> $hostile The hostile value of the type.
	 */
	#[DataProvider( 'hostileValues' )]
	public function test_a_refused_hostile_form_shows_the_text_escaped( Type $type, string|array $hostile ): void {
		// Arrange.
		$fields = array(
			'rv_name'        => 'hostile',
			'rv_type'        => $type->value,
			'rv_value'       => is_array( $hostile ) ? $hostile[0] : $hostile,
			'rv_value_to'    => is_array( $hostile ) ? $hostile[1] : '',
			'rv_label'       => self::HOSTILE,
			'rv_description' => self::HOSTILE,
			'rv_reason'      => self::HOSTILE,
		);

		// Act.
		try {
			$html = $this->open( array( 'tab' => 'values' ), $this->form( 'add', $fields ) );
		} catch ( RedirectException ) {
			// The value was accepted. The test above covers the pages of an accepted value.
			$this->assertNotNull( Plugin::store()->find( 'hostile' ) );
			return;
		}

		// Assert.
		$this->assertSafe( array( $html ) );
		$this->assertStringContainsString( 'rv-error-summary', $html );
		$this->assertStringContainsString( self::ESCAPED, $html );
	}

	/**
	 * When a label, a description and a reason hold hostile text, render should show it escaped on every page, and so should the personal data export.
	 *
	 * Method under test: {@see \ReusableValues\Admin\ValuesTab::render()}
	 *
	 * @param Type                     $type The type.
	 * @param string|array<int,string> $good A valid value of the type.
	 */
	#[DataProvider( 'validValues' )]
	public function test_a_hostile_label_description_and_reason_are_shown_escaped_in_every_place( Type $type, string|array $good ): void {
		// Arrange.
		$outcome = Plugin::store()->create( new Draft( 'hostile', $type, $good, Limits::fromArray( $type, array() ), self::HOSTILE, self::HOSTILE ), Actor::current( Route::Admin ), self::HOSTILE );
		$this->assertTrue( $outcome->saved, 'The fixture value was refused.' );

		// Act.
		$html   = $this->placesShowing( 'hostile' );
		$export = $this->exportFor( (int) get_current_user_id() );

		// Assert.
		$this->assertSafe( $html );
		$this->assertStringContainsString( self::ESCAPED, implode( "\n", $html ) );
		$this->assertStringNotContainsString( '<script>alert(1)', $export );
		$this->assertStringContainsString( self::ESCAPED, $export, 'The personal data export lacks the escaped text.' );
	}

	/**
	 * When the history holds hostile text in every field, render should show it escaped, in the History tab and in the notices.
	 *
	 * Method under test: {@see \ReusableValues\Admin\HistoryTab::render()}
	 */
	public function test_hostile_history_entries_are_escaped_on_the_page_and_in_the_notices(): void {
		// Arrange.
		$this->entry( 'value', self::HOSTILE, 'value', self::HOSTILE, self::HOSTILE, 'OutsideChange', 7, self::HOSTILE, '2026-06-01 12:00:00', self::HOSTILE, 3, self::HOSTILE );
		$notices = new Notices(
			static fn(): array => array( self::HOSTILE => 'damaged' ),
			static fn(): array => array( self::HOSTILE => 'not_saved' ),
			$this->historyReader(),
			static fn(): bool => false
		);

		// Act.
		$history = $this->open( array( 'tab' => 'history' ) );
		ob_start();
		$notices->render();
		$printed = (string) ob_get_clean();

		// Assert.
		$this->assertSafe( array( $history, $printed ) );
		$this->assertStringContainsString( self::ESCAPED, $history );
		$this->assertStringContainsString( 'rv-dismiss', $printed, 'The outside-change notice was not printed.' );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $printed );
	}

	/**
	 * When an address argument holds hostile text, render should not print it unescaped.
	 *
	 * Method under test: {@see \ReusableValues\Admin\ValuesTab::render()}
	 */
	public function test_hostile_address_arguments_are_not_printed_unescaped(): void {
		// Arrange.
		$this->createValue( 'alpha', Type::ShortText, 'text', 'Alpha' );
		$pages = array();

		// Act.
		$arguments = array();
		foreach ( array( 'notice', 'edit', 's', 'name', 'type' ) as $argument ) {
			$arguments[] = array( 'values', $argument );
		}
		foreach ( HistoryTab::ARGUMENTS as $argument ) {
			$arguments[] = array( 'history', $argument );
		}
		$arguments[] = array( 'backup', 'notice' );
		foreach ( $arguments as list( $tab, $argument ) ) {
			$query = array(
				'tab'     => $tab,
				$argument => self::HOSTILE,
			);
			if ( 'name' === $argument ) {
				$query['add'] = '1';
			}
			$pages[] = $this->open( $query );
		}

		// Assert.
		$this->assertSafe( $pages );
	}

	/**
	 * When the search argument holds hostile text, render should not print it unescaped on the Store tab.
	 *
	 * Method under test: {@see \ReusableValues\Admin\WooCommerceTab::render()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_hostile_search_is_not_printed_unescaped_on_the_store_tab(): void {
		// Arrange.
		$this->createValue( 'alpha', Type::ShortText, 'text', 'Alpha' );

		// Act.
		$page = $this->open(
			array(
				'tab' => 'woocommerce',
				's'   => self::HOSTILE,
			)
		);

		// Assert. The page holds the Store tab's search form. WordPress strips the tags from the text, and the quote that is left is escaped.
		$this->assertStringContainsString( 'id="rv-store-search" name="s" value="&quot;&gt;"', $page );
		$this->assertSafe( array( $page ) );
	}

	/**
	 * When a hostile backup file is uploaded, render should show every field of the preview escaped.
	 *
	 * Method under test: {@see \ReusableValues\Admin\BackupTab::render()}
	 */
	public function test_a_hostile_backup_file_is_shown_escaped_in_the_preview(): void {
		// Arrange.
		$this->createValue( 'alpha', Type::ShortText, 'On the site', 'Alpha' );
		$file = $this->fileOf(
			array(
				$this->rowOf( 'alpha', 'short-text', self::HOSTILE, array(), self::HOSTILE, self::HOSTILE ),
				$this->rowOf( 'newone', 'short-text', self::HOSTILE, array(), self::HOSTILE, self::HOSTILE ),
				$this->rowOf( self::HOSTILE, 'short-text', self::HOSTILE, array(), self::HOSTILE, self::HOSTILE ),
				$this->rowOf( 'oddtype', self::HOSTILE, self::HOSTILE, array(), self::HOSTILE, self::HOSTILE ),
			)
		);

		// Act.
		$response = $this->http(
			'POST',
			'/wp-admin/admin.php?page=reusable-values&tab=backup',
			'manager',
			array(
				Page::ACTION_FIELD => 'backup-upload',
				'_wpnonce'         => $this->tokenFor( 'manager', 'reusable-values-backup-upload' ),
			),
			array(
				'field' => 'rv_backup_file',
				'name'  => '<script>alert(1)</script>.json',
				'text'  => $file,
			)
		);

		// Assert.
		$this->assertSame( 200, $response['code'] );
		$this->assertStringContainsString( 'rv-backup-preview', $response['body'], 'The preview was not shown.' );
		$this->assertSafe( array( $response['body'] ) );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $response['body'] );
	}

	/**
	 * When the history holds hostile text, handle should send a CSV that quotes it with the quotes doubled, as a download that no browser shows as a page.
	 *
	 * Method under test: {@see \ReusableValues\Admin\HistoryTab::handle()}
	 */
	public function test_the_csv_quotes_hostile_text_and_is_a_download(): void {
		// Arrange.
		$this->entry( 'value', 'alpha', 'value', self::HOSTILE, self::HOSTILE, 'Edit', 7, 'A name', '2026-06-01 12:00:00', self::HOSTILE );

		// Act.
		$response = $this->http(
			'GET',
			'/wp-admin/admin.php?' . http_build_query(
				array(
					'page'     => 'reusable-values',
					'tab'      => 'history',
					'rv_csv'   => '1',
					'_wpnonce' => $this->tokenFor( 'manager', HistoryTab::CSV_NONCE ),
				)
			),
			'manager'
		);

		// Assert.
		$this->assertSame( 200, $response['code'] );
		$this->assertStringContainsString( '"""><script>alert(1)</script>"', $response['body'] );
		$this->assertStringContainsString( 'text/csv', $response['headers']['content-type'] );
		$this->assertStringStartsWith( 'attachment', $response['headers']['content-disposition'] );
		$this->assertSame( 'nosniff', $response['headers']['x-content-type-options'] );
	}

	/**
	 * When the backup file holds hostile text, write should escape it as JSON in a download that no browser shows as a page.
	 *
	 * Method under test: {@see \ReusableValues\Backup\Exporter::write()}
	 */
	public function test_the_backup_file_escapes_hostile_text_as_json_and_is_a_download(): void {
		// Arrange.
		$this->createValue( 'alpha', Type::ShortText, self::HOSTILE, self::HOSTILE, array(), self::HOSTILE );

		// Act.
		$response = $this->http(
			'POST',
			'/wp-admin/admin.php?page=reusable-values&tab=backup',
			'manager',
			array(
				Page::ACTION_FIELD => 'backup-download',
				'_wpnonce'         => $this->tokenFor( 'manager', 'reusable-values-backup-download' ),
			)
		);

		// Assert.
		$this->assertSame( 200, $response['code'] );
		$this->assertStringContainsString( 'application/json', $response['headers']['content-type'] );
		$this->assertStringStartsWith( 'attachment', $response['headers']['content-disposition'] );
		$this->assertSame( 'nosniff', $response['headers']['x-content-type-options'] );
		$this->assertStringContainsString( '\\"><script>alert(1)</script>', $response['body'], 'The quote was not escaped as JSON.' );
		$this->assertDoesNotMatchRegularExpression( '/(?<!\\\\)"><script>/', $response['body'], 'A quote of the text was not escaped.' );
		$decoded = json_decode( $response['body'], true );
		$this->assertIsArray( $decoded );
		$this->assertSame( self::HOSTILE, $decoded['values'][0]['value'] );
	}

	/**
	 * Gives the HTML of every page that shows a value, as the plugin prints it.
	 *
	 * @param string $name The value's name.
	 * @return list<string>
	 */
	private function placesShowing( string $name ): array {
		Plugin::store()->forget();

		return array(
			$this->open( array( 'tab' => 'values' ) ),
			$this->open(
				array(
					'tab' => 'values',
					's'   => $name,
				)
			),
			$this->open( array( 'edit' => $name ) ),
			$this->open( array( 'tab' => 'history' ) ),
			$this->open(
				array(
					'tab'  => 'history',
					'item' => 'value:' . $name,
				)
			),
			do_shortcode( '[reusable_value name="' . $name . '"]' ),
		);
	}

	/**
	 * Gives the personal data export of a user as one text.
	 *
	 * @param int $user_id The user.
	 */
	private function exportFor( int $user_id ): string {
		$user = get_userdata( $user_id );
		$this->assertNotFalse( $user );
		$list = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$this->assertIsArray( $list );
		$callback = $list['reusable-values']['callback'];
		$this->assertIsCallable( $callback );

		return (string) wp_json_encode( $callback( $user->user_email, 1 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Fails when a page holds the hostile text as markup.
	 *
	 * @param list<string> $pages The HTML of each place.
	 */
	private function assertSafe( array $pages ): void {
		foreach ( $pages as $position => $html ) {
			$this->assertStringNotContainsString( '"><script>alert', $html, "Place {$position} printed the text as markup." );
			$this->assertDoesNotMatchRegularExpression( '/<script[^>]*>\s*alert\(1\)/i', $html, "Place {$position} printed a script." );
			$this->assertStringNotContainsString( '<script>alert(1)', $html, "Place {$position} printed a script." );
		}
	}

	// endregion hostile text

	// region coupon codes

	/**
	 * When a coupon has a code, write should leave the code out of the backup file, and so should the public pages, the shortcode output, the CSV and the personal data export.
	 *
	 * Method under test: {@see \ReusableValues\Backup\Exporter::write()}
	 */
	#[Group( 'woocommerce' )]
	public function test_a_coupons_code_never_leaves_the_store(): void {
		// Arrange.
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'secret-code-xyz' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '15' );
		$coupon->set_status( 'publish' );
		$id = $coupon->save();
		$this->forgetStoreHistory();
		$this->entry( 'coupon', (string) $id, 'amount', '10', '15', 'WooCommerce', $this->people['manager'], 'A manager', '2026-06-01 12:00:00', 'Raised the discount' );
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Offers',
				'post_content' => '<div id="rv-proof">[reusable_coupon_discount id="' . $id . '"]</div>',
			)
		);

		// Act.
		$shortcode = do_shortcode( '[reusable_coupon_discount id="' . $id . '"]' );
		$public    = $this->http( 'GET', (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH ), 'visitor' );
		$backup    = $this->http(
			'POST',
			'/wp-admin/admin.php?page=reusable-values&tab=backup',
			'manager',
			array(
				Page::ACTION_FIELD => 'backup-download',
				'_wpnonce'         => $this->tokenFor( 'manager', 'reusable-values-backup-download' ),
			)
		);
		$csv       = $this->http(
			'GET',
			'/wp-admin/admin.php?' . http_build_query(
				array(
					'page'     => 'reusable-values',
					'tab'      => 'history',
					'rv_csv'   => '1',
					'_wpnonce' => $this->tokenFor( 'manager', HistoryTab::CSV_NONCE ),
				)
			),
			'manager'
		);
		$export    = $this->exportFor( $this->people['manager'] );
		$screens   = array( $this->open( array( 'tab' => 'history' ) ), $this->open( array( 'tab' => 'woocommerce' ) ) );
		// The Store tab labels a coupon with its code on purpose, for people who can manage WooCommerce only (design: "Coupon rows are labeled with the coupon's code, which only people who can manage WooCommerce can see here"), so it is not checked below.

		// Assert. The checks first prove that each answer holds what it should, so an empty answer cannot pass.
		$this->assertSame( '15%', $shortcode );
		$this->assertSame( 200, $public['code'], 'The public page answered ' . $public['code'] . ' and sent the visitor to ' . ( $public['headers']['location'] ?? 'nowhere' ) );
		$this->assertMatchesRegularExpression( '~<div id="rv-proof">\s*(<p>)?15%\s*(</p>)?\s*</div>~', $public['body'], 'The public page did not show the shortcode\'s output where the test page holds it.' );
		$this->assertStringContainsString( 'reusable-values-backup', $backup['body'] );
		$this->assertStringContainsString( 'Raised the discount', $csv['body'] );
		$this->assertStringContainsString( 'Raised the discount', $export );
		$this->assertStringContainsString( 'rv-store', $screens[1] );
		foreach ( array(
			'the shortcode output'     => $shortcode,
			'the public page'          => $public['body'],
			'the backup file'          => $backup['body'],
			'the CSV'                  => $csv['body'],
			'the personal data export' => $export,
			'the History tab'          => $screens[0],
		) as $where => $text ) {
			$this->assertStringNotContainsString( 'secret-code-xyz', strtolower( $text ), "The coupon's code is in {$where}." );
		}
	}

	// endregion coupon codes
}

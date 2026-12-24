<?php
/**
 * Architecture rules, checked as tests so that CI fails when one is broken.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Fitness;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Keeps the pure core pure, WooCommerce in one folder, and every file safe to load.
 */
final class BoundariesTest extends TestCase {

	private const PLUGIN_DIR = __DIR__ . '/../../reusable-values';

	// region core purity

	/**
	 * When every file under src/Core is read, none should call WordPress, use globals or reach outside the core.
	 *
	 * Rule under test: `src/Core` calls no WordPress function and uses no class outside `ReusableValues\Core`,
	 * apart from PHP's own.
	 */
	public function test_the_core_is_pure(): void {
		// Arrange.
		$dir = self::PLUGIN_DIR . '/src/Core';
		if ( ! is_dir( $dir ) ) {
			// The core arrives in a later task; until then there is nothing to check.
			$this->addToAssertionCount( 1 );
			return;
		}
		$files      = self::php_files( $dir );
		$violations = array();

		// Act.
		foreach ( $files as $file ) {
			foreach ( self::core_violations( (string) file_get_contents( $file ) ) as $violation ) {
				$violations[] = basename( $file ) . ': ' . $violation;
			}
		}

		// Assert.
		$this->assertNotEmpty( $files, 'src/Core exists but holds no PHP file, so the check proves nothing.' );
		$this->assertSame( array(), $violations );
	}

	/**
	 * When a snippet breaks the core's rules, the detector should name a violation.
	 *
	 * Rule under test: the detector behind {@see self::test_the_core_is_pure()} really finds violations.
	 *
	 * @param string $code The PHP source to check.
	 */
	#[DataProvider( 'provide_impure_core_code' )]
	public function test_the_core_detector_flags_impure_code( string $code ): void {
		// Arrange & Act.
		$violations = self::core_violations( $code );

		// Assert.
		$this->assertNotSame( array(), $violations );
	}

	/**
	 * When a snippet follows the core's rules, the detector should name nothing.
	 *
	 * Rule under test: the detector behind {@see self::test_the_core_is_pure()} has no false alarms.
	 */
	public function test_the_core_detector_accepts_pure_code(): void {
		// Arrange.
		$code = <<<'PHP'
<?php
namespace ReusableValues\Core;

use ReusableValues\Core\Other;
use InvalidArgumentException;
use Stringable as Text;

final class Fine implements \Stringable {
	public function __construct( private Other $other ) {}
	public static function make(): static { return new static(); }
	public function copy(): self { return new self( $this->other ); }
	public function sibling(): Limits { return new Limits( 1 ); }
	public function nested(): Sub\Limits { return new Sub\Limits( 1 ); }
	public function value( string $in ): string {
		$this->other->go();
		self::helper();
		return \strtolower( trim( $in ) ) . PHP_EOL . \PHP_EOL;
	}
	public function __toString(): string {
		throw new \InvalidArgumentException( 'x' );
	}
	private static function helper(): void {
		$f = static function ( int $a ) use ( &$b ): int { return $a; };
		unset( $f );
		if ( isset( $b ) || empty( $b ) ) { return; }
	}
}
PHP;

		// Act.
		$violations = self::core_violations( $code );

		// Assert.
		$this->assertSame( array(), $violations );
	}

	/**
	 * When a snippet names a class that no one has loaded, the detector should not load it.
	 *
	 * Rule under test: the detector behind {@see self::test_the_core_is_pure()} never autoloads, because a plugin
	 * file that exits when WordPress is missing would end the whole test run with a passing exit code.
	 */
	public function test_the_core_detector_never_autoloads(): void {
		// Arrange.
		$loaded   = array();
		$autoload = static function ( string $class_name ) use ( &$loaded ): void {
			$loaded[] = $class_name;
		};
		spl_autoload_register( $autoload );
		$code = "<?php\nnamespace ReusableValues\\Core;\nuse ReusableValues\\Store\\NeverLoaded;\nfinal class A { function f() { return new \\ReusableValues\\Store\\AlsoNeverLoaded(); } }";

		// Act.
		try {
			$violations = self::core_violations( $code );
		} finally {
			spl_autoload_unregister( $autoload );
		}

		// Assert.
		$this->assertCount( 2, $violations );
		$this->assertSame( array(), $loaded );
	}

	/**
	 * Gives snippets that each break one rule of the core.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_impure_core_code(): array {
		return array(
			'WordPress function'          => array( "<?php\nnamespace ReusableValues\\Core;\nfinal class A { function f() { return esc_html( 'x' ); } }" ),
			'fully qualified WordPress'   => array( "<?php\nnamespace ReusableValues\\Core;\nfinal class A { function f() { return \\wp_json_encode( 1 ); } }" ),
			'the globals array'           => array( "<?php\nnamespace ReusableValues\\Core;\nfinal class A { function f() { return \$GLOBALS['wpdb']; } }" ),
			'the database global'         => array( "<?php\nnamespace ReusableValues\\Core;\nfinal class A { function f() { return \$wpdb; } }" ),
			'a global statement'          => array( "<?php\nnamespace ReusableValues\\Core;\nfinal class A { function f() { global \$x; } }" ),
			'a class from another folder' => array( "<?php\nnamespace ReusableValues\\Core;\nuse ReusableValues\\Store\\Db;\nfinal class A {}" ),
			'a WordPress class'           => array( "<?php\nnamespace ReusableValues\\Core;\nfinal class A { function f() { return new \\WP_Error(); } }" ),
			'an imported function'        => array( "<?php\nnamespace ReusableValues\\Core;\nuse function esc_html;\nfinal class A {}" ),
			'the wrong namespace'         => array( "<?php\nnamespace ReusableValues\\Store;\nfinal class A {}" ),
		);
	}

	// endregion core purity

	// region WooCommerce isolation

	/**
	 * When the plugin files outside src/WooCommerce are read without their comments, none should mention WooCommerce.
	 *
	 * Rule under test: nothing outside `src/WooCommerce/` may call WooCommerce.
	 */
	public function test_only_the_woocommerce_folder_mentions_woocommerce(): void {
		// Arrange.
		$files      = array_filter(
			self::plugin_files(),
			static fn ( string $file ): bool => ! str_contains( str_replace( '\\', '/', $file ), '/src/WooCommerce/' )
		);
		$violations = array();

		// Act.
		foreach ( $files as $file ) {
			$code = '';
			foreach ( PhpToken::tokenize( (string) file_get_contents( $file ) ) as $token ) {
				if ( ! $token->is( array( T_COMMENT, T_DOC_COMMENT ) ) ) {
					$code .= $token->text;
				}
			}
			if ( preg_match( '/\bwc_\w+\s*\(|\bWC_\w+|\bWC\s*\(|\bwoocommerce_\w+|manage_woocommerce/', $code, $match ) ) {
				$violations[] = basename( $file ) . ': ' . $match[0];
			}
		}

		// Assert.
		$this->assertContains( 'Plugin.php', array_map( 'basename', $files ), 'The check did not reach src/Plugin.php.' );
		$this->assertSame( array(), $violations );
	}

	// endregion WooCommerce isolation

	// region file headers

	/**
	 * When every plugin PHP file is read, each should declare strict types, and each outside the core should also stop direct access.
	 *
	 * Rule under test: every file declares `strict_types=1`; files WordPress could reach directly start with
	 * `defined( 'ABSPATH' ) || exit;` after the declare line and the namespace line.
	 */
	public function test_every_file_declares_strict_types_and_blocks_direct_access(): void {
		// Arrange.
		$files      = self::plugin_files();
		$violations = array();

		// Act.
		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file );
			if ( ! preg_match( '/^<\?php\s*(?:\/\*.*?\*\/\s*)*declare\(\s*strict_types\s*=\s*1\s*\)\s*;/s', $code ) ) {
				$violations[] = basename( $file ) . ': no strict_types declaration first';
				continue;
			}
			$in_core = str_contains( str_replace( '\\', '/', $file ), '/src/Core/' );
			$guard   = '/declare\(\s*strict_types\s*=\s*1\s*\)\s*;\s*(?:namespace\s+[\w\\\\]+\s*;\s*)?(?:\/\*.*?\*\/\s*)*defined\(\s*\'ABSPATH\'\s*\)\s*\|\|\s*exit\s*;/s';
			if ( ! $in_core && ! preg_match( $guard, $code ) ) {
				$violations[] = basename( $file ) . ': no ABSPATH guard after the declare and namespace lines';
			}
		}

		// Assert.
		$this->assertNotEmpty( $files );
		$this->assertSame( array(), $violations );
	}

	// endregion file headers

	/**
	 * Lists the plugin's own PHP files: the ones in its root folder and everything under src.
	 *
	 * @return list<string>
	 */
	private static function plugin_files(): array {
		$root = glob( self::PLUGIN_DIR . '/*.php' );

		return array_merge( false === $root ? array() : $root, self::php_files( self::PLUGIN_DIR . '/src' ) );
	}

	/**
	 * Lists the PHP files under a folder, sorted.
	 *
	 * @param string $dir The folder to search.
	 * @return list<string>
	 */
	private static function php_files( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$files    = array();
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $iterator as $item ) {
			if ( $item->isFile() && 'php' === $item->getExtension() ) {
				$files[] = $item->getPathname();
			}
		}
		sort( $files );
		return $files;
	}

	/**
	 * Finds what breaks the core's rules in one file's source.
	 *
	 * @param string $code The PHP source.
	 * @return list<string> One line per violation; empty when the code is pure.
	 */
	private static function core_violations( string $code ): array {
		$internal_functions = array_flip( get_defined_functions()['internal'] );
		$tokens             = array_values(
			array_filter(
				PhpToken::tokenize( $code ),
				static fn ( PhpToken $token ): bool => ! $token->isIgnorable()
			)
		);
		$names              = array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED );
		$not_calls          = array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION );
		$violations         = array();
		$depth              = 0;
		$count              = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			$next  = $tokens[ $i + 1 ] ?? null;
			$prev  = $tokens[ $i - 1 ] ?? null;
			$where = 'line ' . $token->line . ': ';

			if ( $token->is( array( '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) {
				++$depth;
			} elseif ( $token->is( '}' ) ) {
				--$depth;
			}

			if ( $token->is( T_VARIABLE ) && '$wpdb' === $token->text ) {
				$violations[] = $where . 'uses $wpdb';
			} elseif ( $token->is( T_VARIABLE ) && '$GLOBALS' === $token->text ) {
				$violations[] = $where . 'uses $GLOBALS';
			} elseif ( $token->is( T_GLOBAL ) ) {
				$violations[] = $where . 'uses global';
			} elseif ( $token->is( T_NAMESPACE ) && null !== $next && $next->is( $names ) ) {
				if ( 'ReusableValues\Core' !== $next->text && ! str_starts_with( $next->text, 'ReusableValues\Core\\' ) ) {
					$violations[] = $where . 'namespace ' . $next->text . ' is outside ReusableValues\Core';
				}
			} elseif ( $token->is( T_USE ) && 0 === $depth && null !== $next && ! $next->is( '(' ) ) {
				$mode     = $next->is( T_FUNCTION ) ? 'function' : ( $next->is( T_CONST ) ? 'const' : 'class' );
				$after_as = false;
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$part = $tokens[ $j ];
					if ( $part->is( ';' ) ) {
						break;
					}
					if ( $part->is( '{' ) ) {
						$violations[] = $where . 'group use is not checked, so it is not allowed';
					} elseif ( $part->is( T_AS ) ) {
						$after_as = true;
					} elseif ( $part->is( ',' ) ) {
						$after_as = false;
					} elseif ( ! $after_as && $part->is( $names ) && ! self::core_allows( $part->text, $mode, $internal_functions ) ) {
						$violations[] = $where . 'imports ' . $part->text;
					}
				}
			} elseif ( $token->is( $names ) && null !== $prev && $prev->is( T_NEW ) ) {
				// An unqualified or relative name after `new` is `self`, a sibling or an import, so it
				// stays inside the namespace and imports are checked above. Only `\Name` can escape.
				if ( $token->is( T_NAME_FULLY_QUALIFIED ) && ! self::core_allows( $token->text, 'class', $internal_functions ) ) {
					$violations[] = $where . 'creates ' . $token->text;
				}
			} elseif ( $token->is( $names ) && null !== $next && $next->is( '(' ) ) {
				$is_declaration = null !== $prev && ( $prev->is( $not_calls ) || ( $prev->is( '&' ) && ( $tokens[ $i - 2 ] ?? null )?->is( T_FUNCTION ) ) );
				if ( ! $is_declaration && ! self::core_allows( $token->text, 'call', $internal_functions, $token->is( T_NAME_QUALIFIED ) ) ) {
					$violations[] = $where . 'calls ' . $token->text . '()';
				}
			} elseif ( $token->is( T_NAME_FULLY_QUALIFIED ) && ! self::core_allows( $token->text, 'class', $internal_functions ) ) {
				$violations[] = $where . 'uses ' . $token->text;
			}
		}

		return $violations;
	}

	/**
	 * Tells whether the core may use a name.
	 *
	 * @param string            $name               The name as written.
	 * @param string            $kind               `class`, `function`, `const` or `call`.
	 * @param array<string,int> $internal_functions PHP's own function names, as keys.
	 * @param bool              $relative           Whether a call name has a namespace part but no leading backslash.
	 */
	private static function core_allows( string $name, string $kind, array $internal_functions, bool $relative = false ): bool {
		$name = ltrim( $name, '\\' );
		if ( str_starts_with( $name, 'ReusableValues\Core\\' ) ) {
			return 'call' !== $kind;
		}
		if ( $relative ) {
			return false;
		}
		if ( 'function' === $kind || 'call' === $kind ) {
			return isset( $internal_functions[ strtolower( $name ) ] );
		}
		if ( 'const' === $kind ) {
			return defined( $name );
		}
		if ( defined( $name ) ) {
			return true;
		}
		// Never autoload: loading a plugin class runs its file, and a file that calls exit() would end the whole
		// test run silently. PHP's own classes are all declared at startup, so this finds every one of them.
		if ( class_exists( $name, false ) || interface_exists( $name, false ) || enum_exists( $name, false ) ) {
			return ( new ReflectionClass( $name ) )->isInternal();
		}
		return false;
	}
}

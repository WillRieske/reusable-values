<?php
/**
 * Tests for reading registered and stored values from code.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Registry;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\ChangeLog;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Plugin;
use ReusableValues\Registry\Reader;
use ReusableValues\Registry\Registry;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

// The tests point the error log at a temporary file and put it back.
// phpcs:disable WordPress.PHP.IniSet.Risky, WordPress.DB.DirectDatabaseQuery

/**
 * Checks what a read gives for every state a value can be in, and that a problem is logged once.
 */
final class ReaderTest extends IntegrationTestCase {

	use RegistersValues;

	/**
	 * The store.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The registry.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * The reader under test.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Whoever saves values.
	 *
	 * @var Actor
	 */
	private Actor $actor;

	/**
	 * Builds the objects, makes sure the tables exist and starts listening for developer warnings.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$db             = new Db( $wpdb );
		$history        = new History( $db, new ChangeLog() );
		$validator      = new Validator( new WpHtmlCleaner() );
		$this->store    = new ValueStore( $db, $history, new Schema( $db ), $validator );
		$this->registry = new Registry( $this->store, $validator );
		$this->reader   = new Reader( $this->store, $history, $this->registry, $validator );
		$this->actor    = new Actor( 7, 'Pat Example', Route::Admin );
		$this->listenForWarnings();
	}

	/**
	 * Puts the tables back, empties the plugin's own registry and stops listening.
	 */
	protected function tearDown(): void {
		$this->stopListening();
		Plugin::registry()->clear();
		$this->installTables();
		parent::tearDown();
	}

	// region native

	/**
	 * When a value of each type is stored, native should give its PHP form.
	 *
	 * Method under test: {@see Reader::native()}
	 *
	 * @param Type                $type     The type.
	 * @param string|list<string> $input The text as typed.
	 * @param mixed               $expected The PHP value.
	 */
	#[DataProvider( 'everyType' )]
	public function test_native_gives_every_types_php_value( Type $type, string|array $input, mixed $expected ): void {
		// Arrange.
		$this->save( 'a-value', $type, $input );

		// Act.
		$value = $this->reader->native( 'a-value' );

		// Assert.
		$this->assertSame( $expected, $value );
	}

	/**
	 * Gives one value of each type and what a read must return for it.
	 *
	 * @return array<string, array{0: Type, 1: string|list<string>, 2: mixed}>
	 */
	public static function everyType(): array {
		return array(
			'a whole number' => array( Type::WholeNumber, '42', 42 ),
			'a negative one' => array( Type::WholeNumber, '-7', -7 ),
			'a range'        => array( Type::NumberRange, array( '8', '10' ), array( 8, 10 ) ),
			'short text'     => array( Type::ShortText, 'Hello', 'Hello' ),
			'formatted text' => array( Type::FormattedText, '<strong>Hi</strong>', '<strong>Hi</strong>' ),
			'an email'       => array( Type::Email, 'office@example.com', 'office@example.com' ),
			'a web link'     => array( Type::WebLink, 'https://example.com/page', 'https://example.com/page' ),
		);
	}

	/**
	 * When the public function reads a stored value, it should give its PHP form through the plugin's reader.
	 *
	 * Method under test: {@see reusable_values_get()}
	 */
	public function test_the_public_function_reads_through_the_plugins_reader(): void {
		// Arrange.
		$limits  = Limits::fromArray( Type::WholeNumber, array() );
		$created = Plugin::store()->create( new Draft( 'processing-days', Type::WholeNumber, '12', $limits, 'Processing days', 'How long.' ), $this->actor );
		$this->assertTrue( $created->saved );

		// Act.
		$value = reusable_values_get( 'processing-days' );

		// Assert.
		$this->assertSame( 12, $value );
	}

	/**
	 * When the public function is called after the registry opened, it should give no developer warning.
	 *
	 * Method under test: {@see reusable_values_get()}
	 */
	public function test_the_public_function_does_not_warn_once_the_registry_has_opened(): void {
		// Arrange.
		$this->assertTrue( Plugin::registry()->hasOpened(), 'The test site should have run the init action.' );

		// Act.
		$value = reusable_values_get( 'no-such-value' );

		// Assert.
		$this->assertNull( $value );
		$this->assertSame( array(), $this->wrong );
	}

	/**
	 * When the public function is called before the registry opened, it should warn the developer and still give what it gives today.
	 *
	 * Method under test: {@see reusable_values_get()}
	 */
	public function test_the_public_function_warns_before_the_registry_opens(): void {
		// Arrange.
		$limits  = Limits::fromArray( Type::WholeNumber, array() );
		$created = Plugin::store()->create( new Draft( 'processing-days', Type::WholeNumber, '12', $limits, 'Processing days', 'How long.' ), $this->actor );
		$this->assertTrue( $created->saved );
		$flag = new \ReflectionProperty( Registry::class, 'opened' );
		$flag->setValue( Plugin::registry(), false );

		// Act.
		try {
			$value = reusable_values_get( 'processing-days' );
		} finally {
			$flag->setValue( Plugin::registry(), true );
		}

		// Assert.
		$this->assertSame( 12, $value );
		$this->assertSame( array( 'reusable_values_get' ), $this->wrong );
	}

	// endregion native

	// region stored

	/**
	 * When a name is neither registered nor stored, stored should give null.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_an_unknown_name_gives_null(): void {
		// Arrange. Nothing is registered or stored.

		// Act.
		$value = $this->reader->stored( 'unknown' );

		// Assert.
		$this->assertNull( $value );
		$this->assertNull( $this->reader->native( 'unknown' ) );
		$this->assertSame( array(), $this->reader->problems() );
	}

	/**
	 * When a value is registered but not yet created, stored should give the default with no log and no problem.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_registered_value_not_yet_created_gives_the_default_quietly(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$lines = array();
		$value = $this->capturingLog(
			function () {
				return $this->reader->stored( 'processing-days' );
			},
			$lines
		);

		// Assert.
		$this->assertSame( '10', $value?->stored );
		$this->assertSame( Type::WholeNumber, $value->type );
		$this->assertSame( array(), $lines );
		$this->assertSame( array(), $this->reader->problems() );
		$this->assertSame( 10, $this->reader->native( 'processing-days' ) );
	}

	/**
	 * When the stored value is usable, stored should give it with the type and the limits that judged it.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_usable_stored_value_wins_over_the_default(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );
		$this->save(
			'processing-days',
			Type::WholeNumber,
			'20',
			array(
				'min' => 0,
				'max' => 100,
			)
		);

		// Act.
		$value = $this->reader->stored( 'processing-days' );

		// Assert.
		$this->assertSame( '20', $value?->stored );
		$this->assertSame( 100, $value->limits->max );
		$this->assertSame( array(), $this->reader->problems() );
	}

	/**
	 * When the stored value breaks the code's tighter limits, stored should give the default, log once per request and report it as damaged.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_value_outside_the_codes_limits_gives_the_default_and_logs_once(): void {
		// Arrange.
		$this->save( 'processing-days', Type::WholeNumber, '50' );
		$this->registerInInit( $this->registry, 'processing-days', $this->settings( array( 'max' => 30 ) ) );

		// Act.
		$lines  = array();
		$values = $this->capturingLog(
			fn() => array( $this->reader->stored( 'processing-days' ), $this->reader->stored( 'processing-days' ) ),
			$lines
		);

		// Assert.
		$this->assertSame( '10', $values[0]?->stored );
		$this->assertSame( '10', $values[1]?->stored );
		$this->assertSame( array( 'processing-days' => 'damaged' ), $this->reader->problems() );
		$this->assertCount( 1, $lines );
		$this->assertSame(
			array(
				'event'   => 'value_unusable',
				'name'    => 'processing-days',
				'problem' => 'damaged',
			),
			$lines[0]
		);
	}

	/**
	 * When the stored value has another type than the registration, stored should give the default and report a type mismatch.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_value_of_another_type_gives_the_default(): void {
		// Arrange.
		$this->save( 'processing-days', Type::ShortText, 'ten' );
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$lines = array();
		$value = $this->capturingLog( fn() => $this->reader->stored( 'processing-days' ), $lines );

		// Assert.
		$this->assertSame( '10', $value?->stored );
		$this->assertSame( Type::WholeNumber, $value->type );
		$this->assertSame( array( 'processing-days' => 'type_mismatch' ), $this->reader->problems() );
		$this->assertSame( 'type_mismatch', $lines[0]['problem'] ?? null );
	}

	/**
	 * When an unregistered stored value is damaged, stored should give null and report it.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_damaged_unregistered_value_gives_null(): void {
		// Arrange.
		global $wpdb;
		$this->save( 'processing-days', Type::WholeNumber, '12' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => 'twelve' ), array( 'name' => 'processing-days' ) );
		$this->store->forget();

		// Act.
		$lines = array();
		$value = $this->capturingLog( fn() => $this->reader->stored( 'processing-days' ), $lines );

		// Assert.
		$this->assertNull( $value );
		$this->assertSame( array( 'processing-days' => 'damaged' ), $this->reader->problems() );
	}

	/**
	 * When a registered value's row was removed directly, stored should give the default and report it as missing.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_row_removed_directly_gives_the_default_and_is_missing(): void {
		// Arrange.
		global $wpdb;
		$this->save( 'processing-days', Type::WholeNumber, '20' );
		$wpdb->delete( $wpdb->prefix . 'reusable_values', array( 'name' => 'processing-days' ) );
		$this->store->forget();
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$lines = array();
		$value = $this->capturingLog( fn() => $this->reader->stored( 'processing-days' ), $lines );

		// Assert.
		$this->assertSame( '10', $value?->stored );
		$this->assertSame( array( 'processing-days' => 'missing' ), $this->reader->problems() );
		$this->assertSame( 'missing', $lines[0]['problem'] ?? null );
	}

	/**
	 * When the values table cannot be read but the history can, stored and findProblems should give the default, report no missing row and log only the failed read.
	 *
	 * Method under test: {@see Reader::stored()}, {@see Reader::findProblems()}
	 */
	public function test_a_failed_read_of_the_values_is_not_a_missing_row(): void {
		// Arrange.
		$this->save( 'processing-days', Type::WholeNumber, '20' );
		$this->store->forget();
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );
		$table  = ( new Db( $GLOBALS['wpdb'] ) )->table( 'values' );
		$refuse = static function ( mixed $query ) use ( $table ): mixed {
			if ( is_string( $query ) && 1 === preg_match( '/^\s*SELECT .* FROM `' . preg_quote( $table, '/' ) . '`/s', $query ) ) {
				return 'SELECT * FROM rv_no_such_table';
			}
			return $query;
		};
		add_filter( 'query', $refuse );

		// Act.
		$events = array();
		try {
			$results = $this->loggedEvents(
				fn(): array => array(
					$this->reader->stored( 'processing-days' ),
					$this->reader->stored( 'processing-days' ),
					$this->reader->findProblems(),
				),
				$events
			);
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Assert.
		$this->assertSame( '10', $results[0]?->stored );
		$this->assertSame( array(), $results[2] );
		$this->assertSame( array(), $this->reader->problems() );
		$this->assertSame( array( 'read_failed' ), array_column( $events, 'event' ), 'One line for the failed read, none for a row that was never found missing.' );
	}

	/**
	 * When a registered value was deleted through the plugin, stored should give the default with no problem.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_value_deleted_through_the_plugin_gives_the_default_quietly(): void {
		// Arrange.
		$created = $this->save( 'processing-days', Type::WholeNumber, '20' );
		$deleted = $this->store->delete( 'processing-days', $created->version, static fn(): array => array(), $this->actor );
		$this->assertTrue( $deleted->saved );
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$lines = array();
		$value = $this->capturingLog( fn() => $this->reader->stored( 'processing-days' ), $lines );

		// Assert.
		$this->assertSame( '10', $value?->stored );
		$this->assertSame( array(), $this->reader->problems() );
		$this->assertSame( array(), $lines );
	}

	/**
	 * When the plugin's tables are gone, stored should give the defaults and raise no error.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_missing_tables_give_defaults_without_an_error(): void {
		// Arrange.
		global $wpdb;
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );
		foreach ( array( 'reusable_values', 'reusable_values_history', 'reusable_values_items' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
		}

		// Act.
		$lines = array();
		ob_start();
		$value   = $this->capturingLog( fn() => $this->reader->stored( 'processing-days' ), $lines );
		$unknown = $this->reader->stored( 'unknown' );
		$printed = (string) ob_get_clean();

		// Assert.
		$this->assertSame( '10', $value?->stored );
		$this->assertNull( $unknown );
		$this->assertSame( '', $printed );
		$this->assertSame( array(), $this->reader->problems() );
	}

	/**
	 * When a value is updated in the same request, the next stored call should give the new value.
	 *
	 * Method under test: {@see Reader::stored()}
	 */
	public function test_a_read_after_an_update_gives_the_new_value(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );
		$created = $this->save( 'processing-days', Type::WholeNumber, '10' );
		$before  = $this->reader->stored( 'processing-days' )?->stored;
		$limits  = Limits::fromArray( Type::WholeNumber, array() );

		// Act.
		$updated = $this->store->update( new Draft( 'processing-days', Type::WholeNumber, '20', $limits, 'Processing days', 'How long.' ), $created->version, $this->actor );
		$after   = $this->reader->stored( 'processing-days' )?->stored;

		// Assert.
		$this->assertTrue( $updated->saved );
		$this->assertSame( '10', $before );
		$this->assertSame( '20', $after );
	}

	// endregion stored

	// region findProblems

	/**
	 * When a value is damaged, another is of the wrong type and a third was removed directly, findProblems should name all three and log nothing.
	 *
	 * Method under test: {@see Reader::findProblems()}
	 */
	public function test_find_problems_names_each_problem_and_logs_nothing(): void {
		// Arrange.
		global $wpdb;
		$this->save( 'damaged-one', Type::WholeNumber, '12' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => 'twelve' ), array( 'name' => 'damaged-one' ) );
		$this->save( 'wrong-type', Type::ShortText, 'ten' );
		$this->save( 'gone', Type::WholeNumber, '20' );
		$wpdb->delete( $wpdb->prefix . 'reusable_values', array( 'name' => 'gone' ) );
		$this->store->forget();
		$this->registerInInit( $this->registry, 'wrong-type', $this->settings() );
		$this->registerInInit( $this->registry, 'gone', $this->settings() );

		// Act.
		$lines    = array();
		$problems = $this->capturingLog( fn() => $this->reader->findProblems(), $lines );

		// Assert.
		$this->assertSame(
			array(
				'damaged-one' => 'damaged',
				'wrong-type'  => 'type_mismatch',
				'gone'        => 'missing',
			),
			$problems
		);
		$this->assertSame( array(), $lines, 'Nothing is logged.' );
		$this->assertSame( array(), $this->reader->problems(), 'Nothing is kept either.' );
	}

	/**
	 * When every value is usable, findProblems should give an empty list.
	 *
	 * Method under test: {@see Reader::findProblems()}
	 */
	public function test_find_problems_is_empty_when_all_is_well(): void {
		// Arrange.
		$this->save( 'processing-days', Type::WholeNumber, '12' );

		// Act & Assert.
		$this->assertSame( array(), $this->reader->findProblems() );
	}

	// endregion findProblems

	/**
	 * Saves a value through the store.
	 *
	 * @param string               $name   The name.
	 * @param Type                 $type   The type.
	 * @param string|list<string>  $input  The text as typed.
	 * @param array<string, mixed> $limits The limits.
	 */
	private function save( string $name, Type $type, string|array $input, array $limits = array() ): \ReusableValues\Store\StoredValue {
		return $this->createValue( $name, $type, $input, 'Label', $limits, 'Description.', $this->store, $this->actor );
	}

	/**
	 * Runs code while the error log goes to a file, and decodes this plugin's lines.
	 *
	 * @template T
	 * @param callable(): T      $work  The code.
	 * @param list<array<mixed>> $lines Filled with the decoded context of each line.
	 * @return T What the code returned.
	 */
	private function capturingLog( callable $work, array &$lines ): mixed {
		$file     = (string) tempnam( sys_get_temp_dir(), 'rvlog' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );
		try {
			$result = $work();
		} finally {
			ini_set( 'error_log', $previous );
		}
		$lines = array();
		foreach ( explode( "\n", (string) file_get_contents( $file ) ) as $line ) {
			if ( 1 === preg_match( '/reusable_values (\{.*\})$/', $line, $found ) ) {
				$decoded = json_decode( $found[1], true );
				// Failed reads while the tables are gone are expected, and only value problems matter here.
				if ( is_array( $decoded ) && 'value_unusable' === ( $decoded['event'] ?? '' ) ) {
					$lines[] = $decoded;
				}
			}
		}
		unlink( $file );

		return $result;
	}
}

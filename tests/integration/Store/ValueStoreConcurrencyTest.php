<?php
/**
 * Tests for the value store with several requests at the same moment.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Store;

use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

/**
 * Starts separate processes that begin together, and checks that exactly one of them wins.
 */
final class ValueStoreConcurrencyTest extends IntegrationTestCase {

	/**
	 * How many times each race is run.
	 */
	private const ROUNDS = 3;

	/**
	 * The database.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * The history.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * The store.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * Builds the objects and makes sure the tables exist.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$this->db      = new Db( $wpdb );
		$this->history = new History( $this->db, new ChangeLog() );
		$this->store   = new ValueStore( $this->db, $this->history, new Schema( $this->db ), new Validator( new WpHtmlCleaner() ) );
	}

	// region update

	/**
	 * When six requests save different values at one version, update should save one and refuse five with changed_since.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_six_saves_at_one_version_give_one_winner(): void {
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			// Arrange.
			$name = "phone{$round}";
			$this->create( $name, Type::ShortText, 'start' );
			$version = $this->store->find( $name )->version ?? 0;
			$calls   = array();
			for ( $i = 0; $i < 6; $i++ ) {
				$calls[] = array( 'update', $name, 'short-text', "value {$i}", (string) $version );
			}

			// Act.
			$results = $this->race( 'save-value.php', $calls );

			// Assert.
			$this->assertSame(
				array(
					'changed_since' => 5,
					'saved'         => 1,
				),
				$this->tally( $results ),
				"Round {$round}: " . implode( ' | ', $results )
			);
			$this->assertCount( 6, $this->entriesOf( $name ), 'Five from the create and one value entry from the winner.' );
		}
	}

	/**
	 * When two requests save values that contain each other, update should save exactly one.
	 *
	 * Method under test: {@see ValueStore::update()}
	 */
	public function test_two_values_made_to_contain_each_other_give_one_winner(): void {
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			// Arrange.
			$this->create( "a{$round}", Type::FormattedText, 'plain' );
			$this->create( "b{$round}", Type::FormattedText, 'plain' );
			$calls = array(
				array( 'update', "a{$round}", 'formatted-text', "See [reusable_value name=\"b{$round}\"]", (string) ( $this->store->find( "a{$round}" )->version ?? 0 ) ),
				array( 'update', "b{$round}", 'formatted-text', "See [reusable_value name=\"a{$round}\"]", (string) ( $this->store->find( "b{$round}" )->version ?? 0 ) ),
			);

			// Act.
			$results = $this->race( 'save-value.php', $calls );

			// Assert.
			$this->assertSame(
				array(
					'loop'  => 1,
					'saved' => 1,
				),
				$this->tally( $results ),
				"Round {$round}: " . implode( ' | ', $results )
			);
		}
	}

	// endregion update

	// region recordOutsideChanges

	/**
	 * When six requests check at once after one direct edit, recordOutsideChanges should record one entry in all.
	 *
	 * Method under test: {@see ValueStore::recordOutsideChanges()}
	 */
	public function test_six_checks_after_one_direct_edit_give_one_entry(): void {
		global $wpdb;
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			// Arrange.
			$name = "phone{$round}";
			$this->create( $name, Type::ShortText, 'start' );
			$wpdb->update( $this->db->table( 'values' ), array( 'value' => "direct {$round}" ), array( 'name' => $name ) );
			$calls = array_fill( 0, 6, array() );

			// Act.
			$results = $this->race( 'check-values.php', $calls );

			// Assert.
			$this->assertSame(
				array(
					'recorded 0' => 5,
					'recorded 1' => 1,
				),
				$this->tally( $results ),
				"Round {$round}: " . implode( ' | ', $results )
			);
			$outside = $this->history->page( new HistoryQuery( array( 'value' ), $name, array( ChangeType::OutsideChange ) ), 50 );
			$this->assertCount( 1, $outside );
		}
	}

	// endregion recordOutsideChanges

	/**
	 * Creates a value with the standard limits.
	 *
	 * @param string $name  The name.
	 * @param Type   $type  The type.
	 * @param string $value The value.
	 */
	private function create( string $name, Type $type, string $value ): void {
		$draft   = new Draft( $name, $type, $value, Limits::fromArray( $type, array() ), 'Label ' . $name, 'Description.' );
		$outcome = $this->store->create( $draft, new Actor( 1, 'Test', Route::Code ) );
		$this->assertTrue( $outcome->saved );
	}

	/**
	 * Starts one script for each list of arguments, lets them all go together and gives the last line each printed.
	 *
	 * @param string             $script The script's file name.
	 * @param list<list<string>> $calls  The arguments of each process.
	 * @return list<string> The result line of each process.
	 */
	private function race( string $script, array $calls ): array {
		$start   = sys_get_temp_dir() . '/rv-start-' . bin2hex( random_bytes( 6 ) );
		$handles = array();
		foreach ( $calls as $args ) {
			$handles[] = $this->startWp( $script, $args, array( 'START_FILE' => $start ) );
		}
		foreach ( $handles as $handle ) {
			$this->waitForLine( $handle, 'ready' );
		}
		$this->release( $start );
		$results = array();
		foreach ( $handles as $handle ) {
			$output    = $this->finishWp( $handle );
			$lines     = array_values( array_filter( explode( "\n", $output ), static fn( string $line ): bool => 'ready' !== $line && '' !== $line ) );
			$results[] = $lines[ count( $lines ) - 1 ] ?? ( 'no output: ' . $this->errorsOf( $handle ) );
		}
		return $results;
	}

	/**
	 * Counts the results, dropping the word "result" and sorting by the text.
	 *
	 * @param list<string> $results The result lines.
	 * @return array<string,int>
	 */
	private function tally( array $results ): array {
		$counts = array_count_values( array_map( static fn( string $line ): string => preg_replace( '/^result /', '', $line ) ?? $line, $results ) );
		ksort( $counts );
		return $counts;
	}

	/**
	 * Gives every entry of a value.
	 *
	 * @param string $name The value.
	 * @return list<\ReusableValues\Store\HistoryEntry>
	 */
	private function entriesOf( string $name ): array {
		return $this->history->page( new HistoryQuery( array( 'value' ), $name ), 500 );
	}
}

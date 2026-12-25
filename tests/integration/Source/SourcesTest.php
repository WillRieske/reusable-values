<?php
/**
 * Tests for the list of sources.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Source;

use ReusableValues\Source\Item;
use ReusableValues\Source\Source;
use ReusableValues\Source\Sources;
use ReusableValues\Store\ItemKey;
use ReusableValues\Tests\Integration\IntegrationTestCase;

/**
 * Checks that the list finds the owner of a history source and hides what a person may not see.
 */
final class SourcesTest extends IntegrationTestCase {

	// region owning

	/**
	 * When a history source belongs to a source, owning should give that source, and null for an unknown one.
	 *
	 * Method under test: {@see Sources::owning()}
	 */
	public function test_owning_finds_the_source_that_lists_the_id(): void {
		// Arrange.
		$values = $this->fake( array( 'value' ), true );
		$woo    = $this->fake( array( 'product', 'variation', 'coupon' ), true );
		$list   = new Sources( $values, $woo );

		// Act & Assert.
		$this->assertSame( $values, $list->owning( 'value' ) );
		$this->assertSame( $woo, $list->owning( 'coupon' ) );
		$this->assertSame( $woo, $list->owning( 'variation' ) );
		$this->assertNull( $list->owning( 'order' ) );
	}

	// endregion owning

	// region all and visible

	/**
	 * When sources are added, all should give them in the order they were added.
	 *
	 * Method under test: {@see Sources::all()}
	 */
	public function test_all_keeps_the_order(): void {
		// Arrange.
		$first  = $this->fake( array( 'a' ), true );
		$second = $this->fake( array( 'b' ), false );

		// Act.
		$all = ( new Sources( $first, $second ) )->all();

		// Assert.
		$this->assertSame( array( $first, $second ), $all );
	}

	/**
	 * When one source is hidden from the person, visible should leave it out.
	 *
	 * Method under test: {@see Sources::visible()}
	 */
	public function test_visible_leaves_out_what_the_person_may_not_see(): void {
		// Arrange.
		$shown  = $this->fake( array( 'a' ), true );
		$hidden = $this->fake( array( 'b' ), false );

		// Act.
		$visible = ( new Sources( $hidden, $shown ) )->visible();

		// Assert.
		$this->assertSame( array( $shown ), $visible );
	}

	/**
	 * When no source is given, the list should be empty.
	 *
	 * Method under test: {@see Sources::visible()}
	 */
	public function test_an_empty_list_has_nothing_to_show(): void {
		// Arrange & Act.
		$list = new Sources();

		// Assert.
		$this->assertSame( array(), $list->all() );
		$this->assertSame( array(), $list->visible() );
		$this->assertNull( $list->owning( 'value' ) );
	}

	// endregion all and visible

	/**
	 * Makes a source that owns some history sources and is visible or not.
	 *
	 * @param list<string> $ids     The history sources.
	 * @param bool         $visible Whether the current person may see it.
	 */
	private function fake( array $ids, bool $visible ): Source {
		return new class( $ids, $visible ) implements Source {
			/**
			 * Creates the fake.
			 *
			 * @param list<string> $ids     The history sources.
			 * @param bool         $visible Whether it is visible.
			 */
			public function __construct( private readonly array $ids, private readonly bool $visible ) {
			}

			/**
			 * Gives the history sources.
			 *
			 * @return list<string>
			 */
			public function ids(): array {
				return $this->ids;
			}

			/**
			 * Gives a title.
			 */
			public function title(): string {
				return 'Fake';
			}

			/**
			 * Tells whether it is visible.
			 */
			public function isVisible(): bool {
				return $this->visible;
			}

			/**
			 * Gives no items.
			 *
			 * @param int    $afterId Unused.
			 * @param int    $limit   Unused.
			 * @param string $search  Unused.
			 * @return list<Item>
			 */
			public function items( int $afterId, int $limit, string $search = '' ): array {
				return array();
			}

			/**
			 * Gives no item.
			 *
			 * @param ItemKey $key Unused.
			 */
			public function item( ItemKey $key ): ?Item {
				return null;
			}

			/**
			 * Gives no titles.
			 *
			 * @param list<ItemKey> $keys Unused.
			 * @return array<string,string>
			 */
			public function titles( array $keys ): array {
				return array();
			}

			/**
			 * Reads nothing.
			 *
			 * @param list<ItemKey> $keys Unused.
			 * @return array<string,array<string,?string>>
			 */
			public function read( array $keys ): array {
				return array();
			}

			/**
			 * Gives the field's name.
			 *
			 * @param string $field The field.
			 */
			public function fieldLabel( string $field ): string {
				return $field;
			}

			/**
			 * Gives the value.
			 *
			 * @param ItemKey $key   Unused.
			 * @param string  $field Unused.
			 * @param string  $value The value.
			 */
			public function display( ItemKey $key, string $field, string $value ): string {
				return $value;
			}

			/**
			 * Gives no address.
			 *
			 * @param ItemKey $key Unused.
			 */
			public function editUrl( ItemKey $key ): ?string {
				return null;
			}
		};
	}
}

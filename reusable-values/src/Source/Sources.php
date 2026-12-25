<?php
/**
 * The sources the plugin tracks.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Source;

defined( 'ABSPATH' ) || exit;

/**
 * The list of sources, in the order they were added.
 */
final class Sources {

	/**
	 * The sources.
	 *
	 * @var list<Source>
	 */
	private array $sources;

	/**
	 * Creates the list.
	 *
	 * @param Source ...$sources The sources.
	 */
	public function __construct( Source ...$sources ) {
		$this->sources = array_values( $sources );
	}

	/**
	 * Gives every source.
	 *
	 * @return list<Source>
	 */
	public function all(): array {
		return $this->sources;
	}

	/**
	 * Gives the source that owns a history source such as `coupon`, or null when none does.
	 *
	 * @param string $historySource The history's source column.
	 */
	public function owning( string $historySource ): ?Source {
		foreach ( $this->sources as $source ) {
			if ( in_array( $historySource, $source->ids(), true ) ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * Gives the sources the current person may see.
	 *
	 * @return list<Source>
	 */
	public function visible(): array {
		return array_values( array_filter( $this->sources, static fn( Source $source ): bool => $source->isVisible() ) );
	}
}

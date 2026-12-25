<?php
/**
 * Collects the changes of a request and announces them once.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Store\Change;

/**
 * Holds the changes saved during the request until its end.
 */
final class ChangeLog {

	/**
	 * The changes saved so far.
	 *
	 * @var list<Change>
	 */
	private array $changes = array();

	/**
	 * Adds changes that were saved.
	 *
	 * @param Change ...$changes The changes.
	 */
	public function add( Change ...$changes ): void {
		array_push( $this->changes, ...$changes );
	}

	/**
	 * Fires `reusable_values_changed` once with every change added so far, if there are any, and forgets them.
	 *
	 * Each change is an array with the keys source, item, field, old, new and change_type.
	 */
	public function announce(): void {
		if ( array() === $this->changes ) {
			return;
		}
		$list = array();
		foreach ( $this->changes as $change ) {
			$list[] = array(
				'source'      => $change->item->source,
				'item'        => $change->item->item,
				'field'       => $change->field,
				'old'         => $change->old,
				'new'         => $change->new,
				'change_type' => $change->type->value,
			);
		}
		$this->changes = array();
		do_action( 'reusable_values_changed', $list );
	}
}

<?php
/**
 * Creates and updates the stored copies of registered values.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Registry;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Validation;
use ReusableValues\Core\Validator;
use ReusableValues\Store\Actor;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;

/**
 * Brings the store in line with the code. Only an admin request may run it.
 */
final class Sync {

	/**
	 * The code for each registration that could not be saved, by name.
	 *
	 * @var array<string,string>
	 */
	private array $failures = array();

	/**
	 * Creates the sync.
	 *
	 * @param ValueStore $store    The store.
	 * @param Registry   $registry The registrations.
	 */
	public function __construct( private readonly ValueStore $store, private readonly Registry $registry ) {
	}

	/**
	 * Creates each missing value and records changes of limits, label and description. It never touches a stored value.
	 *
	 * It locks only the names that differ, so a request that finds nothing to do writes nothing.
	 *
	 * @param Actor $actor Who the history shows, normally System.
	 */
	public function run( Actor $actor ): void {
		$this->failures = array();
		$stored         = $this->store->all();
		foreach ( $this->registry->all() as $name => $registration ) {
			if ( ! $this->differs( $registration, $stored[ $name ] ?? null ) ) {
				continue;
			}
			$outcome = $this->store->register( $registration, $actor );
			if ( ! $outcome->saved ) {
				$this->failures[ $name ] = $this->codeOf( $outcome->errors );
			}
		}
	}

	/**
	 * Gives the code for each registration that was refused or not saved by the last run.
	 *
	 * @return array<string,string> Name to code, type_differs_from_deleted, type_fixed (a stored value has another type) or not_saved.
	 */
	public function failures(): array {
		return $this->failures;
	}

	/**
	 * Whether the stored copy is missing or differs from the code in a way a write would fix, or cannot be fixed.
	 *
	 * @param Registration     $registration What the code says.
	 * @param StoredValue|null $row          The stored copy.
	 */
	private function differs( Registration $registration, ?StoredValue $row ): bool {
		return null === $row
			|| $registration->type->value !== $row->type
			|| ! Limits::sameMeaning( $row->limits, $registration->limits->toJson() )
			|| Validator::trim( $registration->label ) !== $row->label
			|| Validator::trim( $registration->description ) !== $row->description;
	}

	/**
	 * Gives the first refusal's code.
	 *
	 * @param array<string,Validation|string> $errors The refusals.
	 */
	private function codeOf( array $errors ): string {
		foreach ( $errors as $error ) {
			if ( $error instanceof Validation ) {
				return $error->error ?? 'not_saved';
			}
			return $error;
		}
		return 'not_saved';
	}
}

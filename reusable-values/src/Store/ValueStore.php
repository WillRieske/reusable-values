<?php
/**
 * The values: every write, with its history entries, behind the item locks.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Fields;
use ReusableValues\Core\Inclusion;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Name;
use ReusableValues\Core\ShortcodeText;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validation;
use ReusableValues\Core\Validator;
use ReusableValues\Log;
use ReusableValues\Registry\Registration;

/**
 * Creates, changes, deletes and restores values. Every write locks the values it touches, first records any change made
 * directly in the database, checks the form's version, and then saves the change together with its history entries.
 */
final class ValueStore {

	/**
	 * The longest label, in characters.
	 */
	private const LABEL_LENGTH = 200;

	/**
	 * The longest description, in characters.
	 */
	private const DESCRIPTION_LENGTH = 1000;

	/**
	 * The codes the validator gives when the limits are what refuse a value.
	 */
	private const LIMIT_CODES = array( 'number_any', 'number_min', 'number_max', 'number_between', 'too_long' );

	/**
	 * Every value, as read at the first call of {@see self::all()} in this request.
	 *
	 * @var array<string,StoredValue>|null
	 */
	private ?array $all = null;

	/**
	 * The registrations of the required values, by name.
	 *
	 * @var array<string,Registration>
	 */
	private array $required = array();

	/**
	 * The direct changes the current {@see self::write()} recorded.
	 *
	 * @var list<Change>
	 */
	private array $settled = array();

	/**
	 * Creates the store.
	 *
	 * @param Db        $db        The database.
	 * @param History   $history   The history.
	 * @param Schema    $schema    The tables.
	 * @param Validator $validator The rules for values.
	 */
	public function __construct(
		private readonly Db $db,
		private readonly History $history,
		private readonly Schema $schema,
		private readonly Validator $validator
	) {
	}

	/**
	 * Gives one value as stored, or null when there is none or the tables are not ready.
	 *
	 * @param string $name The name.
	 */
	public function find( string $name ): ?StoredValue {
		if ( null !== $this->all ) {
			return $this->all[ $name ] ?? null;
		}
		if ( ! $this->schema->isReady() ) {
			return null;
		}
		try {
			return $this->readRow( $name, false );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			return null;
		}
	}

	/**
	 * Gives every value, keyed and sorted by name. The copy is kept until {@see self::forget()} or the next write.
	 *
	 * @return array<string,StoredValue> Empty when the tables are not ready.
	 */
	public function all(): array {
		if ( null !== $this->all ) {
			return $this->all;
		}
		if ( ! $this->schema->isReady() ) {
			return array();
		}
		try {
			$this->all = $this->readAll();
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			return array();
		}
		return $this->all;
	}

	/**
	 * Drops the request's copy of {@see self::all()}.
	 */
	public function forget(): void {
		$this->all = null;
	}

	/**
	 * Tells the store which values are required, so that it keeps their limits, label and description as the code set them.
	 *
	 * @param array<string,Registration> $required The registrations by name.
	 */
	public function setRequired( array $required ): void {
		$this->required = $required;
	}

	/**
	 * Creates a value.
	 *
	 * @param Draft  $draft  What it should be.
	 * @param Actor  $actor  Who creates it.
	 * @param string $reason The reason the person gave.
	 */
	public function create( Draft $draft, Actor $actor, string $reason = '' ): Outcome {
		if ( ! Name::isValid( $draft->name ) ) {
			return Outcome::refused( array( 'name' => 'name_invalid' ) );
		}
		return $this->write(
			array( $draft->name ),
			$actor,
			function ( array $rows ) use ( $draft, $actor, $reason ): Outcome {
				$existing = $rows[ $draft->name ];
				if ( null !== $existing ) {
					return Outcome::refused( array( 'name' => 'name_taken' ), array(), $existing );
				}
				return $this->add( $draft, ChangeType::Create, $actor, $reason );
			}
		);
	}

	/**
	 * Changes a value. For a required value only the value is written, and it is judged by the registered limits.
	 *
	 * @param Draft  $draft   What it should be.
	 * @param int    $version The version the form carried.
	 * @param Actor  $actor   Who changes it.
	 * @param string $reason  The reason the person gave.
	 */
	public function update( Draft $draft, int $version, Actor $actor, string $reason = '' ): Outcome {
		if ( ! Name::isValid( $draft->name ) ) {
			return Outcome::refused( array( 'name' => 'name_invalid' ) );
		}
		return $this->write(
			array( $draft->name ),
			$actor,
			function ( array $rows ) use ( $draft, $version, $actor, $reason ): Outcome {
				$current = $rows[ $draft->name ];
				if ( null === $current ) {
					return Outcome::refused( array( 'form' => 'gone' ) );
				}
				if ( $version !== $this->history->latestId( ItemKey::value( $draft->name ) ) ) {
					return Outcome::refused( array( 'form' => 'changed_since' ), array(), $current );
				}
				if ( $draft->type->value !== $current->type ) {
					return Outcome::refused( array( 'type' => 'type_fixed' ), array(), $current );
				}
				$required  = $this->required[ $draft->name ] ?? null;
				$effective = null === $required ? $draft : new Draft( $draft->name, $draft->type, $draft->value, $required->limits, $required->label, $required->description );
				$errors    = $this->refusal( $effective, $current );
				if ( array() !== $errors ) {
					return Outcome::refused( $errors, array(), $current );
				}
				$stored = (string) $this->validator->check( $effective->type, $effective->limits, $effective->value )->value;
				$loop   = $this->loopThrough( $draft->name, $draft->type, $stored );
				if ( array() !== $loop ) {
					return Outcome::refused( array( 'value' => 'loop' ), $loop, $current );
				}
				$changed = Fields::changed( $current->fields(), $this->fieldsOf( $effective, $stored ) );
				if ( null !== $required ) {
					$changed = array_intersect_key( $changed, array( 'value' => true ) );
				}
				return $this->change( $current, $changed, ChangeType::Edit, $actor, $reason );
			}
		);
	}

	/**
	 * Deletes a value. Its history stays, and the value can be brought back from it.
	 *
	 * @param string                  $name    The name.
	 * @param int                     $version The version the form carried.
	 * @param callable():list<string> $usedIn Repeats the usage search, and gives where the value is used.
	 * @param Actor                   $actor   Who deletes it.
	 * @param string                  $reason  The reason the person gave.
	 */
	public function delete( string $name, int $version, callable $usedIn, Actor $actor, string $reason = '' ): Outcome {
		if ( ! Name::isValid( $name ) ) {
			return Outcome::refused( array( 'name' => 'name_invalid' ) );
		}
		return $this->write(
			array( $name ),
			$actor,
			function ( array $rows ) use ( $name, $version, $usedIn, $actor, $reason ): Outcome {
				$current = $rows[ $name ];
				if ( null === $current ) {
					return Outcome::refused( array( 'form' => 'gone' ) );
				}
				if ( isset( $this->required[ $name ] ) ) {
					return Outcome::refused( array( 'form' => 'required' ), array(), $current );
				}
				$key = ItemKey::value( $name );
				if ( $version !== $this->history->latestId( $key ) ) {
					return Outcome::refused( array( 'form' => 'changed_since' ), array(), $current );
				}
				if ( array() !== $usedIn() ) {
					return Outcome::refused( array( 'form' => 'in_use' ), array(), $current );
				}
				$changes = $this->history->append( $key, Fields::changed( $current->fields(), array() ), ChangeType::Delete, $actor, $reason );
				$this->db->delete( 'values', array( 'name' => $name ) );
				return Outcome::written( $changes, null );
			}
		);
	}

	/**
	 * Restores a value to how an earlier history entry left it.
	 *
	 * A value that exists gets only its value back, or its type and limits as well when its type was changed directly. A
	 * deleted value comes back with all five fields from that time.
	 *
	 * @param string $name    The name.
	 * @param int    $entryId The history entry whose state to restore.
	 * @param int    $version The version the form carried.
	 * @param Actor  $actor   Who restores it.
	 * @param string $reason  The reason the person gave.
	 */
	public function restoreVersion( string $name, int $entryId, int $version, Actor $actor, string $reason = '' ): Outcome {
		if ( ! Name::isValid( $name ) ) {
			return Outcome::refused( array( 'name' => 'name_invalid' ) );
		}
		if ( ! $this->schema->isReady() ) {
			return Outcome::refused( array( 'form' => 'not_saved' ) );
		}
		try {
			$entry = $this->history->entry( $entryId );
			$state = null === $entry ? array() : $this->history->stateAt( ItemKey::value( $name ), $entryId );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			return Outcome::refused( array( 'form' => 'not_saved' ) );
		}
		if ( null === $entry || 'value' !== $entry->source || $name !== $entry->item ) {
			return Outcome::refused( array( 'form' => 'nothing_to_restore' ) );
		}
		$type = Type::tryFrom( (string) ( $state['type'] ?? '' ) );
		foreach ( Fields::ALL as $field ) {
			if ( ! isset( $state[ $field ] ) ) {
				$type = null;
			}
		}
		if ( null === $type ) {
			return Outcome::refused( array( 'form' => 'nothing_to_restore' ) );
		}
		return $this->write(
			array( $name ),
			$actor,
			function ( array $rows ) use ( $name, $type, $state, $version, $actor, $reason ): Outcome {
				$current = $rows[ $name ];
				if ( $version !== $this->history->latestId( ItemKey::value( $name ) ) ) {
					return Outcome::refused( array( 'form' => 'changed_since' ), array(), $current );
				}
				$required = $this->required[ $name ] ?? null;
				if ( null === $current ) {
					$limits = $required->limits ?? Limits::fromJson( $type, (string) $state['limits'] );
					if ( null === $limits ) {
						return Outcome::refused( array( 'limits' => 'limits_invalid' ) );
					}
					$draft = new Draft( $name, $type, $this->inputOf( $type, (string) $state['value'] ), $limits, (string) $state['label'], (string) $state['description'] );
					return $this->add( $draft, ChangeType::RestoreVersion, $actor, $reason );
				}
				$same   = $type->value === $current->type;
				$limits = $required->limits ?? ( $same ? $current->limitsOrNull() : Limits::fromJson( $type, (string) $state['limits'] ) );
				if ( null === $limits ) {
					return Outcome::refused( array( 'limits' => 'limits_invalid' ), array(), $current );
				}
				$draft  = new Draft( $name, $type, $this->inputOf( $type, (string) $state['value'] ), $limits, $current->label, $current->description );
				$errors = $this->refusal( $draft, $current );
				if ( array() !== $errors ) {
					return Outcome::refused( $errors, array(), $current );
				}
				$stored = (string) $this->validator->check( $type, $limits, $draft->value )->value;
				$loop   = $this->loopThrough( $name, $type, $stored );
				if ( array() !== $loop ) {
					return Outcome::refused( array( 'value' => 'loop' ), $loop, $current );
				}
				$target          = $current->fields();
				$target['value'] = $stored;
				if ( ! $same ) {
					$target['type']   = $type->value;
					$target['limits'] = $limits->toJson();
				}
				return $this->change( $current, Fields::changed( $current->fields(), $target ), ChangeType::RestoreVersion, $actor, $reason );
			}
		);
	}

	/**
	 * Creates a registered value with its default, or brings an existing one's limits, label and description in line with the code.
	 *
	 * It never reads or changes the default or the stored value of an existing row, and it does not judge the stored value by
	 * the new limits: the reader falls back to the default when they rule it out.
	 *
	 * @param Registration $registration What the code registered.
	 * @param Actor        $actor        Who the history shows, normally System.
	 */
	public function register( Registration $registration, Actor $actor ): Outcome {
		$name = $registration->name;
		if ( ! Name::isValid( $name ) ) {
			return Outcome::refused( array( 'name' => 'name_invalid' ) );
		}
		return $this->write(
			array( $name ),
			$actor,
			function ( array $rows ) use ( $registration, $name, $actor ): Outcome {
				$current = $rows[ $name ];
				if ( null === $current ) {
					$draft = new Draft( $name, $registration->type, $this->inputOf( $registration->type, $registration->default ), $registration->limits, $registration->label, $registration->description );
					return $this->add( $draft, ChangeType::Register, $actor, '' );
				}
				if ( $registration->type->value !== $current->type ) {
					return Outcome::refused( array( 'type' => 'type_fixed' ), array(), $current );
				}
				$target                = $current->fields();
				$target['limits']      = $registration->limits->toJson();
				$target['label']       = Validator::trim( $registration->label );
				$target['description'] = Validator::trim( $registration->description );
				$changed               = array_intersect_key( Fields::changed( $current->fields(), $target ), array_flip( array( 'limits', 'label', 'description' ) ) );
				return $this->change( $current, $changed, ChangeType::RegistrationUpdate, $actor, '' );
			}
		);
	}

	/**
	 * Compares every value with the history and records the differences, which are changes made directly in the database.
	 *
	 * It also puts right any version number that does not match the history, which records nothing.
	 *
	 * @param Actor $actor Gives the route of the request. The change is recorded with the user unknown.
	 * @return list<Change> The changes it recorded. Empty when there were none or the write failed.
	 */
	public function recordOutsideChanges( Actor $actor ): array {
		if ( ! $this->schema->isReady() ) {
			return array();
		}
		try {
			$rows    = $this->readAll();
			$names   = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $rows ) ), $this->history->existingValueNames() ) ) );
			$latest  = $this->history->latestOf( array_map( ItemKey::value( ... ), $names ) );
			$ids     = $this->latestIds();
			$differs = array();
			foreach ( $names as $name ) {
				$row       = $rows[ $name ] ?? null;
				$latest_id = $ids[ $name ] ?? 0;
				if ( array() !== Fields::changed( $latest[ 'value:' . $name ] ?? array(), $row?->fields() ?? array() ) || ( null !== $row && $latest_id !== $row->version ) ) {
					$differs[] = $name;
				}
			}
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			return array();
		}
		if ( array() === $differs ) {
			return array();
		}
		$outcome = $this->write( $differs, $actor, static fn(): Outcome => Outcome::nothing() );
		return $outcome->saved ? $this->settled : array();
	}

	/**
	 * Rewrites every value after a change to how values are stored, recording an Upgrade entry for each field that changes.
	 *
	 * @param callable(StoredValue):array<string,string> $convert Gives the new text of the fields it changes.
	 * @param Actor                                      $actor   Gives the route of the request.
	 * @throws DbError When the upgrade could not be written.
	 */
	public function convertAll( callable $convert, Actor $actor ): void {
		if ( ! $this->schema->isReady() ) {
			return;
		}
		$names = array_map( 'strval', array_keys( $this->readAll() ) );
		if ( array() === $names ) {
			return;
		}
		$outcome = $this->write(
			$names,
			$actor,
			function ( array $rows ) use ( $convert, $actor ): Outcome {
				foreach ( $rows as $row ) {
					if ( null !== $row ) {
						$changed = Fields::changed( $row->fields(), array_merge( $row->fields(), $convert( $row ) ) );
						$this->change( $row, $changed, ChangeType::Upgrade, $actor, '' );
					}
				}
				return Outcome::nothing();
			}
		);
		if ( ! $outcome->saved ) {
			throw new DbError( 'The upgrade of the values could not be saved.' );
		}
	}

	/**
	 * Runs one write: locks the values it touches, records any direct change to them, and then does the work, all in one transaction.
	 *
	 * @param list<string>                                  $names The values the work reads or writes.
	 * @param Actor                                         $actor Gives the route for direct changes found on the way.
	 * @param callable(array<string,?StoredValue>): Outcome $work  Gets the rows as they are after settling. Returns a refusal, or writes and reports.
	 */
	private function write( array $names, Actor $actor, callable $work ): Outcome {
		if ( ! $this->schema->isReady() ) {
			return Outcome::refused( array( 'form' => 'not_saved' ) );
		}
		$keys = array( ItemKey::allValues(), ...array_map( ItemKey::value( ... ), $names ) );
		try {
			$done = $this->db->locked(
				$keys,
				function () use ( $names, $actor, $work ): Outcome {
					$this->settled = array();
					$current       = array();
					foreach ( $names as $name ) {
						$current[ $name ] = $this->settle( $name, $actor );
					}
					$this->forget(); // The copy may be older than the lock.
					return $work( $current );
				}
			);
		} finally {
			$this->forget(); // Also after an exception.
		}
		return $done ?? Outcome::refused( array( 'form' => 'not_saved' ) );
	}

	/**
	 * Records a direct database change to one value, if there was one, and gives the row as it is now.
	 *
	 * @param string $name  The value.
	 * @param Actor  $actor Gives the route.
	 * @throws DbError When a read or write fails.
	 */
	private function settle( string $name, Actor $actor ): ?StoredValue {
		$key     = ItemKey::value( $name );
		$row     = $this->readRow( $name, true ); // Ends with FOR UPDATE, so other code waits until the commit.
		$changed = Fields::changed( $this->history->latest( $key ), $row?->fields() ?? array() );
		if ( array() === $changed ) {
			// A wrong version column would block every save, so put it right.
			return null === $row || $row->version === $this->history->latestId( $key ) ? $row : $this->stampVersion( $name, false );
		}
		array_push( $this->settled, ...$this->history->append( $key, $changed, ChangeType::OutsideChange, Actor::unknown( $actor->route ) ) );
		return null === $row ? null : $this->stampVersion( $name, true );
	}

	/**
	 * Sets a row's version to its latest history entry's ID, and reads the row again.
	 *
	 * @param string $name  The value.
	 * @param bool   $touch Whether to also set the modified time to now and the modified user to 0, for a direct change.
	 * @throws DbError When the write fails.
	 */
	private function stampVersion( string $name, bool $touch ): ?StoredValue {
		$columns = array( 'version' => $this->history->latestId( ItemKey::value( $name ) ) );
		if ( $touch ) {
			$columns['modified_at'] = gmdate( 'Y-m-d H:i:s' );
			$columns['modified_by'] = 0;
		}
		$this->db->update( 'values', $columns, array( 'name' => $name ) );
		return $this->readRow( $name, false );
	}

	/**
	 * Creates a value that does not exist, with all five fields, after the row checks and the loop check.
	 *
	 * @param Draft      $draft  What it should be.
	 * @param ChangeType $type   Create or RestoreVersion.
	 * @param Actor      $actor  Who makes it.
	 * @param string     $reason The reason the person gave.
	 * @throws DbError When a write fails.
	 */
	private function add( Draft $draft, ChangeType $type, Actor $actor, string $reason ): Outcome {
		$errors = $this->refusal( $draft, null );
		if ( array() !== $errors ) {
			return Outcome::refused( $errors );
		}
		$stored = (string) $this->validator->check( $draft->type, $draft->limits, $draft->value )->value;
		$loop   = $this->loopThrough( $draft->name, $draft->type, $stored );
		if ( array() !== $loop ) {
			return Outcome::refused( array( 'value' => 'loop' ), $loop );
		}
		$fields  = $this->fieldsOf( $draft, $stored );
		$changes = $this->history->append( ItemKey::value( $draft->name ), Fields::changed( array(), $fields ), $type, $actor, $reason );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$this->db->insert(
			'values',
			array_merge(
				array( 'name' => $draft->name ),
				$fields,
				array(
					'version'     => $changes[ count( $changes ) - 1 ]->id,
					'created_at'  => $now,
					'created_by'  => $actor->userId ?? 0,
					'modified_at' => $now,
					'modified_by' => $actor->userId ?? 0,
				)
			)
		);
		return Outcome::written( $changes, $this->readRow( $draft->name, false ) );
	}

	/**
	 * Writes the changed fields of an existing value, with their history entries.
	 *
	 * @param StoredValue                              $current The row before.
	 * @param array<string,array{0:?string,1:?string}> $changed The fields that differ, with old and new text.
	 * @param ChangeType                               $type    The kind of change.
	 * @param Actor                                    $actor   Who makes it.
	 * @param string                                   $reason  The reason the person gave.
	 * @throws DbError When a write fails.
	 */
	private function change( StoredValue $current, array $changed, ChangeType $type, Actor $actor, string $reason ): Outcome {
		if ( array() === $changed ) {
			return Outcome::nothing( $current );
		}
		$changes = $this->history->append( ItemKey::value( $current->name ), $changed, $type, $actor, $reason );
		$columns = array();
		foreach ( $changed as $field => $texts ) {
			$columns[ $field ] = $texts[1];
		}
		$columns['version']     = $changes[ count( $changes ) - 1 ]->id;
		$columns['modified_at'] = gmdate( 'Y-m-d H:i:s' );
		$columns['modified_by'] = $actor->userId ?? 0;
		$this->db->update( 'values', $columns, array( 'name' => $current->name ) );
		return Outcome::written( $changes, $this->readRow( $current->name, false ) );
	}

	/**
	 * Checks a draft's fields, and gives the refusals under the field's key, in the order name, label, description, limits, value, type.
	 *
	 * The loop check is separate: see {@see self::loopThrough()}.
	 *
	 * @param Draft            $draft   What the value should be.
	 * @param StoredValue|null $current The stored value, or null when it does not exist.
	 * @return array<string,Validation|string>
	 * @throws DbError When the history cannot be read.
	 */
	private function refusal( Draft $draft, ?StoredValue $current ): array {
		$errors = array();
		if ( ! Name::isValid( $draft->name ) ) {
			$errors['name'] = 'name_invalid';
		}
		foreach ( array( 'label', 'description' ) as $field ) {
			$text = Validator::trim( 'label' === $field ? $draft->label : $draft->description );
			if ( '' === $text ) {
				$errors[ $field ] = $field . '_blank';
			} elseif ( mb_strlen( $text, 'UTF-8' ) > ( 'label' === $field ? self::LABEL_LENGTH : self::DESCRIPTION_LENGTH ) ) {
				$errors[ $field ] = $field . '_too_long';
			}
		}
		if ( null === Limits::fromJson( $draft->type, $draft->limits->toJson() ) ) {
			$errors['limits'] = 'limits_invalid';
		} else {
			$check = $this->validator->check( $draft->type, $draft->limits, $draft->value );
			if ( ! $check->isValid() ) {
				if ( $this->limitsAreWhatRefuse( $draft, $current, $check ) ) {
					$errors['limits'] = 'limits_exclude_value';
				} else {
					$errors['value'] = $check;
				}
			}
		}
		if ( null === $current && ! isset( $errors['name'] ) ) {
			$last = $this->history->lastType( ItemKey::value( $draft->name ) );
			if ( null !== $last && $last !== $draft->type->value ) {
				$errors['type'] = 'type_differs_from_deleted';
			}
		}
		return $errors;
	}

	/**
	 * Tells whether the new limits, and not the value, are what refuse the draft: the value is the stored one, which the old limits allowed.
	 *
	 * @param Draft            $draft   What the value should be.
	 * @param StoredValue|null $current The stored value.
	 * @param Validation       $check   The refusal.
	 */
	private function limitsAreWhatRefuse( Draft $draft, ?StoredValue $current, Validation $check ): bool {
		if ( null === $current || $draft->type->value !== $current->type || ! in_array( $check->error, self::LIMIT_CODES, true ) ) {
			return false;
		}
		$old = $current->limitsOrNull();
		if ( null === $old ) {
			return false;
		}
		$before = $this->validator->check( $draft->type, $old, $draft->value );
		return $before->isValid() && $before->value === $current->value;
	}

	/**
	 * Gives the names in the loop that a formatted text would close, or an empty list. Run it inside the lock, after the version check.
	 *
	 * @param string $name  The value being saved.
	 * @param Type   $type  Its type.
	 * @param string $value Its value as stored.
	 * @return list<string> Such as a, b, a.
	 * @throws DbError When the values cannot be read.
	 */
	private function loopThrough( string $name, Type $type, string $value ): array {
		if ( Type::FormattedText !== $type ) {
			return array();
		}
		$includes = array();
		foreach ( $this->readAll() as $row ) {
			if ( Type::FormattedText === $row->typeOrNull() ) {
				$includes[ $row->name ] = ShortcodeText::names( $row->value );
			}
		}
		$includes[ $name ] = ShortcodeText::names( $value );
		return Inclusion::loopThrough( $includes, $name ) ?? array();
	}

	/**
	 * Gives the five fields of a draft as stored.
	 *
	 * @param Draft  $draft  The draft.
	 * @param string $stored Its value as stored, after the checks.
	 * @return array<string,string>
	 */
	private function fieldsOf( Draft $draft, string $stored ): array {
		return array(
			'type'        => $draft->type->value,
			'limits'      => $draft->limits->toJson(),
			'label'       => Validator::trim( $draft->label ),
			'description' => Validator::trim( $draft->description ),
			'value'       => $stored,
		);
	}

	/**
	 * Gives a stored value in the form the validator takes: a range as two texts, anything else as it is.
	 *
	 * A range that is not in the stored form gets its text twice, which the validator then refuses.
	 *
	 * @param Type   $type   The type.
	 * @param string $stored The stored value.
	 * @return string|string[]
	 */
	private function inputOf( Type $type, string $stored ): string|array {
		if ( Type::NumberRange !== $type ) {
			return $stored;
		}
		return 1 === preg_match( '/^\[(-?[0-9]+),(-?[0-9]+)\]$/D', $stored, $found ) ? array( $found[1], $found[2] ) : array( $stored, $stored );
	}

	/**
	 * Reads one row. With the lock, the read ends with FOR UPDATE.
	 *
	 * @param string $name The value.
	 * @param bool   $lock Whether to lock the row.
	 * @throws DbError When the read fails.
	 */
	private function readRow( string $name, bool $lock ): ?StoredValue {
		$rows = $this->db->rows( 'SELECT * FROM %i WHERE name = %s' . ( $lock ? ' FOR UPDATE' : '' ), $this->db->table( 'values' ), $name );
		return array() === $rows ? null : StoredValue::fromRow( $rows[0] );
	}

	/**
	 * Reads every row, without the request's copy.
	 *
	 * @return array<string,StoredValue>
	 * @throws DbError When the read fails.
	 */
	private function readAll(): array {
		$out = array();
		foreach ( $this->db->rows( 'SELECT * FROM %i ORDER BY name', $this->db->table( 'values' ) ) as $row ) {
			$value               = StoredValue::fromRow( $row );
			$out[ $value->name ] = $value;
		}
		return $out;
	}

	/**
	 * Gives the ID of each value's newest history entry, in one query.
	 *
	 * @return array<string,int>
	 * @throws DbError When the read fails.
	 */
	private function latestIds(): array {
		$out = array();
		foreach ( $this->db->rows( "SELECT item, MAX(id) AS id FROM %i WHERE source = 'value' GROUP BY item", $this->db->table( 'history' ) ) as $row ) {
			$out[ (string) $row['item'] ] = (int) $row['id'];
		}
		return $out;
	}
}

<?php
/**
 * Reads values for code: the stored text when it is usable, otherwise the registered default.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Registry;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Validator;
use ReusableValues\Log;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;

/**
 * Judges each stored value by the code's limits when there are any, and keeps no copy of the values.
 */
final class Reader {

	/**
	 * The problem each unusable value had in this request, by name.
	 *
	 * @var array<string,string>
	 */
	private array $problems = array();

	/**
	 * The names whose latest history says they exist, read once; null until needed.
	 *
	 * @var list<string>|null
	 */
	private ?array $existing = null;

	/**
	 * Creates the reader.
	 *
	 * @param ValueStore $store     The store.
	 * @param History    $history   The history, which tells a removed row from a value never created.
	 * @param Registry   $registry  The registrations.
	 * @param Validator  $validator Judges stored text.
	 */
	public function __construct(
		private readonly ValueStore $store,
		private readonly History $history,
		private readonly Registry $registry,
		private readonly Validator $validator
	) {
	}

	/**
	 * Gives the usable stored text, the registered default as stored, or null. Logs each problem once per request.
	 *
	 * @param string $name The name.
	 */
	public function stored( string $name ): ?ReadValue {
		$registration = $this->registry->get( $name );
		$row          = $this->store->all()[ $name ] ?? null;
		$default      = null === $registration ? null : new ReadValue( $registration->default, $registration->type, $registration->limits );

		if ( null === $row ) {
			// A failed read already logged itself, and says nothing about whether the row exists.
			if ( null !== $registration && ! $this->store->readFailed() && $this->wasRemoved( $name ) ) {
				$this->report( $name, 'missing' );
			}
			return $default;
		}

		$usable = $this->usable( $row, $registration );
		if ( is_string( $usable ) ) {
			$this->report( $name, $usable );
			return $default;
		}
		return $usable;
	}

	/**
	 * Gives the value as PHP data: an integer, a list of two integers, or a string. Null when there is none.
	 *
	 * @param string $name The name.
	 * @return int|string|array{0:int,1:int}|null
	 */
	public function native( string $name ): int|string|array|null {
		$value = $this->stored( $name );
		if ( null === $value ) {
			return null;
		}
		// The text is stored text that passed isStorable(), or a default that passed check(), so it converts.
		return $this->validator->toNative( $value->type, $value->stored );
	}

	/**
	 * Gives the problem of each unusable value read so far.
	 *
	 * @return array<string,string> Name to problem code: damaged, missing or type_mismatch.
	 */
	public function problems(): array {
		return $this->problems;
	}

	/**
	 * Finds every unusable value, stored or registered, without logging anything and without keeping what it finds.
	 *
	 * The notices on every admin page use this, so that a standing problem does not fill the log on each request.
	 *
	 * @return array<string,string> Name to problem code: damaged, missing or type_mismatch.
	 */
	public function findProblems(): array {
		$rows     = $this->store->all();
		$names    = array_unique( array_map( 'strval', array_merge( array_keys( $rows ), array_keys( $this->registry->all() ) ) ) );
		$problems = array();
		foreach ( $names as $name ) {
			$registration = $this->registry->get( $name );
			$row          = $rows[ $name ] ?? null;
			$result       = null === $row ? null : $this->usable( $row, $registration );
			$problem      = null === $row
				? ( null !== $registration && ! $this->store->readFailed() && $this->wasRemoved( $name ) ? 'missing' : null )
				: ( is_string( $result ) ? $result : null );
			if ( null !== $problem ) {
				$problems[ $name ] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Gives the value a stored row holds, or names what is wrong with it.
	 *
	 * @param StoredValue       $row          The row.
	 * @param Registration|null $registration The registration, if the code registered the value.
	 * @return ReadValue|string The usable value, or the problem code: damaged or type_mismatch.
	 */
	private function usable( StoredValue $row, ?Registration $registration ): ReadValue|string {
		$type = $row->typeOrNull();
		if ( null !== $registration && $type !== $registration->type ) {
			return 'type_mismatch';
		}
		$limits = $registration->limits ?? $row->limitsOrNull();
		if ( null === $type || ! $limits instanceof Limits || ! $this->validator->isStorable( $type, $limits, $row->value ) ) {
			return 'damaged';
		}
		return new ReadValue( $row->value, $type, $limits );
	}

	/**
	 * Whether the history says the value exists although its row is gone.
	 *
	 * @param string $name The name.
	 */
	private function wasRemoved( string $name ): bool {
		if ( null === $this->existing ) {
			try {
				$this->existing = $this->history->existingValueNames();
			} catch ( DbError $e ) {
				Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
				$this->existing = array();
			}
		}
		return in_array( $name, $this->existing, true );
	}

	/**
	 * Keeps a problem and logs it, once for each name in a request.
	 *
	 * @param string $name    The name.
	 * @param string $problem The problem code.
	 */
	private function report( string $name, string $problem ): void {
		if ( isset( $this->problems[ $name ] ) ) {
			return;
		}
		$this->problems[ $name ] = $problem;
		Log::event(
			'value_unusable',
			array(
				'name'    => $name,
				'problem' => $problem,
			)
		);
	}
}

<?php
/**
 * What a write to the value store did.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Validation;

/**
 * The result of a create, update, delete, restore or check: refused, accepted with nothing to write, or written.
 */
final class Outcome {

	/**
	 * Whether the request was accepted, so that the stored state now matches it. It is also true when nothing needed writing.
	 *
	 * @var bool
	 */
	public readonly bool $saved;

	/**
	 * Whether history entries were written.
	 *
	 * @var bool
	 */
	public readonly bool $changed;

	/**
	 * Why each field was refused. The keys are name, type, value, limits, label, description and form.
	 *
	 * @var array<string,Validation|string>
	 */
	public readonly array $errors;

	/**
	 * The names in the loop, such as a, b, a. Empty unless an error is `loop`.
	 *
	 * @var list<string>
	 */
	public readonly array $loop;

	/**
	 * The changes written to the history.
	 *
	 * @var list<Change>
	 */
	public readonly array $changes;

	/**
	 * The stored row afterwards, or the newer one when the request was out of date. Null when there is none.
	 *
	 * @var StoredValue|null
	 */
	public readonly ?StoredValue $current;

	/**
	 * Creates the outcome. Use the static methods.
	 *
	 * @param bool                            $saved   Whether the request was accepted.
	 * @param bool                            $changed Whether entries were written.
	 * @param array<string,Validation|string> $errors  Why fields were refused.
	 * @param list<string>                    $loop    The names in the loop.
	 * @param list<Change>                    $changes The changes written.
	 * @param StoredValue|null                $current The row afterwards.
	 */
	private function __construct( bool $saved, bool $changed, array $errors, array $loop, array $changes, ?StoredValue $current ) {
		$this->saved   = $saved;
		$this->changed = $changed;
		$this->errors  = $errors;
		$this->loop    = $loop;
		$this->changes = $changes;
		$this->current = $current;
	}

	/**
	 * Gives a refusal. Nothing was written.
	 *
	 * @param array<string,Validation|string> $errors  Why fields were refused.
	 * @param list<string>                    $loop    The names in the loop, for a `loop` refusal.
	 * @param StoredValue|null                $current The newer or existing row, if the caller should see it.
	 */
	public static function refused( array $errors, array $loop = array(), ?StoredValue $current = null ): self {
		return new self( false, false, $errors, $loop, array(), $current );
	}

	/**
	 * Gives an accepted request that needed no write.
	 *
	 * @param StoredValue|null $current The row as it is.
	 */
	public static function nothing( ?StoredValue $current = null ): self {
		return new self( true, false, array(), array(), array(), $current );
	}

	/**
	 * Gives a request that was written.
	 *
	 * @param list<Change>     $changes The changes written to the history.
	 * @param StoredValue|null $current The row afterwards; null after a deletion.
	 */
	public static function written( array $changes, ?StoredValue $current ): self {
		return new self( true, array() !== $changes, array(), array(), $changes, $current );
	}
}

<?php
/**
 * The result of checking what a person typed.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Either the text to store, or an error code with its parameters.
 */
final class Validation {

	/**
	 * The text to store, when valid.
	 *
	 * @var string|null
	 */
	public readonly ?string $value;

	/**
	 * An error code, when not valid.
	 *
	 * @var string|null
	 */
	public readonly ?string $error;

	/**
	 * Numbers for the message: `min`, `max` or `max_length`.
	 *
	 * @var array<string,int>
	 */
	public readonly array $params;

	/**
	 * Only with `html_removed`: what would be stored if the removal were accepted.
	 *
	 * @var string|null
	 */
	public readonly ?string $cleaned;

	/**
	 * Builds a result. Use {@see self::accepted()} or {@see self::refused()}.
	 *
	 * @param string|null       $value   The text to store.
	 * @param string|null       $error   The error code.
	 * @param array<string,int> $params  Numbers for the message.
	 * @param string|null       $cleaned What would be stored after a removal.
	 */
	private function __construct( ?string $value, ?string $error, array $params, ?string $cleaned ) {
		$this->value   = $value;
		$this->error   = $error;
		$this->params  = $params;
		$this->cleaned = $cleaned;
	}

	/**
	 * A valid result.
	 *
	 * @param string $value The text to store.
	 */
	public static function accepted( string $value ): self {
		return new self( $value, null, array(), null );
	}

	/**
	 * A refusal.
	 *
	 * @param string            $error   The error code.
	 * @param array<string,int> $params  Numbers for the message.
	 * @param string|null       $cleaned What would be stored after a removal, for `html_removed`.
	 */
	public static function refused( string $error, array $params = array(), ?string $cleaned = null ): self {
		return new self( null, $error, $params, $cleaned );
	}

	/**
	 * Whether the input can be stored.
	 */
	public function isValid(): bool {
		return null === $this->error;
	}
}

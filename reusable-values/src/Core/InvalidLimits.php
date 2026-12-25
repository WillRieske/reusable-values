<?php
/**
 * The error for limits that cannot be used.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * Thrown when the limits given for a value cannot be used.
 */
final class InvalidLimits extends \InvalidArgumentException {

	/**
	 * What is wrong: `limits_order` or `limits_invalid`. It is not called `code` because every exception already has a numeric one.
	 *
	 * @var string
	 */
	public readonly string $reason;

	/**
	 * The limit at fault: `min`, `max` or `max_length`. A key that no limit has is named as given.
	 *
	 * @var string
	 */
	public readonly string $field;

	/**
	 * Builds the error.
	 *
	 * @param string $reason What is wrong: `limits_order` or `limits_invalid`.
	 * @param string $field The limit at fault.
	 */
	public function __construct( string $reason, string $field ) {
		parent::__construct( $reason . ': ' . $field );
		$this->reason = $reason;
		$this->field  = $field;
	}
}

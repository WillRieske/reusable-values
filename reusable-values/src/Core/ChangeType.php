<?php
/**
 * The kinds of change the history records.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * A history entry's change type, stored as its code.
 *
 * The last case, Unknown, is for display only: it stands for a stored code this version does not know,
 * for example after a downgrade, so that the entry stays visible. It is never written.
 */
enum ChangeType: string {
	case Create              = 'Create';
	case Edit                = 'Edit';
	case Delete              = 'Delete';
	case RestoreVersion      = 'RestoreVersion';
	case RestoreBackup       = 'RestoreBackup';
	case Register            = 'Register';
	case RegistrationUpdate  = 'RegistrationUpdate';
	case OutsideChange       = 'OutsideChange';
	case Upgrade             = 'Upgrade';
	case WooCommerce         = 'WooCommerce';
	case WooCommerceCatchUp  = 'WooCommerceCatchUp';
	case WooCommerceBaseline = 'WooCommerceBaseline';
	case Unknown             = 'Unknown';

	/**
	 * Gives the change type of a stored code, or Unknown for a code this version does not know.
	 *
	 * @param string $code The stored code.
	 */
	public static function fromStored( string $code ): self {
		return self::tryFrom( $code ) ?? self::Unknown;
	}

	/**
	 * Gives the change types a person can choose in a filter, and that can be written: every case except Unknown.
	 *
	 * @return list<self>
	 */
	public static function writable(): array {
		$types = array();
		foreach ( self::cases() as $type ) {
			if ( self::Unknown !== $type ) {
				$types[] = $type;
			}
		}

		return $types;
	}
}

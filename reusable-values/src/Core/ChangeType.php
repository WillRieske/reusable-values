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
}

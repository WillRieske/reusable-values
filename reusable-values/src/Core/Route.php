<?php
/**
 * How a request reached the plugin.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Core;

/**
 * The route of a change, as stored in the history.
 */
enum Route: string {
	case Admin     = 'admin';
	case Rest      = 'rest';
	case Cli       = 'cli';
	case Scheduled = 'scheduled';
	case Code      = 'code';
}

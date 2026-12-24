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
 *
 * The last case, Unknown, is for display only: it stands for a stored code this version does not know,
 * so that the entry stays visible. It is never written.
 */
enum Route: string {
	case Admin     = 'admin';
	case Rest      = 'rest';
	case Cli       = 'cli';
	case Scheduled = 'scheduled';
	case Code      = 'code';
	case Unknown   = 'unknown';

	/**
	 * Gives the route of a stored code, or Unknown for a code this version does not know.
	 *
	 * @param string $code The stored code.
	 */
	public static function fromStored( string $code ): self {
		return self::tryFrom( $code ) ?? self::Unknown;
	}
}

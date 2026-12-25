<?php
/**
 * The error a download raises when the server cannot keep the file it is building.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The temporary storage of the server refused a write, so the file would have been cut short. {@see Download::send()} sends nothing then.
 */
final class DownloadError extends \RuntimeException {
}

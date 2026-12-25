<?php
/**
 * Router of the throwaway web server that DownloadTest starts: it sends a file of 200,000 bytes through the real Download class.
 *
 * @package ReusableValues
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- A stand-alone script.
define( 'ABSPATH', '/' );
$src = dirname( __DIR__, 3 ) . '/reusable-values/src';
require_once $src . '/Store/DbError.php';
require_once $src . '/Admin/DownloadError.php';
require_once $src . '/Admin/Download.php';

( new ReusableValues\Admin\Download() )->send(
	'text/plain',
	'a.txt',
	static function ( callable $emit ): void {
		for ( $i = 0; $i < 200; ++$i ) {
			$emit( str_repeat( 'x', 1000 ) );
		}
	}
);

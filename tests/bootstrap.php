<?php
/**
 * Bootstrap for the unit and fitness suites: Composer's autoloader and nothing else.
 *
 * Neither suite loads WordPress, so neither can depend on it.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

require dirname( __DIR__ ) . '/vendor/autoload.php';

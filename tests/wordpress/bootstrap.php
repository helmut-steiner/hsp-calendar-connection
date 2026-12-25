<?php
/**
 * Optional WordPress core test suite. Use a disposable test database only.
 *
 * @package HSP_Calendar_Connection
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$hspcc_test_library = getenv( 'WP_TESTS_DIR' );
if ( ! $hspcc_test_library || ! is_file( $hspcc_test_library . '/includes/functions.php' ) ) {
	fwrite( STDERR, "Set WP_TESTS_DIR to the WordPress PHPUnit test library.\n" );
	exit( 1 );
}

require_once $hspcc_test_library . '/includes/functions.php';
tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/hsp-calendar-connection.php';
	}
);
require $hspcc_test_library . '/includes/bootstrap.php';

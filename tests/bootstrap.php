<?php
/**
 * PHPUnit bootstrap file for AI Context Registry tests.
 *
 * Loads the WordPress test library and the plugin under test.
 *
 * Usage:
 *   WP_TESTS_DIR=/path/to/wordpress-tests-lib phpunit
 *
 * If WP_TESTS_DIR is not set, the bootstrap looks for a standard
 * Composer-installed or system-level wordpress-tests-lib location.
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find $_tests_dir/includes/functions.php. Set the WP_TESTS_DIR environment variable." . PHP_EOL;
	exit( 1 );
}

// Give access to tests_add_filter() function.
require_once $_tests_dir . '/includes/functions.php';

/**
 * Manually load the plugin being tested.
 */
tests_add_filter( 'muplugins_loaded', static function (): void {
	require dirname( __DIR__ ) . '/ai-context-registry.php';
} );

// Start up the WP testing environment.
require $_tests_dir . '/includes/bootstrap.php';

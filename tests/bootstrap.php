<?php
/**
 * PHPUnit bootstrap.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

$sesan_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $sesan_tests_dir ) {
	$sesan_tests_dir = '/wordpress-phpunit';
}

$sesan_polyfills = dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills';
if ( is_dir( $sesan_polyfills ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $sesan_polyfills );
}

require_once $sesan_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__ ) . '/plugin/simplest-email-subscribe-and-notify.php';
		if ( class_exists( 'Sesan_Install' ) ) {
			Sesan_Install::activate( false );
		}
	}
);

require $sesan_tests_dir . '/includes/bootstrap.php';

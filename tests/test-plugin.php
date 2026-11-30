<?php
/**
 * Plugin skeleton tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

class Test_Sesan_Plugin extends WP_UnitTestCase {
	public function test_plugin_constants_defined() {
		$this->assertSame( '0.10.0', SESAN_VERSION );
		$this->assertTrue( class_exists( 'Sesan_Plugin' ) );
	}
}

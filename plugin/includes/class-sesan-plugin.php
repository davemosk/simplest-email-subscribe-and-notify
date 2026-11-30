<?php
/**
 * Plugin bootstrap class.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers every hook for the plugin in one place.
 */
class Sesan_Plugin {

	/**
	 * Boot the plugin. Called on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot(): void {
		// Later tasks register their hooks here.
	}
}

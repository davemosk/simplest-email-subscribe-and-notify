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
		add_filter( 'cron_schedules', array( 'Sesan_Install', 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- One-minute queue schedule.
		add_action( 'wp_initialize_site', array( 'Sesan_Install', 'on_initialize_site' ), 200 );
		add_action( 'wp_uninitialize_site', array( 'Sesan_Install', 'on_uninitialize_site' ) );
		Sesan_Signup::register();
		Sesan_Pages::register();
		Sesan_Queue::register();
		Sesan_Trigger::register();
		Sesan_Admin_Settings::register();
		Sesan_Admin_Subscribers::register();
		Sesan_Privacy::register();
		// Later tasks register their hooks here.
	}
}

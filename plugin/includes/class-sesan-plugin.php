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
		Sesan_Install::maybe_upgrade();
		add_action( 'wp_initialize_site', array( 'Sesan_Install', 'on_initialize_site' ), 200 );
		add_action( 'wp_uninitialize_site', array( 'Sesan_Install', 'on_uninitialize_site' ) );
		add_action( 'sesan_send_confirmation', array( 'Sesan_Mailer', 'handle_confirmation_event' ) );
		add_action( 'sesan_send_change_confirmation', array( 'Sesan_Mailer', 'handle_change_confirmation_event' ), 10, 2 );
		add_action( 'sesan_send_already_subscribed', array( 'Sesan_Mailer', 'handle_already_subscribed_event' ) );
		add_action( 'sesan_subscriber_deleted', array( 'Sesan_Mailer', 'unschedule_for_subscriber' ) );
		Sesan_Settings::register();
		Sesan_Signup::register();
		Sesan_Pages::register();
		Sesan_Queue::register();
		Sesan_Trigger::register();
		Sesan_Admin_Settings::register();
		Sesan_Admin_Subscribers::register();
		Sesan_Privacy::register();
		Sesan_Alerts::register();
		// Later tasks register their hooks here.
	}
}

<?php
/**
 * Tables, activation, multisite site hooks and cron scheduling.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Install and uninstall routines, per site.
 */
class Sesan_Install {

	const DB_VERSION = '3';

	/**
	 * Subscribers table name for the current site.
	 *
	 * @return string
	 */
	public static function subscribers_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sesan_subscribers';
	}

	/**
	 * Queue table name for the current site.
	 *
	 * @return string
	 */
	public static function queue_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sesan_queue';
	}

	/**
	 * Plugin activation handler.
	 *
	 * @param bool $network_wide Whether activated network-wide.
	 * @return void
	 */
	public static function activate( bool $network_wide ): void {
		if ( $network_wide && is_multisite() ) {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}
		self::install_site();
	}

	/**
	 * Plugin deactivation handler: stop this plugin's cron events. Data stays.
	 *
	 * @param bool $network_wide Whether deactivated network-wide.
	 * @return void
	 */
	public static function deactivate( bool $network_wide ): void {
		if ( $network_wide && is_multisite() ) {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				self::clear_cron();
				restore_current_blog();
			}
			return;
		}
		self::clear_cron();
	}

	/**
	 * Unschedule both recurring events for the current site.
	 *
	 * @return void
	 */
	private static function clear_cron(): void {
		wp_clear_scheduled_hook( 'sesan_process_queue' );
		wp_clear_scheduled_hook( 'sesan_daily_cleanup' );
	}

	/**
	 * Re-run the idempotent install when the stored schema version differs,
	 * which covers upgrades and sites that missed activation.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'sesan_db_version' ) !== self::DB_VERSION ) {
			self::install_site();
		}
	}

	/**
	 * Create tables, options and cron events for the current site.
	 *
	 * @return void
	 */
	public static function install_site(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$subs    = self::subscribers_table();
		$queue   = self::queue_table();

		dbDelta(
			"CREATE TABLE {$subs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email VARCHAR(254) NOT NULL,
  status VARCHAR(10) NOT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  secret CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  confirmed_at DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$queue} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  subscriber_id bigint(20) unsigned NOT NULL,
  status VARCHAR(10) NOT NULL,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error TEXT NULL,
  created_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  claimed_at DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY post_sub (post_id, subscriber_id),
  KEY status (status)
) {$charset};"
		);

		update_option( 'sesan_db_version', self::DB_VERSION );
		add_option( 'sesan_activated_at', time() );

		if ( ! has_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- One-minute queue schedule.
		}
		if ( ! wp_next_scheduled( 'sesan_process_queue' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'sesan_every_minute', 'sesan_process_queue' );
		}
		if ( ! wp_next_scheduled( 'sesan_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sesan_daily_cleanup' );
		}
	}

	/**
	 * Drop tables, options and cron events for the current site.
	 *
	 * @return void
	 */
	public static function uninstall_site(): void {
		self::drop_tables();
		delete_option( 'sesan_db_version' );
		delete_option( 'sesan_activated_at' );
		delete_option( Sesan_Settings::OPTION );
		self::clear_cron();
		// One-off emails still waiting (they carry email addresses), whatever their args.
		foreach ( array( 'sesan_send_confirmation', 'sesan_send_change_confirmation', 'sesan_send_already_subscribed', 'sesan_send_alert' ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
		delete_post_meta_by_key( '_sesan_skip' );
		delete_post_meta_by_key( '_sesan_notified' );
		self::delete_transients();
	}

	/**
	 * Delete this plugin's transients (and their timeouts) for the current site.
	 *
	 * @return void
	 */
	private static function delete_transients(): void {
		global $wpdb;
		$prefix = $wpdb->esc_like( 'sesan_' ) . '%';
		// One-off cleanup on uninstall; caching is irrelevant.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' ) . $prefix,
				$wpdb->esc_like( '_transient_timeout_' ) . $prefix
			)
		);
		// phpcs:enable
		wp_cache_flush();
	}

	/**
	 * Drop both tables for the current site.
	 *
	 * @return void
	 */
	public static function drop_tables(): void {
		global $wpdb;
		// Table names are internal, not user input; there is nothing to cache.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::subscribers_table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::queue_table() );
		// phpcs:enable
	}

	/**
	 * Add the one-minute cron schedule.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['sesan_every_minute'] = array(
			'interval' => 60, // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Spec requires a one-minute queue.
			'display'  => __( 'Every minute', 'simplest-email-subscribe-and-notify' ),
		);
		return $schedules;
	}

	/**
	 * Install a newly created site.
	 *
	 * @param WP_Site $site New site.
	 * @return void
	 */
	public static function on_initialize_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( SESAN_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * Drop tables for a site being deleted. Core has already removed its
	 * options table by now, so only our tables are touched.
	 *
	 * @param WP_Site $site Old site.
	 * @return void
	 */
	public static function on_uninitialize_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::drop_tables();
		restore_current_blog();
	}
}

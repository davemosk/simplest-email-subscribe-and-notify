<?php
/**
 * Admin alerts when someone subscribes (confirms) or unsubscribes.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscriber alerts.
 */
class Sesan_Alerts {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'sesan_subscriber_confirmed', array( __CLASS__, 'on_confirmed' ) );
		add_action( 'sesan_subscriber_unsubscribed', array( __CLASS__, 'on_unsubscribed' ) );
		add_action( 'sesan_send_alert', array( __CLASS__, 'handle' ), 10, 4 );
	}

	/**
	 * Where alerts go: the alert address, else Reply-To, else From email,
	 * else the site's administration email address.
	 *
	 * @return string Address, or '' if none is valid.
	 */
	public static function recipient(): string {
		$email = (string) Sesan_Settings::get( 'alert_email' );
		return is_email( $email ) ? $email : self::fallback();
	}

	/**
	 * The address used when no alert address is set: Reply-To, else From
	 * email, else the site's administration email.
	 *
	 * @return string Address, or '' if none is valid.
	 */
	public static function fallback(): string {
		foreach ( array( 'reply_to', 'from_email' ) as $key ) {
			$email = (string) Sesan_Settings::get( $key );
			if ( is_email( $email ) ) {
				return $email;
			}
		}
		$admin = (string) get_option( 'admin_email' );
		return is_email( $admin ) ? $admin : '';
	}

	/**
	 * A subscriber confirmed.
	 *
	 * @param object $sub Subscriber.
	 * @return void
	 */
	public static function on_confirmed( $sub ): void {
		self::schedule( 'subscribed', $sub );
	}

	/**
	 * A subscriber unsubscribed.
	 *
	 * @param object $sub Subscriber.
	 * @return void
	 */
	public static function on_unsubscribed( $sub ): void {
		// Someone who never confirmed wasn't a subscriber, so there's nothing to report.
		if ( is_object( $sub ) && 'active' === ( $sub->status ?? '' ) ) {
			self::schedule( 'unsubscribed', $sub );
		}
	}

	/**
	 * Queue an alert for the next cron run, so the subscriber's page isn't slowed by mail.
	 *
	 * @param string $type subscribed or unsubscribed.
	 * @param object $sub  Subscriber.
	 * @return void
	 */
	private static function schedule( string $type, $sub ): void {
		if ( ! Sesan_Settings::get( 'alert_enabled' ) || '' === self::recipient() || ! is_object( $sub ) ) {
			return;
		}
		// WordPress drops an event identical (same args) to one already queued
		// within ten minutes, so on a site whose cron is delayed, a quick
		// subscribe-unsubscribe-resubscribe may produce no alert for the
		// resubscription. The count is computed at send time, so it stays right.
		wp_schedule_single_event(
			time(),
			'sesan_send_alert',
			array( $type, (string) $sub->email, (string) ( $sub->first_name ?? '' ), (string) ( $sub->last_name ?? '' ) )
		);
	}

	/**
	 * Drop queued alerts about an address (privacy erasure). Not done on an
	 * ordinary delete: unsubscribing deletes the row and queues its own alert.
	 *
	 * @param string $email Subscriber email.
	 * @return int Number of events removed.
	 */
	public static function unschedule_for( string $email ): int {
		$email   = Sesan_Subscribers::normalize_email( $email );
		$removed = 0;
		$crons   = _get_cron_array();
		if ( '' === $email ) {
			return 0;
		}
		foreach ( is_array( $crons ) ? $crons : array() as $timestamp => $hooks ) {
			foreach ( $hooks['sesan_send_alert'] ?? array() as $event ) {
				$args = array_values( (array) ( $event['args'] ?? array() ) );
				if ( Sesan_Subscribers::normalize_email( (string) ( $args[1] ?? '' ) ) === $email
					&& wp_unschedule_event( (int) $timestamp, 'sesan_send_alert', $event['args'] ) ) {
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Cron handler: send one alert.
	 *
	 * @param string $type       subscribed or unsubscribed.
	 * @param string $email      Subscriber email.
	 * @param string $first_name First name, or ''.
	 * @param string $last_name  Last name, or ''.
	 * @return void
	 */
	public static function handle( $type, $email, $first_name = '', $last_name = '' ): void {
		$to = self::recipient();
		if ( '' === $to || ! in_array( $type, array( 'subscribed', 'unsubscribed' ), true ) ) {
			return;
		}
		$email = (string) $email;
		$name  = trim( (string) $first_name . ' ' . (string) $last_name );
		$who   = '' !== $name ? $name . ' (' . $email . ')' : $email;
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$count = (int) Sesan_Subscribers::query(
			array(
				'status'   => 'active',
				'per_page' => 1,
			)
		)['total'];

		if ( 'subscribed' === $type ) {
			/* translators: 1: site name, 2: subscriber email address. */
			$subject = sprintf( __( '[%1$s] New subscriber: %2$s', 'simplest-email-subscribe-and-notify' ), $site, $email );
			/* translators: 1: subscriber name and/or email, 2: site name. */
			$line = sprintf( __( '%1$s subscribed to %2$s.', 'simplest-email-subscribe-and-notify' ), $who, $site );
		} else {
			/* translators: 1: site name, 2: subscriber email address. */
			$subject = sprintf( __( '[%1$s] Unsubscribed: %2$s', 'simplest-email-subscribe-and-notify' ), $site, $email );
			/* translators: 1: subscriber name and/or email, 2: site name. */
			$line = sprintf( __( '%1$s unsubscribed from %2$s.', 'simplest-email-subscribe-and-notify' ), $who, $site );
		}
		/* translators: %d: number of active subscribers. */
		$total = sprintf( _n( 'You now have %d subscriber.', 'You now have %d subscribers.', $count, 'simplest-email-subscribe-and-notify' ), $count );

		Sesan_Mailer::send_admin(
			$to,
			$subject,
			array( $line, $total ),
			array(
				'label' => __( 'Manage subscribers:', 'simplest-email-subscribe-and-notify' ),
				'url'   => admin_url( 'admin.php?page=' . Sesan_Admin_Subscribers::SLUG ),
			)
		);
	}
}

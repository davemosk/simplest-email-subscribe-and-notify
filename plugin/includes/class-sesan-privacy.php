<?php
/**
 * Privacy policy text, personal data exporter and eraser, daily cleanup.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Privacy tools.
 */
class Sesan_Privacy {

	const KEY = 'simplest-email-subscribe-and-notify';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'sesan_daily_cleanup', array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Suggest privacy policy text.
	 *
	 * @return void
	 */
	public static function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Simplest Email Subscribe and Notify', 'simplest-email-subscribe-and-notify' ),
			wp_kses_post( self::policy_text() )
		);
	}

	/**
	 * The suggested policy text.
	 *
	 * @return string
	 */
	public static function policy_text(): string {
		$paragraphs = array(
			__( 'When you subscribe by email, we store your email address, your subscription status, and the times you signed up and confirmed. We use this only to send you notifications about new posts.', 'simplest-email-subscribe-and-notify' ),
			__( 'If you give your name, we store it with your subscription and use it to greet you in emails.', 'simplest-email-subscribe-and-notify' ),
			__( 'We do no tracking. Emails contain no tracking pixels and links are not tracked.', 'simplest-email-subscribe-and-notify' ),
			__( 'Your data is deleted when you unsubscribe. Signups that are never confirmed are deleted after 7 days.', 'simplest-email-subscribe-and-notify' ),
			__( 'To limit abuse, signup requests store a keyed hash of your IP address for up to one hour, and of your email address for up to 24 hours. The addresses themselves are not stored in these records. We also count change-of-address requests per subscriber for 24 hours.', 'simplest-email-subscribe-and-notify' ),
			__( 'If you ask to change your address, the new address is held until the confirmation email is sent, normally within a minute.', 'simplest-email-subscribe-and-notify' ),
			__( 'When you subscribe or unsubscribe, the site owner may be emailed your name and email address. Until that email is sent, normally within a minute, a copy waits in the site\'s task queue.', 'simplest-email-subscribe-and-notify' ),
			__( 'If Cloudflare Turnstile is enabled, the signup form loads a script from Cloudflare and sends your response to Cloudflare for verification.', 'simplest-email-subscribe-and-notify' ),
			__( 'Email is sent through the mail service configured for this site.', 'simplest-email-subscribe-and-notify' ),
		);
		return '<p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>';
	}

	/**
	 * Register the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Email subscription', 'simplest-email-subscribe-and-notify' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Email subscription', 'simplest-email-subscribe-and-notify' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export a subscriber's data.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function export( $email ): array {
		$row  = Sesan_Subscribers::find_by_email( (string) $email );
		$data = array();
		if ( $row ) {
			$data[] = array(
				'group_id'    => 'sesan-subscription',
				'group_label' => __( 'Email subscription', 'simplest-email-subscribe-and-notify' ),
				'item_id'     => 'sesan-subscriber-' . $row->id,
				'data'        => array(
					array(
						'name'  => __( 'Email', 'simplest-email-subscribe-and-notify' ),
						'value' => $row->email,
					),
					array(
						'name'  => __( 'First name', 'simplest-email-subscribe-and-notify' ),
						'value' => $row->first_name,
					),
					array(
						'name'  => __( 'Last name', 'simplest-email-subscribe-and-notify' ),
						'value' => $row->last_name,
					),
					array(
						'name'  => __( 'Status', 'simplest-email-subscribe-and-notify' ),
						'value' => $row->status,
					),
					array(
						'name'  => __( 'Subscribed', 'simplest-email-subscribe-and-notify' ),
						'value' => $row->created_at,
					),
					array(
						'name'  => __( 'Confirmed', 'simplest-email-subscribe-and-notify' ),
						'value' => $row->confirmed_at ? $row->confirmed_at : '—',
					),
				),
			);
		}
		$wanted = Sesan_Subscribers::normalize_email( (string) $email );
		foreach ( Sesan_Mailer::pending_change_events() as $event ) {
			$is_owner = $row && $event['sub_id'] === (int) $row->id;
			if ( ! $is_owner && ( '' === $wanted || Sesan_Subscribers::normalize_email( $event['email'] ) !== $wanted ) ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'sesan-subscription',
				'group_label' => __( 'Email subscription', 'simplest-email-subscribe-and-notify' ),
				'item_id'     => 'sesan-pending-change-' . $event['sub_id'],
				'data'        => array(
					array(
						'name'  => __( 'Requested new email', 'simplest-email-subscribe-and-notify' ),
						'value' => $event['email'],
					),
					array(
						'name'  => __( 'Requested', 'simplest-email-subscribe-and-notify' ),
						'value' => gmdate( 'Y-m-d H:i:s', $event['timestamp'] ),
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erase a subscriber's data.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function erase( $email ): array {
		$row     = Sesan_Subscribers::find_by_email( (string) $email );
		$removed = Sesan_Mailer::unschedule_changes_to( (string) $email ) > 0;
		$removed = Sesan_Alerts::unschedule_for( (string) $email ) > 0 || $removed;
		if ( $row ) {
			Sesan_Mailer::unschedule_for_subscriber( (int) $row->id );
			Sesan_Subscribers::delete( (int) $row->id );
			$removed = true;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Daily cleanup: delete stale unconfirmed signups.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		Sesan_Subscribers::purge_stale_pending();
	}
}

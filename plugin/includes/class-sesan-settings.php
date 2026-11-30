<?php
/**
 * Plugin settings: defaults, access and sanitisation.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings stored in a single per-site option.
 */
class Sesan_Settings {

	const OPTION = 'sesan_settings';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'batch_size'           => 20,
			'turnstile_site_key'   => '',
			'turnstile_secret_key' => '',
			'ip_source'            => 'auto',
			/* translators: Default greeting line. Keep {first_name} exactly as it is. */
			'greeting'             => __( 'Hi {first_name},', 'simplest-email-subscribe-and-notify' ),
			'ask_first_name'       => true,
			'ask_last_name'        => true,
			/* translators: Default email subject. Keep {site_name} and {post_title} exactly as they are. */
			'subject'              => __( 'New post on {site_name}: {post_title}', 'simplest-email-subscribe-and-notify' ),
			/* translators: Default email intro. Keep {site_name} exactly as it is. */
			'intro'                => __( 'A new post has been published on {site_name}.', 'simplest-email-subscribe-and-notify' ),
			'post_body'            => 'excerpt',
			'button_label'         => __( 'Read the post', 'simplest-email-subscribe-and-notify' ),
			'signoff'              => '',
			/* translators: Default email footer. Keep {site_name} exactly as it is. */
			'footer'               => __( "You're receiving this because you subscribed to {site_name}.", 'simplest-email-subscribe-and-notify' ),
			'postal_address'       => '',
			'from_name'            => '',
			'from_email'           => '',
			'reply_to'             => '',
			'alert_enabled'        => true,
			'alert_email'          => '',
		);
	}

	/**
	 * Get one setting, falling back to its default.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$defaults = self::defaults();
		$saved    = get_option( self::OPTION, array() );
		if ( is_array( $saved ) && array_key_exists( $key, $saved ) ) {
			return $saved[ $key ];
		}
		return $defaults[ $key ] ?? null;
	}

	/**
	 * Sanitise submitted settings. Missing keys take their defaults, except
	 * ask_first_name, ask_last_name and alert_enabled, which keep their stored values.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( array $input ): array {
		$out     = self::defaults();
		$stored  = get_option( self::OPTION, array() );
		$current = array_merge( $out, is_array( $stored ) ? $stored : array() );

		if ( isset( $input['batch_size'] ) ) {
			$out['batch_size'] = max( 1, min( 500, (int) $input['batch_size'] ) );
		}
		if ( isset( $input['post_body'] ) && in_array( $input['post_body'], array( 'excerpt', 'more', 'full' ), true ) ) {
			$out['post_body'] = $input['post_body'];
		}
		if ( isset( $input['ip_source'] ) && in_array( $input['ip_source'], array( 'auto', 'direct', 'cloudflare', 'proxy' ), true ) ) {
			$out['ip_source'] = $input['ip_source'];
		}

		foreach ( array( 'turnstile_site_key', 'turnstile_secret_key', 'greeting', 'subject', 'intro', 'button_label', 'signoff', 'footer', 'postal_address' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
				$out[ $key ] = sanitize_textarea_field( (string) $input[ $key ] );
			}
		}
		foreach ( array( 'greeting', 'subject', 'button_label' ) as $key ) {
			$out[ $key ] = trim( preg_replace( '/\s*[\r\n]+\s*/', ' ', $out[ $key ] ) );
		}
		// The settings form posts a hidden "0"; a missing key keeps the stored value.
		$out['ask_first_name'] = array_key_exists( 'ask_first_name', $input ) ? ! empty( $input['ask_first_name'] ) : (bool) $current['ask_first_name'];
		$out['ask_last_name']  = array_key_exists( 'ask_last_name', $input ) ? ! empty( $input['ask_last_name'] ) : (bool) $current['ask_last_name'];
		$out['alert_enabled']  = array_key_exists( 'alert_enabled', $input ) ? ! empty( $input['alert_enabled'] ) : (bool) $current['alert_enabled'];
		foreach ( array( 'turnstile_site_key', 'turnstile_secret_key' ) as $key ) {
			$out[ $key ] = trim( $out[ $key ] );
		}

		// From name goes into a mail header: one line, no quotes or angle brackets.
		if ( isset( $input['from_name'] ) && is_scalar( $input['from_name'] ) ) {
			// Strip tags, then any leftover header-significant characters, before
			// sanitize_text_field (which would turn a lone "<" into "&lt;").
			$name             = str_replace( array( '"', '<', '>', '\\' ), '', wp_strip_all_tags( (string) $input['from_name'] ) );
			$name             = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( $name ) ) );
			$out['from_name'] = mb_substr( $name, 0, 100 );
		}
		foreach ( array( 'from_email', 'reply_to', 'alert_email' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
				$email       = sanitize_email( trim( (string) $input[ $key ] ) );
				$out[ $key ] = is_email( $email ) ? $email : '';
			}
		}

		// An empty secret keeps the stored one unless "Clear" was ticked.
		if ( '' === $out['turnstile_secret_key'] && empty( $input['turnstile_secret_clear'] ) && is_array( $stored ) && isset( $stored['turnstile_secret_key'] ) && is_string( $stored['turnstile_secret_key'] ) ) {
			$out['turnstile_secret_key'] = $stored['turnstile_secret_key'];
		}

		return $out;
	}
}

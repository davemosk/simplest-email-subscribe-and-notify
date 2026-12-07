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
			'post_body'            => 'more',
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
	 * Settings that change the signup form's HTML. Cached pages must be
	 * cleared when they change, or visitors get the old form: with Turnstile
	 * newly on, that form has no widget and every signup fails.
	 */
	const FORM_KEYS = array( 'turnstile_site_key', 'turnstile_secret_key', 'ask_first_name', 'ask_last_name' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'on_add' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'on_update' ), 10, 2 );
	}

	/**
	 * Option added.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 * @return void
	 */
	public static function on_add( $option, $value ): void {
		self::on_update( array(), $value );
	}

	/**
	 * Option updated: clear page caches if the form changed.
	 *
	 * @param mixed $old_value Old value.
	 * @param mixed $new_value New value.
	 * @return void
	 */
	public static function on_update( $old_value, $new_value ): void {
		$defaults = self::defaults();
		$old      = is_array( $old_value ) ? $old_value : array();
		$new      = is_array( $new_value ) ? $new_value : array();
		foreach ( self::FORM_KEYS as $key ) {
			$before = array_key_exists( $key, $old ) ? $old[ $key ] : $defaults[ $key ];
			$after  = array_key_exists( $key, $new ) ? $new[ $key ] : $defaults[ $key ];
			if ( $before != $after ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Stored booleans may come back as '1' or ''.
				self::purge_page_caches();
				return;
			}
		}
	}

	/**
	 * Ask the common page-cache plugins to clear the site's cached pages.
	 * Each call does nothing if that plugin isn't active.
	 *
	 * @return void
	 */
	public static function purge_page_caches(): void {
		do_action( 'wphb_clear_page_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hummingbird.
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache.
		do_action( 'cache_enabler_clear_complete_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Cache Enabler.
		do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain(); // WP Rocket.
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all(); // W3 Total Cache.
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache( get_current_blog_id() ); // WP Super Cache.
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache(); // SiteGround Optimizer.
		}
		/**
		 * Fires when the signup form changes, for other page caches to clear.
		 */
		do_action( 'sesan_purge_page_cache' );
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

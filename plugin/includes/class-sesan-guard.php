<?php
/**
 * Anti-abuse checks: client IP, rate limits, timing token, Turnstile.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guard helpers used by the signup form and manage page.
 */
class Sesan_Guard {

	/**
	 * Read a validated IP from a $_SERVER key.
	 *
	 * @param string $key    Server key.
	 * @param bool   $first  Take the first comma-separated entry.
	 * @return string Valid IP or ''.
	 */
	private static function server_ip( string $key, bool $first = false ): string {
		if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return '';
		}
		$value = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
		if ( $first ) {
			$parts = explode( ',', $value );
			$value = trim( $parts[0] );
		}
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/**
	 * Client IP according to the configured source.
	 *
	 * @return string
	 */
	public static function client_ip(): string {
		return self::client_ip_for( (string) Sesan_Settings::get( 'ip_source' ) );
	}

	/**
	 * Client IP as it would be read with a given source.
	 *
	 * @param string $source direct, cloudflare or proxy.
	 * @return string
	 */
	public static function client_ip_for( string $source ): string {
		$ip = '';
		if ( 'cloudflare' === $source ) {
			$ip = self::server_ip( 'HTTP_CF_CONNECTING_IP' );
		} elseif ( 'proxy' === $source ) {
			$ip = self::server_ip( 'HTTP_X_FORWARDED_FOR', true );
		}
		return '' !== $ip ? $ip : self::server_ip( 'REMOTE_ADDR' );
	}

	/**
	 * Count a hit in a fixed window; false once the limit is exceeded.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $key    Raw key (IP or email); keyed-hashed before storage.
	 * @param int    $limit  Max hits per window.
	 * @param int    $window Window length in seconds.
	 * @return bool
	 */
	public static function allow( string $bucket, string $key, int $limit, int $window ): bool {
		// Keyed so a leaked options table can't be brute-forced back to IPs or
		// addresses. 9 + 64 characters keeps the timeout option name well under 172.
		$name  = 'sesan_rl_' . hash_hmac( 'sha256', "$bucket|$key", wp_salt( 'nonce' ) );
		$now   = time();
		$state = get_transient( $name );
		if ( ! is_array( $state ) || ! isset( $state['count'], $state['reset_at'] ) || $state['reset_at'] <= $now ) {
			$state = array(
				'count'    => 0,
				'reset_at' => $now + $window,
			);
		}
		++$state['count'];
		set_transient( $name, $state, max( 1, $state['reset_at'] - $now ) );
		return $state['count'] <= $limit;
	}

	/**
	 * Signed timestamp token.
	 *
	 * @return string
	 */
	public static function issue_time_token(): string {
		$ts = time();
		return $ts . '.' . hash_hmac( 'sha256', "time|$ts", wp_salt( 'nonce' ) );
	}

	/**
	 * Validate a timing token.
	 *
	 * @param string $token Token.
	 * @return bool|null Null when absent.
	 */
	public static function check_time_token( string $token ): ?bool {
		if ( '' === $token ) {
			return null;
		}
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		$ts = (int) $parts[0];
		if ( ! hash_equals( hash_hmac( 'sha256', "time|$ts", wp_salt( 'nonce' ) ), $parts[1] ) ) {
			return false;
		}
		$age = time() - $ts;
		return $age >= 3 && $age <= DAY_IN_SECONDS;
	}

	/**
	 * Whether Turnstile is configured.
	 *
	 * @return bool
	 */
	public static function turnstile_enabled(): bool {
		return '' !== Sesan_Settings::get( 'turnstile_site_key' ) && '' !== Sesan_Settings::get( 'turnstile_secret_key' );
	}

	/**
	 * Verify a Turnstile response.
	 *
	 * @param string $response Widget response token.
	 * @param string $ip       Client IP.
	 * @return bool
	 */
	public static function verify_turnstile( string $response, string $ip ): bool {
		$secret = (string) Sesan_Settings::get( 'turnstile_secret_key' );
		if ( '' === $response || '' === $secret ) {
			return false;
		}
		$body = array(
			'secret'   => $secret,
			'response' => $response,
		);
		if ( '' !== $ip ) {
			$body['remoteip'] = $ip;
		}
		$result = wp_remote_post(
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Optional Turnstile verification, disclosed in readme.txt.
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'timeout' => 10,
				'body'    => $body,
			)
		);
		if ( is_wp_error( $result ) ) {
			return false;
		}
		$data = json_decode( wp_remote_retrieve_body( $result ), true );
		return is_array( $data ) && true === ( $data['success'] ?? null );
	}
}

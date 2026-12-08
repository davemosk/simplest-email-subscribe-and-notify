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
	 * Turnstile action set on the signup widget and required in siteverify's
	 * answer, so a token from another form using the same site key is refused.
	 */
	const TURNSTILE_ACTION = 'sesan-subscribe';

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/),
	 * checked 2026-11-30. Filterable via `sesan_cloudflare_ranges`.
	 */
	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Read a raw $_SERVER value as a sanitized string.
	 *
	 * @param string $key Server key.
	 * @return string
	 */
	private static function server_value( string $key ): string {
		if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
	}

	/**
	 * Read a validated IP from a $_SERVER key.
	 *
	 * @param string $key Server key.
	 * @return string Valid IP or ''.
	 */
	private static function server_ip( string $key ): string {
		return self::valid_ip( self::server_value( $key ) );
	}

	/**
	 * Validate an IP, unwrapping IPv4-mapped IPv6 (::ffff:a.b.c.d) to plain IPv4.
	 *
	 * @param string $value Candidate.
	 * @return string Valid IP or ''.
	 */
	private static function valid_ip( string $value ): string {
		$value = trim( $value );
		if ( 0 === stripos( $value, '::ffff:' ) && false !== filter_var( substr( $value, 7 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$value = substr( $value, 7 );
		}
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/**
	 * For the manual proxy option: the rightmost public X-Forwarded-For
	 * address, which a trusted proxy appended. Entries further left can be set
	 * by the client, so they are never used. If that hop is a Cloudflare edge,
	 * the visitor is Cloudflare's CF-Connecting-IP (Cloudflare sets it itself);
	 * walking further left would let traffic sent through anyone's Cloudflare
	 * zone or Worker pick the address.
	 *
	 * @return string Valid public IP or ''.
	 */
	private static function forwarded_ip(): string {
		$parts = array_reverse( explode( ',', self::server_value( 'HTTP_X_FORWARDED_FOR' ) ) );
		foreach ( $parts as $part ) {
			$ip = self::valid_ip( $part );
			if ( '' === $ip || self::is_private_ip( $ip ) ) {
				continue;
			}
			return self::is_cloudflare_ip( $ip ) ? self::server_ip( 'HTTP_CF_CONNECTING_IP' ) : $ip;
		}
		return '';
	}

	/**
	 * Whether an IP is private, loopback or link-local (i.e. a local proxy hop).
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_private_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE ) ) {
			return true;
		}
		foreach ( array( '127.0.0.0/8', '169.254.0.0/16', '::1/128', 'fe80::/10' ) as $range ) {
			if ( self::ip_in_range( $ip, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an IP is inside a CIDR range (IPv4 or IPv6).
	 *
	 * @param string $ip    IP address.
	 * @param string $range CIDR, e.g. 104.16.0.0/13.
	 * @return bool
	 */
	public static function ip_in_range( string $ip, string $range ): bool {
		$parts = explode( '/', $range, 2 );
		$addr  = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input just means "not in range".
		$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- As above.
		if ( false === $addr || false === $net || strlen( $addr ) !== strlen( $net ) ) {
			return false;
		}
		$max = strlen( $net ) * 8;
		if ( ! isset( $parts[1] ) ) {
			$bits = $max;
		} elseif ( ctype_digit( $parts[1] ) && (int) $parts[1] <= $max ) {
			$bits = (int) $parts[1];
		} else {
			return false; // Malformed prefix: never match, so a typo can't widen trust.
		}
		$full = intdiv( $bits, 8 );
		if ( substr( $addr, 0, $full ) !== substr( $net, 0, $full ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $addr[ $full ] ) & $mask ) === ( ord( $net[ $full ] ) & $mask );
	}

	/**
	 * Whether an IP belongs to Cloudflare's edge network.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_cloudflare_ip( string $ip ): bool {
		/**
		 * Filter Cloudflare's edge ranges used by the Automatic IP source.
		 *
		 * @param string[] $ranges CIDR ranges.
		 */
		$ranges = (array) apply_filters( 'sesan_cloudflare_ranges', self::CLOUDFLARE_RANGES );
		foreach ( $ranges as $range ) {
			if ( self::ip_in_range( $ip, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Work out how visitors reach this server, and the visitor IP that implies.
	 * Only unforgeable signals are used: the connection address itself. A
	 * Cloudflare header is trusted only when Cloudflare is the connecting peer;
	 * behind a local proxy nothing forwarded is trusted, because a proxy that
	 * doesn't append to X-Forwarded-For passes the client's value through.
	 *
	 * @return array{source:string,ip:string} source is cloudflare, local_proxy or direct.
	 */
	private static function detect(): array {
		$remote = self::server_ip( 'REMOTE_ADDR' );
		if ( '' !== $remote && self::is_cloudflare_ip( $remote ) ) {
			$cf = self::server_ip( 'HTTP_CF_CONNECTING_IP' );
			if ( '' !== $cf ) {
				return array(
					'source' => 'cloudflare',
					'ip'     => $cf,
				);
			}
		}
		if ( '' !== $remote && self::is_private_ip( $remote ) && '' !== self::server_value( 'HTTP_X_FORWARDED_FOR' ) ) {
			return array(
				'source' => 'local_proxy',
				'ip'     => $remote,
			);
		}
		return array(
			'source' => 'direct',
			'ip'     => $remote,
		);
	}

	/**
	 * What the Automatic source currently detects: cloudflare, local_proxy or direct.
	 *
	 * @return string
	 */
	public static function detected_source(): string {
		return self::detect()['source'];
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
	 * @param string $source auto, direct, cloudflare or proxy.
	 * @return string
	 */
	public static function client_ip_for( string $source ): string {
		if ( 'auto' === $source ) {
			return self::detect()['ip'];
		}
		$ip = '';
		if ( 'cloudflare' === $source ) {
			$ip = self::server_ip( 'HTTP_CF_CONNECTING_IP' );
		} elseif ( 'proxy' === $source ) {
			$ip = self::forwarded_ip();
		}
		return '' !== $ip ? $ip : self::server_ip( 'REMOTE_ADDR' );
	}

	/**
	 * The rate-limit key for an IP. An IPv6 client usually controls a whole
	 * /64 and can pick a new address per request, so IPv6 is keyed by its /64.
	 *
	 * @param string $ip IP address.
	 * @return string
	 */
	public static function rate_key( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$bin = (string) inet_pton( $ip );
		if ( str_starts_with( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $bin, 12 ) ); // IPv4-mapped.
		}
		return inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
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
		if ( ! is_array( $data ) || true !== ( $data['success'] ?? null ) ) {
			return false;
		}
		// Cloudflare's dummy test secrets answer with a fixed hostname and no
		// action, so the checks below would make local testing impossible.
		if ( preg_match( '/^[123]x0{31}AA$/', $secret ) ) {
			return true;
		}
		$host   = self::bare_host( (string) ( $data['hostname'] ?? '' ) );
		$action = (string) ( $data['action'] ?? '' );
		return self::TURNSTILE_ACTION === $action && '' !== $host && in_array( $host, self::turnstile_hostnames(), true );
	}

	/**
	 * Hostnames the signup form is served from: the site and WordPress
	 * addresses, compared without case or a leading "www.".
	 *
	 * @return string[]
	 */
	private static function turnstile_hostnames(): array {
		$hosts = array(
			(string) wp_parse_url( home_url(), PHP_URL_HOST ),
			(string) wp_parse_url( site_url(), PHP_URL_HOST ),
		);
		/**
		 * Filters the hostnames a Turnstile token may come from. Add one if
		 * the form is served on a domain other than the site's own.
		 *
		 * @param string[] $hosts Hostnames.
		 */
		$hosts = (array) apply_filters( 'sesan_turnstile_hostnames', $hosts );
		return array_values( array_filter( array_map( array( __CLASS__, 'bare_host' ), array_map( 'strval', $hosts ) ) ) );
	}

	/**
	 * Lowercase a hostname and drop a leading "www.".
	 *
	 * @param string $host Hostname.
	 * @return string
	 */
	private static function bare_host( string $host ): string {
		$host = strtolower( trim( $host ) );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}

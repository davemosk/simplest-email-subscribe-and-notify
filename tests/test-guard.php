<?php
/**
 * Guard tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Guard.
 */
class Sesan_Test_Guard extends WP_UnitTestCase {

	/**
	 * Saved $_SERVER values.
	 *
	 * @var array
	 */
	private $saved = array();

	private const KEYS = array( 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR' );

	public function set_up() {
		parent::set_up();
		foreach ( self::KEYS as $k ) {
			$this->saved[ $k ] = $_SERVER[ $k ] ?? null;
			unset( $_SERVER[ $k ] );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
	}

	public function tear_down() {
		foreach ( self::KEYS as $k ) {
			if ( null === $this->saved[ $k ] ) {
				unset( $_SERVER[ $k ] );
			} else {
				$_SERVER[ $k ] = $this->saved[ $k ];
			}
		}
		delete_option( Sesan_Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Expected transient name for a rate-limit bucket and key.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key.
	 * @return string
	 */
	private function rl_name( string $bucket, string $key ): string {
		return 'sesan_rl_' . hash_hmac( 'sha256', "$bucket|$key", wp_salt( 'nonce' ) );
	}

	private function source( string $source ) {
		update_option( Sesan_Settings::OPTION, array( 'ip_source' => $source ) );
	}

	public function test_direct_ignores_forwarded_headers() {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '1.2.3.4';
		$this->source( 'direct' );
		$this->assertSame( '203.0.113.5', Sesan_Guard::client_ip() );
	}

	public function test_cloudflare_uses_header() {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '1.2.3.4';
		$this->source( 'cloudflare' );
		$this->assertSame( '1.2.3.4', Sesan_Guard::client_ip() );
	}

	public function test_cloudflare_missing_header_falls_back() {
		$this->source( 'cloudflare' );
		$this->assertSame( '203.0.113.5', Sesan_Guard::client_ip() );
	}

	public function test_proxy_takes_rightmost_public_forwarded() {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 10.0.0.1';
		$this->source( 'proxy' );
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
	}

	public function test_proxy_ignores_spoofed_leading_entries() {
		// The client can send any X-Forwarded-For; the proxy appends the real peer last.
		$_SERVER['REMOTE_ADDR']          = '10.0.0.2';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 198.51.100.7';
		$this->source( 'proxy' );
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
	}

	public function test_proxy_skips_private_hops_from_the_right() {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 10.0.0.9, 192.168.1.4';
		$this->source( 'proxy' );
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
	}

	public function test_is_cloudflare_ip() {
		$this->assertTrue( Sesan_Guard::is_cloudflare_ip( '173.245.48.10' ) );
		$this->assertTrue( Sesan_Guard::is_cloudflare_ip( '104.23.255.255' ) );
		$this->assertTrue( Sesan_Guard::is_cloudflare_ip( '2606:4700::1' ) );
		$this->assertTrue( Sesan_Guard::is_cloudflare_ip( '2a06:98c7:ffff::1' ) );
		$this->assertTrue( Sesan_Guard::is_cloudflare_ip( '104.27.255.255' ) );
		$this->assertFalse( Sesan_Guard::is_cloudflare_ip( '104.28.0.0' ), 'Just outside 104.24.0.0/14.' );
		$this->assertFalse( Sesan_Guard::is_cloudflare_ip( '2a06:98c8::1' ), 'Just outside 2a06:98c0::/29.' );
		$this->assertFalse( Sesan_Guard::is_cloudflare_ip( '203.0.113.5' ) );
		$this->assertFalse( Sesan_Guard::is_cloudflare_ip( '2606:4701::1' ) );
		$this->assertFalse( Sesan_Guard::is_cloudflare_ip( 'not-an-ip' ) );
	}

	public function test_cloudflare_ranges_filterable() {
		$filter = function () {
			return array( '203.0.113.0/24' );
		};
		add_filter( 'sesan_cloudflare_ranges', $filter );
		$this->assertTrue( Sesan_Guard::is_cloudflare_ip( '203.0.113.5' ) );
		$this->assertFalse( Sesan_Guard::is_cloudflare_ip( '173.245.48.10' ) );
		remove_filter( 'sesan_cloudflare_ranges', $filter );
	}

	public function test_auto_trusts_cloudflare_header_only_from_cloudflare() {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
		$this->source( 'auto' );
		$_SERVER['REMOTE_ADDR'] = '173.245.48.10';
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
		$this->assertSame( 'cloudflare', Sesan_Guard::detected_source() );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		$this->assertSame( '203.0.113.5', Sesan_Guard::client_ip(), 'A forged CF header from a non-Cloudflare peer is ignored.' );
		$this->assertSame( 'direct', Sesan_Guard::detected_source() );
	}

	public function test_auto_local_proxy_does_not_trust_forwarded_headers() {
		// A local proxy might not append to X-Forwarded-For, so its contents may be
		// client-controlled. Automatic must not be steerable by the client.
		$_SERVER['REMOTE_ADDR']           = '127.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '6.6.6.6, 173.245.48.1';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '6.6.6.6';
		$this->source( 'auto' );
		$this->assertSame( '127.0.0.1', Sesan_Guard::client_ip() );
		$this->assertSame( 'local_proxy', Sesan_Guard::detected_source() );
	}

	public function test_auto_private_peer_with_only_private_forwarded() {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.2';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.9, 192.168.1.4';
		$this->source( 'auto' );
		$this->assertSame( '10.0.0.2', Sesan_Guard::client_ip() );
		$this->assertSame( 'local_proxy', Sesan_Guard::detected_source() );
	}

	public function test_auto_cloudflare_peer_without_header_uses_peer() {
		$_SERVER['REMOTE_ADDR'] = '173.245.48.10';
		$this->source( 'auto' );
		$this->assertSame( '173.245.48.10', Sesan_Guard::client_ip() );
		$this->assertSame( 'direct', Sesan_Guard::detected_source() );
	}

	public function test_auto_ipv4_mapped_cloudflare_peer_is_recognised() {
		$_SERVER['REMOTE_ADDR']           = '::ffff:173.245.48.10';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
		$this->source( 'auto' );
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
		$this->assertSame( 'cloudflare', Sesan_Guard::detected_source() );
	}

	public function test_auto_ipv4_mapped_private_peer_is_local_proxy() {
		$_SERVER['REMOTE_ADDR']          = '::ffff:127.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
		$this->source( 'auto' );
		$this->assertSame( '127.0.0.1', Sesan_Guard::client_ip() );
		$this->assertSame( 'local_proxy', Sesan_Guard::detected_source() );
	}

	public function test_auto_without_remote_addr() {
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->source( 'auto' );
		$this->assertSame( '', Sesan_Guard::client_ip() );
		$this->assertSame( 'direct', Sesan_Guard::detected_source() );
	}

	public function test_proxy_cloudflare_edge_hop_uses_cloudflare_header() {
		// Cloudflare -> public load balancer -> PHP: the LB appends Cloudflare's edge,
		// and Cloudflare itself sets CF-Connecting-IP.
		$_SERVER['REMOTE_ADDR']           = '203.0.113.20';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '198.51.100.7, 172.64.0.9';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
		$this->source( 'proxy' );
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
	}

	public function test_proxy_does_not_walk_past_cloudflare_hop() {
		// Traffic sent via someone else's Cloudflare zone or a Worker: the entry left
		// of the Cloudflare hop is attacker-controlled and must never be used.
		$_SERVER['REMOTE_ADDR']           = '203.0.113.20';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '6.6.6.6, 172.64.0.9';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.99';
		$this->source( 'proxy' );
		$this->assertSame( '192.0.2.99', Sesan_Guard::client_ip() );
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$this->assertSame( '203.0.113.20', Sesan_Guard::client_ip(), 'Without a Cloudflare header, fall back to the connection.' );
	}

	public function test_ip_in_range_boundaries_and_malformed_ranges() {
		$this->assertTrue( Sesan_Guard::ip_in_range( '1.2.3.4', '0.0.0.0/0' ) );
		$this->assertTrue( Sesan_Guard::ip_in_range( '1.2.3.4', '1.2.3.4/32' ) );
		$this->assertFalse( Sesan_Guard::ip_in_range( '1.2.3.5', '1.2.3.4/32' ) );
		$this->assertTrue( Sesan_Guard::ip_in_range( '2001:db8::1', '2001:db8::1/128' ) );
		$this->assertTrue( Sesan_Guard::ip_in_range( '2001:db8:7fff::1', '2001:db8::/33' ) );
		$this->assertFalse( Sesan_Guard::ip_in_range( '2001:db8:8000::1', '2001:db8::/33' ) );
		$this->assertFalse( Sesan_Guard::ip_in_range( '1.2.3.4', '2001:db8::/32' ), 'Mixed families never match.' );
		foreach ( array( '1.2.3.0/', '1.2.3.0/abc', '1.2.3.0/-1', '1.2.3.0/33', 'garbage/8' ) as $bad ) {
			$this->assertFalse( Sesan_Guard::ip_in_range( '1.2.3.4', $bad ), "Malformed range $bad must not match." );
		}
		$this->assertFalse( Sesan_Guard::ip_in_range( '2001:db8::1', '2001:db8::/129' ), 'Prefix longer than 128 bits must not match.' );
	}

	public function test_auto_public_peer_ignores_forwarded_headers() {
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '6.6.6.6';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '6.6.6.6';
		$this->source( 'auto' );
		$this->assertSame( '203.0.113.5', Sesan_Guard::client_ip() );
		$this->assertSame( 'direct', Sesan_Guard::detected_source() );
	}

	public function test_auto_private_peer_without_forwarded_uses_peer() {
		$_SERVER['REMOTE_ADDR'] = '192.168.1.10';
		$this->source( 'auto' );
		$this->assertSame( '192.168.1.10', Sesan_Guard::client_ip() );
		$this->assertSame( 'direct', Sesan_Guard::detected_source() );
	}

	public function test_auto_is_the_default() {
		delete_option( Sesan_Settings::OPTION );
		$this->assertSame( 'auto', Sesan_Settings::get( 'ip_source' ) );
	}

	public function test_invalid_header_ip_falls_back() {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
		$this->source( 'cloudflare' );
		$this->assertSame( '203.0.113.5', Sesan_Guard::client_ip() );
	}

	public function test_no_ip_returns_empty() {
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( '', Sesan_Guard::client_ip() );
	}

	public function test_rate_key_groups_ipv6_by_64() {
		$this->assertSame( '203.0.113.7', Sesan_Guard::rate_key( '203.0.113.7' ) );
		$this->assertSame( '2001:db8:1:2::/64', Sesan_Guard::rate_key( '2001:db8:1:2:aaaa:bbbb:cccc:dddd' ) );
		$this->assertSame( Sesan_Guard::rate_key( '2001:db8:1:2::1' ), Sesan_Guard::rate_key( '2001:DB8:1:2:ffff::' ) );
		$this->assertNotSame( Sesan_Guard::rate_key( '2001:db8:1:2::1' ), Sesan_Guard::rate_key( '2001:db8:1:3::1' ) );
		$this->assertSame( '203.0.113.7', Sesan_Guard::rate_key( '::ffff:203.0.113.7' ) );
		$this->assertSame( '', Sesan_Guard::rate_key( '' ) );
	}

	public function test_allow_limits() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( Sesan_Guard::allow( 'signup', 'ip', 5, HOUR_IN_SECONDS ) );
		}
		$this->assertFalse( Sesan_Guard::allow( 'signup', 'ip', 5, HOUR_IN_SECONDS ) );
	}

	public function test_allow_stores_keyed_hash_only() {
		Sesan_Guard::allow( 'signup', '198.51.100.9', 5, HOUR_IN_SECONDS );
		$name = $this->rl_name( 'signup', '198.51.100.9' );
		$this->assertIsArray( get_transient( $name ) );
		$this->assertFalse( get_transient( 'sesan_rl_' . md5( 'signup|198.51.100.9' ) ) );
		$this->assertLessThanOrEqual( 172, strlen( '_transient_timeout_' . $name ) );
	}

	public function test_allow_window_is_fixed_from_first_hit() {
		$name = $this->rl_name( 'w', 'k' );
		Sesan_Guard::allow( 'w', 'k', 5, 1000 );
		$first = get_option( '_transient_timeout_' . $name );
		// Simulate time passing by moving the stored expiry closer.
		$value             = get_transient( $name );
		$value['reset_at'] = time() + 500;
		set_transient( $name, $value, 500 );
		Sesan_Guard::allow( 'w', 'k', 5, 1000 );
		$second = (int) get_option( '_transient_timeout_' . $name );
		$this->assertLessThanOrEqual( time() + 500, $second );
		$this->assertLessThan( $first, $second );
	}

	public function test_allow_expired_window_starts_fresh() {
		$name = $this->rl_name( 'x', 'k' );
		set_transient(
			$name,
			array(
				'count'    => 99,
				'reset_at' => time() - 10,
			),
			HOUR_IN_SECONDS
		);
		$this->assertTrue( Sesan_Guard::allow( 'x', 'k', 5, 1000 ) );
		$this->assertSame( 1, get_transient( $name )['count'] );
	}

	public function test_time_token_too_fast() {
		$this->assertFalse( Sesan_Guard::check_time_token( Sesan_Guard::issue_time_token() ) );
	}

	private function token_at( int $ts ): string {
		return $ts . '.' . hash_hmac( 'sha256', "time|$ts", wp_salt( 'nonce' ) );
	}

	public function test_time_token_ok() {
		$this->assertTrue( Sesan_Guard::check_time_token( $this->token_at( time() - 10 ) ) );
	}

	public function test_time_token_too_old() {
		$this->assertFalse( Sesan_Guard::check_time_token( $this->token_at( time() - DAY_IN_SECONDS - 10 ) ) );
	}

	public function test_time_token_forged() {
		$this->assertFalse( Sesan_Guard::check_time_token( ( time() - 10 ) . '.deadbeef' ) );
		$this->assertFalse( Sesan_Guard::check_time_token( 'garbage' ) );
	}

	public function test_time_token_absent() {
		$this->assertNull( Sesan_Guard::check_time_token( '' ) );
	}

	public function test_turnstile_enabled_needs_both_keys() {
		$this->assertFalse( Sesan_Guard::turnstile_enabled() );
		update_option( Sesan_Settings::OPTION, array( 'turnstile_site_key' => 'a' ) );
		$this->assertFalse( Sesan_Guard::turnstile_enabled() );
		update_option(
			Sesan_Settings::OPTION,
			array(
				'turnstile_site_key'   => 'a',
				'turnstile_secret_key' => 'b',
			)
		);
		$this->assertTrue( Sesan_Guard::turnstile_enabled() );
	}

	public function test_turnstile_success_and_failure() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'sekrit' ) );
		$body = '';
		$resp = '{"success":true}';
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$body, &$resp ) {
				$body = $args['body'];
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => $resp,
					'headers'  => array(),
					'cookies'  => array(),
				);
			},
			10,
			2
		);
		$resp = $this->siteverify_ok();
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '1.2.3.4' ) );
		$this->assertSame( 'sekrit', $body['secret'] );
		$this->assertSame( 'tok', $body['response'] );
		$resp = '{"success":false}';
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '1.2.3.4' ) );
		$resp = $this->siteverify_ok();
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '' ) );
		$this->assertArrayNotHasKey( 'remoteip', $body );
	}

	public function test_turnstile_empty_response_or_secret_makes_no_request() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => '{"success":true}',
					'headers'  => array(),
					'cookies'  => array(),
				);
			}
		);
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'sekrit' ) );
		$this->assertFalse( Sesan_Guard::verify_turnstile( '', '1.2.3.4' ) );
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => '' ) );
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '1.2.3.4' ) );
		$this->assertSame( 0, $requests );
	}

	public function test_turnstile_network_error_fails() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'sekrit' ) );
		add_filter(
			'pre_http_request',
			function () {
				return new WP_Error( 'x', 'down' );
			}
		);
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '1.2.3.4' ) );
	}

	/**
	 * A successful siteverify answer for this site's form.
	 *
	 * @param array $over Fields to change.
	 * @return string JSON.
	 */
	private function siteverify_ok( array $over = array() ): string {
		return (string) wp_json_encode(
			array_merge(
				array(
					'success'  => true,
					'hostname' => wp_parse_url( home_url(), PHP_URL_HOST ),
					'action'   => Sesan_Guard::TURNSTILE_ACTION,
				),
				$over
			)
		);
	}

	/**
	 * Stub siteverify with a changeable answer.
	 *
	 * @param string $resp Answer, by reference.
	 */
	private function stub_siteverify( string &$resp ): void {
		add_filter(
			'pre_http_request',
			static function () use ( &$resp ) {
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => $resp,
					'headers'  => array(),
					'cookies'  => array(),
				);
			}
		);
	}

	public function test_turnstile_checks_hostname() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'sekrit' ) );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$resp = '';
		$this->stub_siteverify( $resp );

		$resp = $this->siteverify_ok( array( 'hostname' => 'evil.example.net' ) );
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '' ), 'A token solved on another site is refused.' );
		$resp = $this->siteverify_ok( array( 'hostname' => '' ) );
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '' ) );
		$resp = '{"success":true,"action":"sesan-subscribe"}';
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '' ), 'Missing hostname is refused.' );

		$resp = $this->siteverify_ok( array( 'hostname' => strtoupper( $host ) ) );
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '' ), 'Case is ignored.' );
		$resp = $this->siteverify_ok( array( 'hostname' => 'www.' . $host ) );
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '' ), 'www. and bare domain are the same site.' );

		$resp = $this->siteverify_ok( array( 'hostname' => 'alias.example.net' ) );
		$extra = static function ( array $hosts ): array {
			$hosts[] = 'alias.example.net';
			return $hosts;
		};
		add_filter( 'sesan_turnstile_hostnames', $extra );
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '' ), 'The filter can add hostnames.' );
		remove_filter( 'sesan_turnstile_hostnames', $extra );
	}

	public function test_turnstile_checks_action() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'sekrit' ) );
		$resp = '';
		$this->stub_siteverify( $resp );

		$resp = $this->siteverify_ok( array( 'action' => 'login' ) );
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '' ), "Another form's token is refused." );
		$resp = $this->siteverify_ok( array( 'action' => '' ) );
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '' ) );
	}

	public function test_turnstile_dummy_test_secret_skips_hostname_and_action() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => '1x0000000000000000000000000000000AA' ) );
		$resp = '{"success":true,"hostname":"example.com","action":""}';
		$this->stub_siteverify( $resp );
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '' ), "Cloudflare's always-pass test secret works for local testing." );
		$resp = '{"success":false}';
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '' ) );
	}
}


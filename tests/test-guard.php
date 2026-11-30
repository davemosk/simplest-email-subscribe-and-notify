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

	public function test_proxy_takes_first_forwarded() {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 10.0.0.1';
		$this->source( 'proxy' );
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip() );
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
		$this->assertTrue( Sesan_Guard::verify_turnstile( 'tok', '1.2.3.4' ) );
		$this->assertSame( 'sekrit', $body['secret'] );
		$this->assertSame( 'tok', $body['response'] );
		$resp = '{"success":false}';
		$this->assertFalse( Sesan_Guard::verify_turnstile( 'tok', '1.2.3.4' ) );
		$resp = '{"success":true}';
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
}

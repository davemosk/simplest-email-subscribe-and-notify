<?php
/**
 * Signup tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Signup.
 */
class Sesan_Test_Signup extends WP_UnitTestCase {

	/**
	 * Reset settings and mail capture.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Sesan_Settings::OPTION );
		reset_phpmailer_instance();
		add_filter(
			'wp_mail_from',
			static function () {
				return 'site@example.com';
			}
		);
		add_filter( 'sesan_exit_after_redirect', '__return_false' );
		wp_unschedule_hook( 'sesan_send_confirmation' );
	}

	/**
	 * Args of every scheduled event for a hook.
	 *
	 * @param string $hook Hook.
	 * @return array[]
	 */
	private function events( string $hook ): array {
		$found = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( $hooks[ $hook ] ?? array() as $event ) {
				$found[] = $event['args'];
			}
		}
		return $found;
	}

	/**
	 * Number of emails captured so far.
	 *
	 * @return int
	 */
	private function mail_count(): int {
		return count( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Unique value per call.
	 *
	 * @param string $prefix Prefix.
	 * @return string
	 */
	private function uniq( string $prefix ): string {
		static $n = 0;
		return $prefix . ( ++$n ) . '-' . wp_generate_password( 6, false );
	}

	/**
	 * Unique email.
	 *
	 * @return string
	 */
	private function email(): string {
		return strtolower( $this->uniq( 'u' ) ) . '@example.com';
	}

	/**
	 * Unique IP.
	 *
	 * @return string
	 */
	private function ip(): string {
		static $n = 0;
		return '203.0.113.' . ( ++$n % 250 + 1 ) . '';
	}

	/**
	 * Valid, old-enough token.
	 *
	 * @return string
	 */
	private function old_token(): string {
		$ts = time() - 60;
		return $ts . '.' . hash_hmac( 'sha256', "time|$ts", wp_salt( 'nonce' ) );
	}

	/**
	 * New address created pending; the confirmation is scheduled, not sent in the request.
	 */
	public function test_new_address_created_pending_and_scheduled() {
		$email = $this->email();
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		$sub = Sesan_Subscribers::find_by_email( $email );
		$this->assertSame( 'pending', $sub->status );
		$this->assertSame( 0, $this->mail_count() );
		$this->assertSame( array( array( $sub->id ) ), $this->events( 'sesan_send_confirmation' ) );

		do_action( 'sesan_send_confirmation', $sub->id );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 1, $this->mail_count() );
		$this->assertSame( array( $email ), array_column( $mailer->getToAddresses(), 0 ) );
		$this->assertStringContainsString( 'Confirm your subscription', $mailer->get_sent()->subject );
	}

	/**
	 * Resend schedules one event and sends nothing in the request.
	 */
	public function test_resent_schedules_and_sends_nothing() {
		$email = $this->email();
		$sub   = Sesan_Subscribers::create( $email, 'pending' );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		$this->assertSame( 0, $this->mail_count() );
		$this->assertSame( array( array( $sub->id ) ), $this->events( 'sesan_send_confirmation' ) );
	}

	/**
	 * Capped resend sends and schedules nothing.
	 */
	public function test_capped_sends_nothing() {
		$email = $this->email();
		Sesan_Subscribers::create( $email, 'pending' );
		for ( $i = 0; $i < 3; $i++ ) {
			Sesan_Signup::process( array( 'email' => $email ), $this->ip() );
		}
		wp_unschedule_hook( 'sesan_send_confirmation' );
		$this->assertSame( 'capped', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		$this->assertSame( 0, $this->mail_count() );
		$this->assertSame( array(), $this->events( 'sesan_send_confirmation' ) );
	}

	/**
	 * The handler does nothing for a deleted subscriber.
	 */
	public function test_confirmation_handler_skips_deleted() {
		$sub = Sesan_Subscribers::create( $this->email(), 'pending' );
		Sesan_Subscribers::delete( $sub->id );
		do_action( 'sesan_send_confirmation', $sub->id );
		$this->assertSame( 0, $this->mail_count() );
	}

	/**
	 * The handler does nothing once the subscriber is active.
	 */
	public function test_confirmation_handler_skips_active() {
		$sub = Sesan_Subscribers::create( $this->email(), 'pending' );
		Sesan_Subscribers::activate( $sub->id );
		do_action( 'sesan_send_confirmation', $sub->id );
		$this->assertSame( 0, $this->mail_count() );
	}

	/**
	 * Invalid email.
	 */
	public function test_invalid_email() {
		$this->assertSame( 'invalid', Sesan_Signup::process( array( 'email' => 'nope' ), $this->ip() ) );
		$this->assertSame( 'invalid', Sesan_Signup::process( array(), $this->ip() ) );
	}

	/**
	 * Honeypot.
	 */
	public function test_honeypot_blocks() {
		$email = $this->email();
		$this->assertSame( 'blocked', Sesan_Signup::process( array( 'email' => $email, 'website' => 'http://spam' ), $this->ip() ) );
		$this->assertNull( Sesan_Subscribers::find_by_email( $email ) );
	}

	/**
	 * Too-fast token.
	 */
	public function test_fast_token_blocks() {
		$ts    = time();
		$token = $ts . '.' . hash_hmac( 'sha256', "time|$ts", wp_salt( 'nonce' ) );
		$this->assertSame( 'blocked', Sesan_Signup::process( array( 'email' => $this->email(), 'sesan_t' => $token ), $this->ip() ) );
		$this->assertSame( 'blocked', Sesan_Signup::process( array( 'email' => $this->email(), 'sesan_t' => 'garbage' ), $this->ip() ) );
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $this->email(), 'sesan_t' => $this->old_token() ), $this->ip() ) );
	}

	/**
	 * No-JS path.
	 */
	public function test_missing_token_allowed() {
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $this->email(), 'sesan_t' => '' ), $this->ip() ) );
	}

	/**
	 * Sixth signup from one IP is limited.
	 */
	public function test_ip_rate_limit_sixth_limited() {
		$ip = $this->ip();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $this->email() ), $ip ) );
		}
		$this->assertSame( 'limited', Sesan_Signup::process( array( 'email' => $this->email() ), $ip ) );
	}

	/**
	 * Resends capped at three.
	 */
	public function test_pending_resend_capped_after_three() {
		$email = $this->email();
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		// The first confirmation counts, so three emails in all per day.
		for ( $i = 0; $i < 2; $i++ ) {
			$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		}
		$this->assertSame( 'capped', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
	}

	/**
	 * Failed Turnstile attempts count toward the IP limit, and once limited
	 * no further verification requests are made.
	 */
	public function test_turnstile_attempts_are_rate_limited_before_verifying() {
		update_option(
			Sesan_Settings::OPTION,
			array(
				'turnstile_site_key'   => 'site',
				'turnstile_secret_key' => 'secret',
			)
		);
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => wp_json_encode( array( 'success' => false ) ),
					'headers'  => array(),
				);
			}
		);
		$ip     = $this->ip();
		$fields = array( 'cf-turnstile-response' => 'junk' );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'unverified', Sesan_Signup::process( $fields + array( 'email' => $this->email() ), $ip ) );
		}
		$this->assertSame( 'limited', Sesan_Signup::process( $fields + array( 'email' => $this->email() ), $ip ) );
		$this->assertSame( 5, $calls );
	}

	/**
	 * IPv6 addresses in one /64 share a rate limit.
	 */
	public function test_ipv6_rate_limit_is_per_64() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $this->email() ), "2001:db8:aa:bb::$i" ) );
		}
		$this->assertSame( 'limited', Sesan_Signup::process( array( 'email' => $this->email() ), '2001:db8:aa:bb:ffff::9' ) );
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $this->email() ), '2001:db8:aa:cc::1' ) );
	}

	/**
	 * An active address gets an "already subscribed" email, scheduled, never sent in the request.
	 */
	public function test_active_address_schedules_already_subscribed_email() {
		$email = $this->email();
		$sub   = Sesan_Subscribers::create( $email, 'active' );
		$this->assertSame( 'already', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		$this->assertSame( 0, $this->mail_count(), 'No mail during the request (response time must not reveal anything).' );
		$this->assertSame( array(), $this->events( 'sesan_send_confirmation' ) );
		$this->assertSame( array( array( (int) $sub->id ) ), $this->events( 'sesan_send_already_subscribed' ) );
	}

	/**
	 * The already-subscribed email shares the 3-per-day per-address limit.
	 */
	public function test_already_subscribed_email_is_capped() {
		$email = $this->email();
		Sesan_Subscribers::create( $email, 'active' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'already', Sesan_Signup::process( array( 'email' => $email ), '203.0.113.' . ( 50 + $i ) ) );
		}
		$this->assertSame( 'capped', Sesan_Signup::process( array( 'email' => $email ), '203.0.113.60' ) );
	}

	/**
	 * Turnstile failure blocks; success passes.
	 */
	public function test_turnstile_failure_blocks() {
		update_option(
			Sesan_Settings::OPTION,
			array(
				'turnstile_site_key'   => 'site',
				'turnstile_secret_key' => 'secret',
			)
		);
		$success = false;
		add_filter(
			'pre_http_request',
			static function () use ( &$success ) {
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => wp_json_encode( array( 'success' => $success, 'hostname' => wp_parse_url( home_url(), PHP_URL_HOST ), 'action' => 'sesan-subscribe' ) ),
					'headers'  => array(),
					'cookies'  => array(),
				);
			}
		);
		$email = $this->email();
		$this->assertSame( 'unverified', Sesan_Signup::process( array( 'email' => $email, 'cf-turnstile-response' => 'x' ), $this->ip() ) );
		$this->assertNull( Sesan_Subscribers::find_by_email( $email ) );
		$success = true;
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $email, 'cf-turnstile-response' => 'x' ), $this->ip() ) );
	}

	/**
	 * Run handle_post and capture the redirect location.
	 *
	 * @param array $post Posted fields.
	 * @return string
	 */
	private function post( array $post ): string {
		$_POST                     = wp_slash( $post );
		$_SERVER['REMOTE_ADDR']    = $this->ip();
		$location                  = '';
		$cb                        = static function ( $loc ) use ( &$location ) {
			$location = $loc;
			return false;
		};
		add_filter( 'wp_redirect', $cb );
		Sesan_Signup::handle_post();
		remove_filter( 'wp_redirect', $cb );
		$_POST = array();
		return $location;
	}

	/**
	 * Same redirect for noop and created.
	 */
	public function test_redirect_identical_for_noop_and_created() {
		$email = $this->email();
		$back  = home_url( '/blog/' );
		$a     = $this->post( array( 'email' => $email, 'redirect_to' => $back ) );
		$b     = $this->post( array( 'email' => $email, 'redirect_to' => $back ) );
		Sesan_Subscribers::activate( Sesan_Subscribers::find_by_email( $email )->id );
		$c = $this->post( array( 'email' => $email, 'redirect_to' => $back ) );
		$this->assertSame( home_url( '/blog/?sesan_subscribed=1' ), $a );
		$this->assertSame( $a, $b );
		$this->assertSame( $a, $c );
		$this->assertStringContainsString( 'sesan_subscribed=invalid', $this->post( array( 'email' => 'bad', 'redirect_to' => $back . '?sesan_subscribed=1' ) ) );
	}

	/**
	 * Offsite redirect falls back to home.
	 */
	public function test_redirect_to_offsite_rejected() {
		$loc = $this->post( array( 'email' => $this->email(), 'redirect_to' => 'https://evil.example.org/x' ) );
		$this->assertSame( home_url( '/?sesan_subscribed=1' ), $loc );
	}

	/**
	 * Form markup.
	 */
	public function test_form_escapes_and_contains_honeypot() {
		$_GET['sesan_subscribed'] = '"><script>x</script>';
		$_SERVER['REQUEST_URI']   = '/p/?a="><script>y</script>';
		$html                     = Sesan_Signup::render_form();
		$html2                    = Sesan_Signup::render_form();
		unset( $_GET['sesan_subscribed'] );
		$_SERVER['REQUEST_URI'] = '/';
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'name="website"', $html );
		$this->assertStringContainsString( 'aria-hidden="true"', $html );
		$this->assertStringContainsString( 'tabindex="-1"', $html );
		$this->assertStringContainsString( 'autocomplete="off"', $html );
		$this->assertStringContainsString( 'name="sesan_t"', $html );
		$this->assertStringContainsString( 'value="sesan_subscribe"', $html );
		preg_match( '/<label for="([^"]+)"/', $html, $m1 );
		preg_match( '/<label for="([^"]+)"/', $html2, $m2 );
		$this->assertNotSame( $m1[1], $m2[1] );

		$_GET['sesan_subscribed'] = '1';
		$this->assertStringContainsString( 'role="status"', Sesan_Signup::render_form() );
		unset( $_GET['sesan_subscribed'] );
	}

	/**
	 * Token route.
	 */
	public function test_form_token_route_no_store() {
		$res = rest_do_request( new WP_REST_Request( 'GET', '/sesan/v1/form-token' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayHasKey( 'token', $res->get_data() );
		$this->assertSame( 'no-store', $res->get_headers()['Cache-Control'] );
	}

	/**
	 * Extract redirect_to from rendered form.
	 *
	 * @param string $html Form HTML.
	 * @return string
	 */
	private function redirect_value( string $html ): string {
		preg_match( '/name="redirect_to" value="([^"]*)"/', $html, $m );
		return html_entity_decode( $m[1] ?? '' );
	}

	/**
	 * Subdirectory installs do not double the site path.
	 */
	public function test_redirect_to_on_subdirectory_install() {
		add_filter(
			'home_url',
			static function () {
				return 'http://example.org:8080/site2';
			}
		);
		$_SERVER['REQUEST_URI'] = '/site2/page/?a=1';
		$html                   = Sesan_Signup::render_form();
		$_SERVER['REQUEST_URI'] = '/';
		$this->assertSame( 'http://example.org:8080/site2/page/?a=1', $this->redirect_value( $html ) );
	}

	/**
	 * Percent-encoded paths survive.
	 */
	public function test_redirect_to_keeps_percent_encoding() {
		$_SERVER['REQUEST_URI'] = '/%e6%97%a5/?q=%E6%97%A5';
		$html                   = Sesan_Signup::render_form();
		$_SERVER['REQUEST_URI'] = '/';
		$this->assertStringContainsString( '/%e6%97%a5/?q=%E6%97%A5', $this->redirect_value( $html ) );
	}

	/**
	 * Block output carries wrapper attributes.
	 */
	public function test_block_render_has_wrapper_class() {
		$html = do_blocks( '<!-- wp:sesan/subscribe /-->' );
		$this->assertStringContainsString( 'wp-block-sesan-subscribe', $html );
		$this->assertStringContainsString( 'name="website"', $html );
	}

	/**
	 * A posted first name is stored on a new subscriber.
	 */
	public function test_signup_stores_first_name() {
		$email = $this->email();
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $email, 'first_name' => '  Ann ' ), $this->ip() ) );
		$this->assertSame( 'Ann', Sesan_Subscribers::find_by_email( $email )->first_name );
	}

	/**
	 * The field renders only when the setting is on, and is ignored when off.
	 */
	public function test_signup_field_hidden_when_setting_off() {
		$html  = Sesan_Signup::render_form();
		$html2 = Sesan_Signup::render_form();
		$this->assertStringContainsString( 'name="first_name"', $html );
		$this->assertStringContainsString( 'autocomplete="given-name"', $html );
		$this->assertStringContainsString( 'maxlength="100"', $html );
		$this->assertStringContainsString( 'First name (optional)', $html );
		preg_match( '/id="(sesan-first-name-[^"]+)"/', $html, $m1 );
		preg_match( '/id="(sesan-first-name-[^"]+)"/', $html2, $m2 );
		$this->assertNotSame( $m1[1], $m2[1] );
		$this->assertLessThan( strpos( $html, 'name="email"' ), strpos( $html, 'name="first_name"' ) );

		update_option( Sesan_Settings::OPTION, array( 'ask_first_name' => false ) );
		$this->assertStringNotContainsString( 'name="first_name"', Sesan_Signup::render_form() );
		$email = $this->email();
		Sesan_Signup::process( array( 'email' => $email, 'first_name' => 'Ann' ), $this->ip() );
		$this->assertSame( '', Sesan_Subscribers::find_by_email( $email )->first_name );
	}

	/**
	 * An active address keeps its name and gets the same redirect.
	 */
	public function test_signup_active_address_name_unchanged_and_same_redirect() {
		$email = $this->email();
		Sesan_Subscribers::create( $email, 'active', 'Orig' );
		$back = home_url( '/blog/' );
		$a    = $this->post( array( 'email' => $email, 'first_name' => 'Evil', 'redirect_to' => $back ) );
		$b    = $this->post( array( 'email' => $this->email(), 'first_name' => 'New', 'redirect_to' => $back ) );
		$this->assertSame( $b, $a );
		$this->assertSame( 'Orig', Sesan_Subscribers::find_by_email( $email )->first_name );
	}

	/**
	 * A pending resend fills in an empty first name but never overwrites one,
	 * since anyone can resubmit someone else's address.
	 */
	public function test_pending_resend_fills_empty_name_only() {
		$email = $this->email();
		Sesan_Subscribers::create( $email, 'pending', 'Old' );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $email, 'first_name' => 'Evil' ), $this->ip() ) );
		$this->assertSame( 'Old', Sesan_Subscribers::find_by_email( $email )->first_name );

		$blank = $this->email();
		Sesan_Subscribers::create( $blank, 'pending' );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $blank, 'first_name' => 'Ann' ), $this->ip() ) );
		$this->assertSame( 'Ann', Sesan_Subscribers::find_by_email( $blank )->first_name );
	}

	/**
	 * The last-name field is on by default; when turned off, a posted last name is ignored.
	 */
	public function test_last_name_field_on_by_default_and_ignored_when_off() {
		$this->assertTrue( Sesan_Settings::defaults()['ask_last_name'] );
		$this->assertStringContainsString( 'name="last_name"', Sesan_Signup::render_form() );
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => false ) );
		$this->assertStringNotContainsString( 'name="last_name"', Sesan_Signup::render_form() );
		$email = $this->email();
		Sesan_Signup::process( array( 'email' => $email, 'last_name' => 'Lee' ), $this->ip() );
		$this->assertSame( '', Sesan_Subscribers::find_by_email( $email )->last_name );
	}

	/**
	 * When enabled, the last-name field renders after first name and before email, and is stored.
	 */
	public function test_last_name_field_when_enabled() {
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => true ) );
		$html  = Sesan_Signup::render_form();
		$html2 = Sesan_Signup::render_form();
		$this->assertStringContainsString( 'name="last_name"', $html );
		$this->assertStringContainsString( 'autocomplete="family-name"', $html );
		$this->assertStringContainsString( 'Last name (optional)', $html );
		$this->assertMatchesRegularExpression( '/name="last_name" maxlength="100"/', $html );
		preg_match( '/id="(sesan-last-name-[^"]+)"/', $html, $m1 );
		preg_match( '/id="(sesan-last-name-[^"]+)"/', $html2, $m2 );
		$this->assertNotSame( $m1[1], $m2[1] );
		$this->assertLessThan( strpos( $html, 'name="last_name"' ), strpos( $html, 'name="first_name"' ) );
		$this->assertLessThan( strpos( $html, 'name="email"' ), strpos( $html, 'name="last_name"' ) );

		$email = $this->email();
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $email, 'first_name' => 'Ann', 'last_name' => ' <i>Lee</i> ' ), $this->ip() ) );
		$this->assertSame( 'Lee', Sesan_Subscribers::find_by_email( $email )->last_name );
		$this->assertSame( 'Ann', Sesan_Subscribers::find_by_email( $email )->first_name );
	}

	/**
	 * A pending resend fills in an empty last name but never overwrites one; active addresses never change.
	 */
	public function test_last_name_resend_and_active_rules() {
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => true ) );
		$email = $this->email();
		Sesan_Subscribers::create( $email, 'pending', '', 'Old' );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $email, 'last_name' => '' ), $this->ip() ) );
		$this->assertSame( 'Old', Sesan_Subscribers::find_by_email( $email )->last_name );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $email, 'last_name' => 'Newer' ), $this->ip() ) );
		$this->assertSame( 'Old', Sesan_Subscribers::find_by_email( $email )->last_name );

		$blank = $this->email();
		Sesan_Subscribers::create( $blank, 'pending', 'Ann' );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $blank, 'last_name' => 'Lee' ), $this->ip() ) );
		$this->assertSame( 'Lee', Sesan_Subscribers::find_by_email( $blank )->last_name );

		$active = $this->email();
		Sesan_Subscribers::create( $active, 'active', '', 'Orig' );
		$this->assertSame( 'already', Sesan_Signup::process( array( 'email' => $active, 'last_name' => 'Evil' ), $this->ip() ) );
		$this->assertSame( 'Orig', Sesan_Subscribers::find_by_email( $active )->last_name );
	}

	/**
	 * A pending resend fills an empty first name without touching a stored last name.
	 */
	public function test_first_name_only_resend_keeps_last_name() {
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => true ) );
		$email = $this->email();
		Sesan_Subscribers::create( $email, 'pending', '', 'Keep' );
		$this->assertSame( 'resent', Sesan_Signup::process( array( 'email' => $email, 'first_name' => 'New', 'last_name' => '' ), $this->ip() ) );
		$row = Sesan_Subscribers::find_by_email( $email );
		$this->assertSame( 'New', $row->first_name );
		$this->assertSame( 'Keep', $row->last_name );
	}

	public function test_subscribe_button_uses_theme_button_style_and_readable_size() {
		$html = Sesan_Signup::render_form();
		$this->assertStringContainsString( '<button type="submit" class="wp-element-button">Subscribe</button>', $html );
		$this->assertTrue( wp_style_is( 'sesan-signup', 'enqueued' ) );
		$css = implode( '', (array) wp_styles()->get_data( 'sesan-signup', 'after' ) );
		$this->assertStringContainsString( ':where(.sesan-subscribe) button{font:inherit}', $css, 'Zero-specificity fallback; theme button styles win.' );
	}

	/**
	 * Turn Turnstile on with a stubbed siteverify answer.
	 *
	 * @param bool $success What siteverify returns.
	 */
	private function turnstile_on( bool $success ): void {
		update_option(
			Sesan_Settings::OPTION,
			array(
				'turnstile_site_key'   => 'site',
				'turnstile_secret_key' => 'secret',
			)
		);
		add_filter(
			'pre_http_request',
			static function () use ( $success ) {
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => wp_json_encode( array( 'success' => $success, 'hostname' => wp_parse_url( home_url(), PHP_URL_HOST ), 'action' => 'sesan-subscribe' ) ),
					'headers'  => array(),
					'cookies'  => array(),
				);
			}
		);
	}

	/**
	 * A missing or failed Turnstile check is reported to the visitor instead
	 * of pretending a confirmation email was sent.
	 */
	public function test_turnstile_failure_redirects_with_verify_flag() {
		$this->turnstile_on( false );
		$back  = home_url( '/blog/' );
		$email = $this->email();
		$this->assertSame( home_url( '/blog/?sesan_subscribed=verify' ), $this->post( array( 'email' => $email, 'redirect_to' => $back ) ) );
		$this->assertSame( home_url( '/blog/?sesan_subscribed=verify' ), $this->post( array( 'email' => $email, 'redirect_to' => $back, 'cf-turnstile-response' => 'x' ) ) );
		$this->assertNull( Sesan_Subscribers::find_by_email( $email ) );
	}

	/**
	 * The verify message is the same for every address, so it reveals nothing
	 * about who is subscribed: an active address gets it too.
	 */
	public function test_turnstile_failure_same_for_active_address() {
		$email = $this->email();
		$this->assertSame( 'created', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		Sesan_Subscribers::activate( Sesan_Subscribers::find_by_email( $email )->id );
		$this->turnstile_on( false );
		$this->assertSame( 'unverified', Sesan_Signup::process( array( 'email' => $email ), $this->ip() ) );
		$this->assertSame( 'unverified', Sesan_Signup::process( array( 'email' => $this->email() ), $this->ip() ) );
	}

	/**
	 * Honeypot and timing failures stay silent, even with Turnstile on.
	 */
	public function test_honeypot_still_silent_with_turnstile() {
		$this->turnstile_on( false );
		$loc = $this->post( array( 'email' => $this->email(), 'website' => 'spam', 'redirect_to' => home_url( '/' ) ) );
		$this->assertSame( home_url( '/?sesan_subscribed=1' ), $loc );
	}

	/**
	 * The form shows a verification message for the verify flag.
	 */
	public function test_form_shows_verify_message() {
		$_GET['sesan_subscribed'] = 'verify';
		$html                     = Sesan_Signup::render_form();
		unset( $_GET['sesan_subscribed'] );
		$this->assertStringContainsString( 'Please complete the verification check and try again.', $html );
		$this->assertStringNotContainsString( 'Check your inbox', $html );
	}

	/**
	 * With Turnstile on, the button starts disabled and the widget calls back
	 * into signup.js; without it, the button is enabled.
	 */
	public function test_turnstile_widget_callbacks_and_disabled_button() {
		$html = Sesan_Signup::render_form();
		$this->assertStringNotContainsString( 'disabled', $html );
		$this->assertStringNotContainsString( 'cf-turnstile', $html );

		$this->turnstile_on( true );
		$html = Sesan_Signup::render_form();
		$this->assertStringContainsString( 'data-action="sesan-subscribe"', $html );
		$this->assertStringContainsString( 'data-callback="sesanTurnstileDone"', $html );
		$this->assertStringContainsString( 'data-expired-callback="sesanTurnstileDone"', $html );
		$this->assertStringContainsString( 'data-error-callback="sesanTurnstileDone"', $html );
		$this->assertStringContainsString( '<button type="submit" class="wp-element-button" disabled>Subscribe</button>', $html );
	}
}


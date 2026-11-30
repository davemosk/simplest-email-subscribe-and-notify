<?php
/**
 * Settings page tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Admin_Settings.
 */
class Sesan_Test_Admin_Settings extends WP_UnitTestCase {

	/**
	 * Reset state.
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
		add_filter( 'wp_redirect', '__return_false' );
	}

	/**
	 * Clean globals.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Render the page to a string.
	 *
	 * @return string
	 */
	private function render(): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Sesan_Admin_Settings::register_settings();
		ob_start();
		Sesan_Admin_Settings::render_page();
		return (string) ob_get_clean();
	}

	/**
	 * Test email needs capability and nonce.
	 */
	public function test_test_email_requires_capability_and_nonce() {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_test_email' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			Sesan_Admin_Settings::handle_test_email();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		}

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			Sesan_Admin_Settings::handle_test_email();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		}

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_test_email' );
		Sesan_Admin_Settings::handle_test_email();
		$sent = tests_retrieve_phpmailer_instance()->mock_sent;
		$this->assertCount( 1, $sent );
		$this->assertSame( get_userdata( $admin_id )->user_email, $sent[0]['to'][0][0] );
	}

	/**
	 * The result notice comes from a whitelisted query arg.
	 */
	public function test_test_email_notice_from_query_arg() {
		$_GET['sesan_test'] = 'sent';
		$out = $this->render();
		$this->assertStringContainsString( 'Test email sent to', $out );
		$_GET['sesan_test'] = 'failed';
		$this->assertStringContainsString( esc_html( "The test email could not be sent. Check your SMTP plugin's settings." ), $this->render() );
		$_GET['sesan_test'] = '<script>';
		$out                = $this->render();
		$this->assertStringNotContainsString( 'Test email sent', $out );
		$this->assertStringNotContainsString( 'could not be sent', $out );
	}

	/**
	 * SMTP warning follows the filter.
	 */
	public function test_smtp_warning_filterable() {
		$text = "No SMTP plugin detected. Emails will be sent with your server's default mail, which often lands in spam. Install an SMTP plugin such as WP Mail SMTP.";
		add_filter( 'sesan_smtp_plugin_active', '__return_false' );
		$out = $this->render();
		$this->assertStringContainsString( 'notice-warning', $out );
		$this->assertStringContainsString( esc_html( $text ), $out );
		remove_filter( 'sesan_smtp_plugin_active', '__return_false' );

		add_filter( 'sesan_smtp_plugin_active', '__return_true' );
		$this->assertStringNotContainsString( 'No SMTP plugin detected', $this->render() );
	}

	/**
	 * Empty secret keeps the stored one; clear removes it.
	 */
	public function test_empty_secret_keeps_existing() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'topsecret' ) );
		$out = Sesan_Settings::sanitize( array( 'turnstile_secret_key' => '' ) );
		$this->assertSame( 'topsecret', $out['turnstile_secret_key'] );
		$out = Sesan_Settings::sanitize( array( 'turnstile_secret_key' => 'newer' ) );
		$this->assertSame( 'newer', $out['turnstile_secret_key'] );
		$out = Sesan_Settings::sanitize(
			array(
				'turnstile_secret_key'   => '',
				'turnstile_secret_clear' => '1',
			)
		);
		$this->assertSame( '', $out['turnstile_secret_key'] );
	}

	/**
	 * The stored secret is never echoed.
	 */
	public function test_secret_not_echoed() {
		update_option( Sesan_Settings::OPTION, array( 'turnstile_secret_key' => 'topsecret' ) );
		$out = $this->render();
		$this->assertStringNotContainsString( 'topsecret', $out );
		$this->assertStringContainsString( 'Saved — leave blank to keep', $out );
	}

	/**
	 * Stored values are escaped on output.
	 */
	public function test_settings_page_escapes_values() {
		add_filter(
			'pre_option_sesan_settings',
			static function () {
				return array( 'subject' => '"><script>alert(1)</script>' );
			}
		);
		$out = $this->render();
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $out );
		$this->assertStringNotContainsString( '"><script>', $out );
	}

	/**
	 * Placeholders, per-source IPs, menu and plugin link.
	 */
	public function test_settings_page_renders_greeting_field_and_checkbox() {
		$html = $this->render();
		$this->assertStringContainsString( 'name="sesan_settings[greeting]"', $html );
		$this->assertStringContainsString( 'value="Hi {first_name},"', $html );
		$this->assertStringContainsString( 'name="sesan_settings[ask_first_name]" value="0"', $html );
		$this->assertMatchesRegularExpression( '/type="checkbox" name="sesan_settings\[ask_first_name\]" value="1" checked/', $html );
		$this->assertStringContainsString( 'Ask for first name on the signup form', $html );
		$this->assertStringContainsString( '<code>{first_name}</code>', $html );
	}

	public function test_subject_field_comes_before_greeting() {
		$html = $this->render();
		$this->assertLessThan( strpos( $html, 'id="sesan_greeting"' ), strpos( $html, 'id="sesan_subject"' ) );
	}

	public function test_post_body_radios_between_intro_and_button_label() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'more' ) );
		$html = $this->render();
		foreach ( array( 'excerpt', 'more', 'full' ) as $v ) {
			$this->assertStringContainsString( 'type="radio" name="sesan_settings[post_body]" value="' . $v . '"', $html );
		}
		$this->assertMatchesRegularExpression( '/value="more" checked/', $html );
		$this->assertStringContainsString( '(or the excerpt if the post has none)', $html );
		$pos = strpos( $html, 'name="sesan_settings[post_body]"' );
		$this->assertGreaterThan( strpos( $html, 'id="sesan_intro"' ), $pos );
		$this->assertLessThan( strpos( $html, 'id="sesan_button_label"' ), $pos );
	}

	public function test_settings_page_renders_signoff_textarea() {
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<textarea id="sesan_signoff" name="sesan_settings\[signoff\]"[^>]*><\/textarea>/', $html );
		$this->assertLessThan( strpos( $html, 'id="sesan_footer"' ), strpos( $html, 'id="sesan_signoff"' ) );
	}

	public function test_page_content_and_links() {
		$_SERVER['REMOTE_ADDR']           = '203.0.113.5';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
		$out                              = $this->render();
		foreach ( array( 'site_name', 'post_title', 'post_url', 'post_excerpt', 'manage_url', 'unsubscribe_url' ) as $ph ) {
			$this->assertStringContainsString( '<code>{' . $ph . '}</code>', $out );
		}
		$this->assertStringContainsString( '203.0.113.5', $out );
		$this->assertStringContainsString( '198.51.100.7', $out );
		$this->assertStringContainsString( 'Your IP as seen with this setting', $out );
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );

		$links = Sesan_Admin_Settings::action_links( array( 'x' => 'X' ) );
		$this->assertStringContainsString( 'page=sesan-settings', reset( $links ) );
		$this->assertStringContainsString( 'Settings', reset( $links ) );
	}

	/**
	 * Guard IP per source.
	 */
	public function test_client_ip_for_source() {
		$_SERVER['REMOTE_ADDR']           = '203.0.113.5';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
		$this->assertSame( '198.51.100.7', Sesan_Guard::client_ip_for( 'cloudflare' ) );
		$this->assertSame( '203.0.113.5', Sesan_Guard::client_ip_for( 'direct' ) );
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	/**
	 * Render the IP source field with the given server values.
	 *
	 * @param array $server REMOTE_ADDR etc.
	 * @return string
	 */
	private function render_ip_field( array $server ): string {
		$keys  = array( 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR' );
		$saved = array();
		foreach ( $keys as $k ) {
			$saved[ $k ] = $_SERVER[ $k ] ?? null;
			unset( $_SERVER[ $k ] );
		}
		foreach ( $server as $k => $v ) {
			$_SERVER[ $k ] = $v;
		}
		delete_option( Sesan_Settings::OPTION );
		ob_start();
		Sesan_Admin_Settings::field_ip_source();
		$html = (string) ob_get_clean();
		foreach ( $keys as $k ) {
			if ( null === $saved[ $k ] ) {
				unset( $_SERVER[ $k ] );
			} else {
				$_SERVER[ $k ] = $saved[ $k ];
			}
		}
		return $html;
	}

	/**
	 * The IP source field offers Automatic first, checked by default, and says what it detected.
	 */
	public function test_ip_source_field_shows_automatic_and_detection() {
		$html = $this->render_ip_field(
			array(
				'REMOTE_ADDR'           => '173.245.48.10',
				'HTTP_CF_CONNECTING_IP' => '198.51.100.7',
			)
		);
		$this->assertMatchesRegularExpression( '/value="auto" checked/', $html );
		$this->assertLessThan( strpos( $html, 'value="direct"' ), strpos( $html, 'value="auto"' ) );
		$this->assertStringContainsString( 'Automatic (recommended). Detected: Cloudflare', $html );
		$auto_row = substr( $html, strpos( $html, 'value="auto"' ), strpos( $html, 'value="direct"' ) - strpos( $html, 'value="auto"' ) );
		$this->assertStringContainsString( '198.51.100.7', $auto_row, 'The Automatic row shows the visitor IP it chose.' );
		$this->assertStringNotContainsString( 'local proxy', $html );
	}

	/**
	 * Behind a local proxy, Automatic warns and points to the manual proxy option.
	 */
	public function test_ip_source_field_warns_about_local_proxy() {
		$html = $this->render_ip_field(
			array(
				'REMOTE_ADDR'          => '127.0.0.1',
				'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
			)
		);
		$this->assertStringContainsString( 'Automatic (recommended). Detected: a local proxy', $html );
		$this->assertStringContainsString( 'If that proxy adds X-Forwarded-For, choose &quot;Behind another proxy or load balancer&quot;', $html );
	}

	/**
	 * The ask-for-last-name checkbox renders with a hidden 0.
	 */
	public function test_ask_last_name_checkbox_renders() {
		ob_start();
		Sesan_Admin_Settings::field_ask_first_name();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="sesan_settings[ask_last_name]" value="0"', $html );
		$this->assertStringContainsString( 'Ask for last name on the signup form', $html );
	}

	/**
	 * From/Reply-To fields render, with a domain warning and a WP Mail SMTP override warning.
	 */
	public function test_from_fields_and_warnings() {
		$this->assertTrue( Sesan_Admin_Settings::from_domain_matches( 'news@thinktank.co.nz', 'reshape-test.thinktank.co.nz' ) );
		$this->assertTrue( Sesan_Admin_Settings::from_domain_matches( 'news@mail.example.org', 'example.org' ) );
		$this->assertTrue( Sesan_Admin_Settings::from_domain_matches( 'News@Example.org', 'example.org' ) );
		$this->assertFalse( Sesan_Admin_Settings::from_domain_matches( 'news@gmail.com', 'example.org' ) );
		$this->assertFalse( Sesan_Admin_Settings::from_domain_matches( 'news@notexample.org', 'example.org' ), 'Suffix must be on a label boundary.' );

		update_option( Sesan_Settings::OPTION, array( 'from_email' => 'news@gmail.com' ) );
		ob_start();
		Sesan_Admin_Settings::field_from_email();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'type="email"', $html );
		$this->assertStringContainsString( 'value="news@gmail.com"', $html );
		$this->assertStringContainsString( 'Make sure your SMTP service is allowed to send for this domain', $html );

		$force = static function ( $forced, $which ) {
			return true;
		};
		add_filter( 'sesan_wp_mail_smtp_forces', $force, 10, 2 );
		ob_start();
		Sesan_Admin_Settings::field_from_email();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'WP Mail SMTP is set to force its own From email', $html );
		$this->assertStringNotContainsString( 'force its own From name', $html, 'The name warning belongs to the name field.' );

		update_option( Sesan_Settings::OPTION, array( 'from_name' => 'Reshape' ) );
		ob_start();
		Sesan_Admin_Settings::field_from_name();
		$name_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="Reshape"', $name_html );
		$this->assertStringContainsString( 'WP Mail SMTP is set to force its own From name', $name_html );

		update_option( Sesan_Settings::OPTION, array() );
		ob_start();
		Sesan_Admin_Settings::field_from_email();
		Sesan_Admin_Settings::field_from_name();
		$empty = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'WP Mail SMTP is set to force', $empty, 'No override warning for empty fields.' );
		remove_filter( 'sesan_wp_mail_smtp_forces', $force, 10 );

		// A stale wp_mail_smtp option with the plugin inactive must not warn.
		update_option( 'wp_mail_smtp', array( 'mail' => array( 'from_email_force' => true ) ) );
		update_option( Sesan_Settings::OPTION, array( 'from_email' => 'news@example.org' ) );
		ob_start();
		Sesan_Admin_Settings::field_from_email();
		$this->assertStringNotContainsString( 'WP Mail SMTP is set to force', (string) ob_get_clean() );
		delete_option( 'wp_mail_smtp' );

		update_option( Sesan_Settings::OPTION, array( 'from_email' => 'news@' . wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		ob_start();
		Sesan_Admin_Settings::field_from_email();
		$this->assertStringNotContainsString( 'Make sure your SMTP service', (string) ob_get_clean() );

		ob_start();
		Sesan_Admin_Settings::field_reply_to();
		$this->assertStringContainsString( 'name="sesan_settings[reply_to]"', (string) ob_get_clean() );
	}
}

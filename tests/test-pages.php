<?php
/**
 * Front-end page tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Pages.
 */
class Sesan_Test_Pages extends WP_UnitTestCase {

	/**
	 * Reset mail capture and settings.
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
		add_filter( 'sesan_exit_after_page', '__return_false' );
	}

	/**
	 * Clean globals.
	 */
	public function tear_down() {
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	/**
	 * Unique email.
	 *
	 * @return string
	 */
	private function email(): string {
		static $n = 0;
		return 'u' . ( ++$n ) . strtolower( wp_generate_password( 6, false ) ) . '@example.com';
	}

	/**
	 * Query args of a URL.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private function args( string $url ): array {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	/**
	 * Dispatch a link.
	 *
	 * @param string $method Method.
	 * @param string $url    Signed URL.
	 * @param array  $post   Body.
	 * @return array
	 */
	private function go( string $method, string $url, array $post = array() ): array {
		return Sesan_Pages::dispatch( $method, $this->args( $url ), $post );
	}

	/**
	 * Fetch a subscriber row fresh.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	private function row( int $id ): ?object {
		return Sesan_Subscribers::find( $id );
	}

	public function test_get_never_mutates() {
		$pending = Sesan_Subscribers::create( $this->email(), 'pending' );
		$active  = Sesan_Subscribers::create( $this->email(), 'active' );
		$other   = Sesan_Subscribers::create( $this->email(), 'active' );
		$new     = $this->email();

		foreach ( array( 'GET', 'HEAD' ) as $method ) {
			$r = $this->go( $method, Sesan_Links::url( 'confirm', $pending ) );
			$this->assertSame( 200, $r['status'] );
			$this->assertStringContainsString( 'Confirm subscription', $r['body'] );
			$this->assertSame( 'pending', $this->row( $pending->id )->status );

			$r = $this->go( $method, Sesan_Links::url( 'unsubscribe', $active ) );
			$this->assertSame( 200, $r['status'] );
			$this->assertNotNull( $this->row( $active->id ) );

			$r = $this->go( $method, Sesan_Links::url( 'change', $other, $new ) );
			$this->assertSame( 200, $r['status'] );
			$this->assertStringContainsString( esc_html( $new ), $r['body'] );
			$this->assertSame( $other->email, $this->row( $other->id )->email );
		}
		// A GET carrying a one-click body in the query must not mutate either.
		$this->go( 'GET', Sesan_Links::url( 'unsubscribe', $active ), array( 'List-Unsubscribe' => 'One-Click' ) );
		$this->assertNotNull( $this->row( $active->id ) );
	}

	public function test_confirm_post_activates() {
		$sub = Sesan_Subscribers::create( $this->email(), 'pending' );
		$r   = $this->go( 'POST', Sesan_Links::url( 'confirm', $sub ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'subscribed to', $r['body'] );
		$this->assertSame( 'active', $this->row( $sub->id )->status );
	}

	public function test_expired_confirm_400() {
		$sub         = Sesan_Subscribers::create( $this->email(), 'pending' );
		$args        = $this->args( Sesan_Links::url( 'confirm', $sub ) );
		$args['sesan_exp'] = (string) ( time() - 10 );
		$args['sesan_sig'] = hash_hmac( 'sha256', "confirm|{$sub->id}||{$args['sesan_exp']}", wp_salt( 'auth' ) . $sub->secret );
		foreach ( array( 'GET', 'POST' ) as $method ) {
			$r = Sesan_Pages::dispatch( $method, $args, array() );
			$this->assertSame( 400, $r['status'] );
			$this->assertStringContainsString( 'This link is invalid or has expired.', $r['body'] );
		}
		$this->assertSame( 'pending', $this->row( $sub->id )->status );
		$r = Sesan_Pages::dispatch( 'POST', array(), array() );
		$this->assertSame( 400, $r['status'] );
	}

	public function test_unsubscribe_post_deletes() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$r   = $this->go( 'POST', Sesan_Links::url( 'unsubscribe', $sub ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( esc_html( "You've been unsubscribed." ), $r['body'] );
		$this->assertNull( $this->row( $sub->id ) );
	}

	public function test_one_click_post() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$r   = $this->go( 'POST', Sesan_Links::url( 'unsubscribe', $sub ), array( 'List-Unsubscribe' => 'One-Click' ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertNull( $this->row( $sub->id ) );
	}

	public function test_post_only_does_what_signed_action_names() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$new = $this->email();
		$this->go(
			'POST',
			Sesan_Links::url( 'unsubscribe', $sub ),
			array(
				'op'        => 'change',
				'new_email' => $new,
			)
		);
		$this->assertNull( $this->row( $sub->id ) );

		$sub2 = Sesan_Subscribers::create( $this->email(), 'pending' );
		$this->go( 'POST', Sesan_Links::url( 'manage', $sub2 ), array( 'List-Unsubscribe' => 'One-Click' ) );
		$this->assertNotNull( $this->row( $sub2->id ) );
		$this->assertSame( 'pending', $this->row( $sub2->id )->status );
	}

	public function test_manage_get_shows_address_and_forms() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$r   = $this->go( 'GET', Sesan_Links::url( 'manage', $sub ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( esc_html( $sub->email ), $r['body'] );
		$this->assertStringContainsString( 'name="op" value="unsubscribe"', $r['body'] );
		$this->assertStringContainsString( 'name="new_email"', $r['body'] );
	}

	public function test_manage_unsubscribe_op() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$this->go( 'POST', Sesan_Links::url( 'manage', $sub ), array( 'op' => 'unsubscribe' ) );
		$this->assertNull( $this->row( $sub->id ) );
	}

	public function test_manage_change_sends_to_new_address_only() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$new = $this->email();
		$r   = $this->go(
			'POST',
			Sesan_Links::url( 'manage', $sub ),
			array(
				'op'        => 'change',
				'new_email' => $new,
			)
		);
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
		$mailer = tests_retrieve_phpmailer_instance();
		$to     = array_column( $mailer->getToAddresses(), 0 );
		$this->assertSame( array( $new ), $to );
		$this->assertSame( $sub->email, $this->row( $sub->id )->email );
	}

	public function test_manage_change_to_taken_address_same_message_no_mail() {
		$sub   = Sesan_Subscribers::create( $this->email(), 'active' );
		$taken = Sesan_Subscribers::create( $this->email(), 'active' );
		$r     = $this->go(
			'POST',
			Sesan_Links::url( 'manage', $sub ),
			array(
				'op'        => 'change',
				'new_email' => $taken->email,
			)
		);
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->getToAddresses() );
	}

	public function test_manage_change_to_current_address_same_message_no_mail() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$r   = $this->go(
			'POST',
			Sesan_Links::url( 'manage', $sub ),
			array(
				'op'        => 'change',
				'new_email' => strtoupper( $sub->email ),
			)
		);
		$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->getToAddresses() );
	}

	public function test_manage_change_invalid_format() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$r   = $this->go(
			'POST',
			Sesan_Links::url( 'manage', $sub ),
			array(
				'op'        => 'change',
				'new_email' => 'not-an-email',
			)
		);
		$this->assertStringContainsString( 'Please enter a valid email address.', $r['body'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->getToAddresses() );
	}

	public function test_manage_change_rate_limited_per_subscriber() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$url = Sesan_Links::url( 'manage', $sub );
		for ( $i = 0; $i < 4; $i++ ) {
			reset_phpmailer_instance();
			$r = $this->go(
				'POST',
				$url,
				array(
					'op'        => 'change',
					'new_email' => $this->email(),
				)
			);
			$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
			$sent = count( tests_retrieve_phpmailer_instance()->getToAddresses() );
			$this->assertSame( $i < 3 ? 1 : 0, $sent, "request $i" );
		}
	}

	public function test_change_post_changes_email() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$new = $this->email();
		$r   = $this->go( 'POST', Sesan_Links::url( 'change', $sub, $new ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( $new, $this->row( $sub->id )->email );
	}

	public function test_change_link_after_address_taken_refused() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$new = $this->email();
		$url = Sesan_Links::url( 'change', $sub, $new );
		Sesan_Subscribers::create( $new, 'active' );
		$r = $this->go( 'POST', $url );
		$this->assertSame( 400, $r['status'] );
		$this->assertStringContainsString( 'This link is invalid or has expired.', $r['body'] );
		$this->assertSame( $sub->email, $this->row( $sub->id )->email );
	}

	public function test_old_links_dead_after_change() {
		$sub    = Sesan_Subscribers::create( $this->email(), 'active' );
		$manage = Sesan_Links::url( 'manage', $sub );
		$this->go( 'POST', Sesan_Links::url( 'change', $sub, $this->email() ) );
		$r = $this->go( 'GET', $manage );
		$this->assertSame( 400, $r['status'] );
	}

	public function test_output_escapes_site_name() {
		$raw_name = static function () {
			return 'A<b>';
		};
		add_filter( 'pre_option_blogname', $raw_name );
		$sub = Sesan_Subscribers::create( $this->email(), 'pending' );
		$r   = $this->go( 'POST', Sesan_Links::url( 'confirm', $sub ) );
		remove_filter( 'pre_option_blogname', $raw_name );
		$this->assertStringContainsString( 'A&lt;b&gt;', $r['body'] );
		$this->assertStringNotContainsString( 'A<b>', $r['body'] );
	}

	public function test_maybe_handle_renders_page_escaped() {
		$raw_name = static function () {
			return 'A<b>';
		};
		add_filter( 'pre_option_blogname', $raw_name );
		$sub                       = Sesan_Subscribers::create( $this->email(), 'pending' );
		$_GET                      = wp_slash( $this->args( Sesan_Links::url( 'confirm', $sub ) ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		ob_start();
		Sesan_Pages::maybe_handle();
		$html = ob_get_clean();
		remove_filter( 'pre_option_blogname', $raw_name );
		$this->assertStringContainsString( '<!DOCTYPE html>', $html );
		$this->assertStringContainsString( 'Confirm subscription', $html );
		$this->assertStringContainsString( 'A&lt;b&gt;', $html );
		$this->assertStringNotContainsString( 'A<b>', $html );
		$this->assertSame( 'pending', $this->row( $sub->id )->status );
	}

	public function test_maybe_handle_post_with_signed_query() {
		$sub                       = Sesan_Subscribers::create( $this->email(), 'pending' );
		$_GET                      = wp_slash( $this->args( Sesan_Links::url( 'confirm', $sub ) ) );
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		ob_start();
		Sesan_Pages::maybe_handle();
		ob_end_clean();
		$this->assertSame( 'active', $this->row( $sub->id )->status );
	}

	public function test_maybe_handle_ignores_other_requests() {
		$_GET = array();
		ob_start();
		Sesan_Pages::maybe_handle();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_query_vars_registered() {
		$vars = apply_filters( 'query_vars', array() );
		foreach ( array( 'sesan_action', 'sesan_sid', 'sesan_p', 'sesan_exp', 'sesan_sig' ) as $v ) {
			$this->assertContains( $v, $vars );
		}
	}
}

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
		wp_unschedule_hook( 'sesan_send_change_confirmation' );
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
	 * Request an address change from the manage page.
	 *
	 * @param object $sub Subscriber.
	 * @param string $new New address.
	 * @return array
	 */
	private function request_change( object $sub, string $new ): array {
		return $this->go(
			'POST',
			Sesan_Links::url( 'manage', $sub ),
			array(
				'op'        => 'change',
				'new_email' => $new,
			)
		);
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

	public function test_confirm_replay_keeps_confirmed_at() {
		global $wpdb;
		$sub   = Sesan_Subscribers::create( $this->email(), 'pending' );
		$url   = Sesan_Links::url( 'confirm', $sub );
		$first = $this->go( 'POST', $url );
		$wpdb->update( Sesan_Install::subscribers_table(), array( 'confirmed_at' => '2020-01-01 00:00:00' ), array( 'id' => $sub->id ) ); // phpcs:ignore WordPress.DB
		$again = $this->go( 'POST', $url );
		$this->assertSame( $first, $again );
		$this->assertSame( 'active', $this->row( $sub->id )->status );
		$this->assertSame( '2020-01-01 00:00:00', $this->row( $sub->id )->confirmed_at );
	}

	public function test_expired_confirm_400() {
		$sub               = Sesan_Subscribers::create( $this->email(), 'pending' );
		$args              = $this->args( Sesan_Links::url( 'confirm', $sub ) );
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

	public function test_manage_change_schedules_mail_to_new_address_only() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$new = $this->email();
		$r   = $this->request_change( $sub, $new );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( array( array( $sub->id, $new ) ), $this->events( 'sesan_send_change_confirmation' ) );

		do_action( 'sesan_send_change_confirmation', $sub->id, $new );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( array( $new ), array_column( $mailer->getToAddresses(), 0 ) );
		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertSame( $sub->email, $this->row( $sub->id )->email );
	}

	public function test_manage_change_to_taken_address_same_message_no_mail() {
		$sub   = Sesan_Subscribers::create( $this->email(), 'active' );
		$taken = Sesan_Subscribers::create( $this->email(), 'active' );
		$r     = $this->request_change( $sub, $taken->email );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( array(), $this->events( 'sesan_send_change_confirmation' ) );
	}

	public function test_manage_change_to_current_address_same_message_no_mail() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$r   = $this->request_change( $sub, strtoupper( $sub->email ) );
		$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( array(), $this->events( 'sesan_send_change_confirmation' ) );
	}

	public function test_change_handler_skips_address_taken_meanwhile() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		$new = $this->email();
		$this->request_change( $sub, $new );
		Sesan_Subscribers::create( $new, 'pending' );
		do_action( 'sesan_send_change_confirmation', $sub->id, $new );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_change_handler_skips_deleted_or_current_address() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		do_action( 'sesan_send_change_confirmation', $sub->id, $sub->email );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		Sesan_Subscribers::delete( $sub->id );
		do_action( 'sesan_send_change_confirmation', $sub->id, $this->email() );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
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
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( array(), $this->events( 'sesan_send_change_confirmation' ) );
	}

	public function test_manage_change_rate_limited_per_subscriber() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		for ( $i = 0; $i < 4; $i++ ) {
			$before = count( $this->events( 'sesan_send_change_confirmation' ) );
			$r      = $this->request_change( $sub, $this->email() );
			$this->assertStringContainsString( 'Check your new inbox to confirm the change.', $r['body'] );
			$added = count( $this->events( 'sesan_send_change_confirmation' ) ) - $before;
			$this->assertSame( $i < 3 ? 1 : 0, $added, "request $i" );
		}
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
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

	public function test_manage_name_post_updates() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active', 'Old' );
		$url = Sesan_Links::url( 'manage', $sub );
		$r   = $this->go( 'POST', $url, array( 'op' => 'name', 'first_name' => ' <b>Ann</b> ' ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'Your name has been updated.', $r['body'] );
		$this->assertSame( 'Ann', $this->row( $sub->id )->first_name );

		$view = $this->go( 'GET', $url );
		$this->assertStringContainsString( '<h2>Your name</h2>', $view['body'] );
		$this->assertStringContainsString( 'name="first_name"', $view['body'] );
		$this->assertStringContainsString( 'value="Ann"', $view['body'] );
		$this->assertStringContainsString( 'maxlength="100"', $view['body'] );

		$this->go( 'POST', $url, array( 'op' => 'name', 'first_name' => '' ) );
		$this->assertSame( '', $this->row( $sub->id )->first_name );
	}

	public function test_manage_name_get_never_mutates() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active', 'Keep' );
		$this->go( 'GET', Sesan_Links::url( 'manage', $sub ) . '&op=name&first_name=X' );
		$this->assertSame( 'Keep', $this->row( $sub->id )->first_name );
	}

	public function test_unsubscribe_signed_url_cannot_change_name() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active', 'Keep' );
		$this->go( 'POST', Sesan_Links::url( 'confirm', $sub ), array( 'op' => 'name', 'first_name' => 'X' ) );
		$this->assertSame( 'Keep', $this->row( $sub->id )->first_name );
		$this->go( 'POST', Sesan_Links::url( 'unsubscribe', $sub ), array( 'op' => 'name', 'first_name' => 'X' ) );
		$this->assertNull( $this->row( $sub->id ) );
	}

	public function test_manage_last_name_shown_when_collected_and_updatable() {
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => true ) );
		$sub  = Sesan_Subscribers::create( $this->email(), 'active', 'Ann', 'Old' );
		$url  = Sesan_Links::url( 'manage', $sub );
		$view = $this->go( 'GET', $url );
		$this->assertStringContainsString( 'name="last_name"', $view['body'] );
		$this->assertStringContainsString( 'value="Old"', $view['body'] );
		$this->assertStringContainsString( 'autocomplete="family-name"', $view['body'] );

		$this->go( 'POST', $url, array( 'op' => 'name', 'first_name' => 'Ann', 'last_name' => ' <b>Lee</b> ' ) );
		$this->assertSame( 'Lee', $this->row( $sub->id )->last_name );
		$this->assertSame( 'Ann', $this->row( $sub->id )->first_name );

		$this->go( 'POST', $url, array( 'op' => 'name', 'first_name' => 'Ann' ) );
		$this->assertSame( 'Lee', $this->row( $sub->id )->last_name, 'A form without the last-name field leaves it alone.' );

		$this->go( 'POST', $url, array( 'op' => 'name', 'first_name' => 'Ann', 'last_name' => '' ) );
		$this->assertSame( '', $this->row( $sub->id )->last_name, 'An empty last-name field clears it.' );
		$this->assertSame( 'Ann', $this->row( $sub->id )->first_name );
	}

	public function test_manage_last_name_hidden_when_not_collected_and_empty() {
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => false ) );
		$sub  = Sesan_Subscribers::create( $this->email(), 'active', 'Ann' );
		$view = $this->go( 'GET', Sesan_Links::url( 'manage', $sub ) );
		$this->assertStringNotContainsString( 'name="last_name"', $view['body'] );

		$with = Sesan_Subscribers::create( $this->email(), 'active', 'Bo', 'Imported' );
		$view = $this->go( 'GET', Sesan_Links::url( 'manage', $with ) );
		$this->assertStringContainsString( 'name="last_name"', $view['body'], 'A stored last name can always be seen and cleared.' );
	}

	public function test_manage_last_name_value_is_escaped() {
		global $wpdb;
		$sub = Sesan_Subscribers::create( $this->email(), 'active', 'Ann', 'x' );
		// Store a hostile value directly, bypassing normalisation, to prove output escaping.
		$wpdb->update( Sesan_Install::subscribers_table(), array( 'last_name' => '"><script>x</script>' ), array( 'id' => $sub->id ) );
		$view = $this->go( 'GET', Sesan_Links::url( 'manage', $sub ) );
		$this->assertStringNotContainsString( '<script>x</script>', $view['body'] );
		$this->assertStringContainsString( 'value="&quot;&gt;&lt;script&gt;x&lt;/script&gt;"', $view['body'] );
	}

	public function test_confirm_get_page_auto_submits_with_button_fallback() {
		$sub  = Sesan_Subscribers::create( $this->email(), 'pending' );
		$url  = Sesan_Links::url( 'confirm', $sub );
		$page = $this->go( 'GET', $url );
		$this->assertTrue( $page['autosubmit'] );
		$this->assertStringContainsString( '>Please confirm your subscription.</p>', $page['body'], 'Neutral text until the script runs.' );
		$this->assertStringContainsString( 'data-sesan-confirming="Confirming your subscription…"', $page['body'] );
		$this->assertMatchesRegularExpression( '/<form method="post" action="[^"]+" data-sesan-autosubmit="1">/', $page['body'] );
		$this->assertStringContainsString( '<button type="submit">Confirm subscription</button>', $page['body'], 'Without JavaScript the button still works.' );
		$this->assertSame( 'pending', $this->row( $sub->id )->status, 'Loading the page itself still never confirms.' );
	}

	public function test_other_pages_do_not_auto_submit() {
		$sub = Sesan_Subscribers::create( $this->email(), 'active' );
		foreach ( array( 'unsubscribe', 'manage' ) as $action ) {
			$page = $this->go( 'GET', Sesan_Links::url( $action, $sub ) );
			$this->assertFalse( $page['autosubmit'], $action );
			$this->assertStringNotContainsString( 'data-sesan-autosubmit', $page['body'], $action );
		}
		$this->assertFalse( $this->go( 'POST', Sesan_Links::url( 'confirm', Sesan_Subscribers::create( $this->email(), 'pending' ) ) )['autosubmit'], 'The result page must not resubmit.' );
	}

	public function test_rendered_confirm_page_loads_auto_submit_script() {
		// Each real page load starts with a fresh script registry; earlier tests in
		// this process may already have printed the script.
		$saved_scripts         = $GLOBALS['wp_scripts'] ?? null;
		$saved_get             = $_GET;
		$saved_method          = $_SERVER['REQUEST_METHOD'] ?? null;
		$GLOBALS['wp_scripts'] = null;
		try {
			$sub                       = Sesan_Subscribers::create( $this->email(), 'pending' );
			$_GET                      = wp_slash( $this->args( Sesan_Links::url( 'confirm', $sub ) ) );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			ob_start();
			Sesan_Pages::maybe_handle();
			$html = (string) ob_get_clean();
			$this->assertMatchesRegularExpression( '#<script[^>]+src="[^"]*assets/confirm\.js\?ver=[^"]+"#', $html );

			$_GET = wp_slash( $this->args( Sesan_Links::url( 'unsubscribe', Sesan_Subscribers::create( $this->email(), 'active' ) ) ) );
			ob_start();
			Sesan_Pages::maybe_handle();
			$this->assertStringNotContainsString( 'confirm.js', (string) ob_get_clean() );
		} finally {
			$GLOBALS['wp_scripts'] = $saved_scripts;
			$_GET                  = $saved_get;
			if ( null === $saved_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $saved_method;
			}
		}
	}

	public function test_auto_submit_script_exists_and_targets_marked_forms_only() {
		$js = (string) file_get_contents( SESAN_DIR . 'assets/confirm.js' );
		$this->assertStringContainsString( 'form[data-sesan-autosubmit]', $js );
		$this->assertStringContainsString( '.submit()', $js );
		$this->assertStringContainsString( 'sessionStorage', $js, 'Back from the result page must not resubmit.' );
		$this->assertStringContainsString( 'pageshow', $js, 'A page restored from the back/forward cache must stay usable.' );
		$this->assertStringNotContainsString( '.disabled', $js, 'The fallback button is never disabled.' );
	}

	public function test_confirm_link_for_active_subscriber_says_already_subscribed() {
		$sub  = Sesan_Subscribers::create( $this->email(), 'pending' );
		$url  = Sesan_Links::url( 'confirm', $sub );
		$this->go( 'POST', $url );
		$before = $this->row( $sub->id )->confirmed_at;
		$page   = $this->go( 'GET', $url );
		$this->assertSame( 200, $page['status'] );
		$this->assertFalse( $page['autosubmit'], 'Nothing to submit.' );
		$this->assertStringContainsString( 'already subscribed', $page['body'] );
		$this->assertStringNotContainsString( '<form', $page['body'] );
		$this->assertSame( $before, $this->row( $sub->id )->confirmed_at );
	}
}

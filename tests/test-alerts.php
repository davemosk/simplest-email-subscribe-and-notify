<?php
/**
 * Subscriber alert tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Alerts.
 */
class Sesan_Test_Alerts extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Sesan_Settings::OPTION );
		reset_phpmailer_instance();
		add_filter( 'sesan_exit_after_page', '__return_false' );
		add_filter(
			'wp_mail_from',
			static function () {
				return 'site@example.com';
			}
		);
		_set_cron_array( array() );
	}

	private function settings( array $s ) {
		update_option( Sesan_Settings::OPTION, $s );
	}

	private function alert_events(): array {
		$found = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( $hooks['sesan_send_alert'] ?? array() as $event ) {
				$found[] = $event['args'];
			}
		}
		return $found;
	}

	private function confirm( object $sub ): void {
		parse_str( (string) wp_parse_url( Sesan_Links::url( 'confirm', $sub ), PHP_URL_QUERY ), $q );
		Sesan_Pages::dispatch( 'POST', $q, array() );
	}

	private function unsubscribe( object $sub, array $post = array() ): void {
		parse_str( (string) wp_parse_url( Sesan_Links::url( 'unsubscribe', $sub ), PHP_URL_QUERY ), $q );
		Sesan_Pages::dispatch( 'POST', $q, $post );
	}

	public function test_privacy_erasure_drops_queued_alerts_but_unsubscribe_keeps_its_own() {
		update_option( 'admin_email', 'admin@example.com' );
		$sub = Sesan_Subscribers::create( 'gone@example.com', 'pending', 'Gone' );
		$this->confirm( $sub );
		$other = Sesan_Subscribers::create( 'stay@example.com', 'pending' );
		$this->confirm( $other );
		$this->assertCount( 2, $this->alert_events() );

		$result = Sesan_Privacy::erase( 'GONE@example.com' );
		$this->assertTrue( $result['items_removed'] );
		$events = $this->alert_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'stay@example.com', $events[0][1] );

		// An ordinary unsubscribe deletes the row but its alert stays queued.
		$this->unsubscribe( Sesan_Subscribers::find( (int) $other->id ) );
		$this->assertContains( 'unsubscribed', array_column( $this->alert_events(), 0 ) );
	}

	public function test_recipient_falls_back_reply_to_then_from_then_admin_email() {
		update_option( 'admin_email', 'admin@example.com' );
		$this->assertSame( 'admin@example.com', Sesan_Alerts::recipient() );
		$this->settings( array( 'from_email' => 'news@example.org' ) );
		$this->assertSame( 'news@example.org', Sesan_Alerts::recipient() );
		$this->settings( array( 'from_email' => 'news@example.org', 'reply_to' => 'editor@example.org' ) );
		$this->assertSame( 'editor@example.org', Sesan_Alerts::recipient() );
		$this->settings( array( 'from_email' => 'news@example.org', 'reply_to' => 'editor@example.org', 'alert_email' => 'me@example.org' ) );
		$this->assertSame( 'me@example.org', Sesan_Alerts::recipient() );
	}

	public function test_alerts_on_by_default_and_can_be_turned_off() {
		$this->assertTrue( Sesan_Settings::defaults()['alert_enabled'] );
		$this->settings( array( 'alert_enabled' => false ) );
		$sub = Sesan_Subscribers::create( 'off@example.com', 'pending' );
		$this->confirm( $sub );
		$this->unsubscribe( Sesan_Subscribers::find( $sub->id ) );
		$this->assertSame( array(), $this->alert_events() );
	}

	public function test_confirming_schedules_one_alert_and_replay_does_not() {
		$this->settings( array( 'alert_enabled' => true ) );
		$sub = Sesan_Subscribers::create( 'new@example.com', 'pending', 'Aroha', 'Te Whare' );
		$this->confirm( $sub );
		$this->assertSame( array( array( 'subscribed', 'new@example.com', 'Aroha', 'Te Whare' ) ), $this->alert_events() );
		_set_cron_array( array() );
		$this->confirm( Sesan_Subscribers::find( $sub->id ) );
		$this->assertSame( array(), $this->alert_events(), 'A replayed confirm link is not a new subscription.' );
	}

	public function test_unsubscribing_schedules_an_alert_including_one_click() {
		$this->settings( array( 'alert_enabled' => true ) );
		$a = Sesan_Subscribers::create( 'a@example.com', 'active', 'Ann' );
		$this->unsubscribe( $a );
		$b = Sesan_Subscribers::create( 'b@example.com', 'active' );
		$this->unsubscribe( $b, array( 'List-Unsubscribe' => 'One-Click' ) );
		$this->assertSame(
			array(
				array( 'unsubscribed', 'a@example.com', 'Ann', '' ),
				array( 'unsubscribed', 'b@example.com', '', '' ),
			),
			$this->alert_events()
		);
	}

	public function test_admin_actions_do_not_alert() {
		$this->settings( array( 'alert_enabled' => true ) );
		Sesan_Admin_Subscribers::add( 'added@example.com', true, 'Ad' );
		Sesan_Admin_Subscribers::import_rows( array( array( 'email' => 'imp@example.com', 'first_name' => '', 'last_name' => '', 'status' => '' ) ) );
		$sub = Sesan_Subscribers::find_by_email( 'added@example.com' );
		Sesan_Admin_Subscribers::delete_ids( array( (int) $sub->id ) );
		Sesan_Privacy::erase( 'imp@example.com' );
		$this->assertSame( array(), $this->alert_events() );
	}

	public function test_alert_email_content_and_escaping() {
		update_option( 'blogname', 'Reshape' );
		$this->settings( array( 'alert_email' => 'me@example.org' ) );
		Sesan_Subscribers::create( 'x1@example.com', 'active' );
		Sesan_Subscribers::create( 'x2@example.com', 'active' );
		Sesan_Subscribers::create( 'p@example.com', 'pending' );
		Sesan_Alerts::handle( 'subscribed', 'aroha@example.com', 'Aroha <b>', 'Te Whare' );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'me@example.org', $mail->get_sent()->to[0][0] );
		$this->assertSame( '[Reshape] New subscriber: aroha@example.com', $mail->get_sent()->subject );
		$this->assertStringContainsString( 'Aroha <b> Te Whare (aroha@example.com) subscribed to Reshape.', $mail->AltBody );
		$this->assertStringContainsString( 'You now have 2 subscribers.', $mail->AltBody );
		$this->assertStringContainsString( 'Aroha &lt;b&gt; Te Whare', $mail->Body );
		$this->assertStringNotContainsString( 'Aroha <b>', $mail->Body );
		$admin = admin_url( 'admin.php?page=sesan-subscribers' );
		$this->assertStringEndsWith( 'Manage subscribers: ' . $admin, trim( $mail->AltBody ) );
		$this->assertStringContainsString( '<a href="' . esc_url( $admin ) . '">' . esc_html( $admin ) . '</a>', $mail->Body );

		reset_phpmailer_instance();
		Sesan_Alerts::handle( 'unsubscribed', 'gone@example.com', '', '' );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( '[Reshape] Unsubscribed: gone@example.com', $mail->get_sent()->subject );
		$this->assertStringContainsString( 'gone@example.com unsubscribed from Reshape.', $mail->AltBody );
		$this->assertStringNotContainsString( 'List-Unsubscribe', $mail->get_sent()->header, 'Admin alerts have no unsubscribe header.' );
	}

	public function test_handler_ignores_unknown_type() {
		$this->settings( array( 'alert_email' => 'me@example.org' ) );
		Sesan_Alerts::handle( 'bogus', 'x@example.com', '', '' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	public function test_settings_sanitize_alerts() {
		$out = Sesan_Settings::sanitize( array( 'alert_enabled' => '1', 'alert_email' => 'nope' ) );
		$this->assertTrue( $out['alert_enabled'] );
		$this->assertSame( '', $out['alert_email'] );
		update_option( Sesan_Settings::OPTION, array_merge( Sesan_Settings::defaults(), array( 'alert_enabled' => true ) ) );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'greeting' => 'Hi' ) )['alert_enabled'], 'A missing key keeps the stored value.' );
		$this->assertFalse( Sesan_Settings::sanitize( array( 'alert_enabled' => '0' ) )['alert_enabled'] );
	}

	public function test_settings_fields_render_with_fallback_hint() {
		update_option( 'admin_email', 'admin@example.com' );
		$this->settings( array( 'reply_to' => 'editor@example.org' ) );
		ob_start();
		Sesan_Admin_Settings::field_alerts();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="sesan_settings[alert_enabled]" value="0"', $html );
		$this->assertStringContainsString( 'Email me when someone subscribes or unsubscribes', $html );
		$this->assertStringContainsString( 'name="sesan_settings[alert_email]"', $html );
		$this->assertStringContainsString( 'placeholder="editor@example.org"', $html );
		$this->assertStringContainsString( 'Leave empty to use editor@example.org', $html );
	}

	public function test_manage_page_unsubscribe_alerts() {
		$this->settings( array( 'alert_enabled' => true ) );
		$sub = Sesan_Subscribers::create( 'm@example.com', 'active', 'Mo' );
		parse_str( (string) wp_parse_url( Sesan_Links::url( 'manage', $sub ), PHP_URL_QUERY ), $q );
		Sesan_Pages::dispatch( 'POST', $q, array( 'op' => 'unsubscribe' ) );
		$this->assertSame( array( array( 'unsubscribed', 'm@example.com', 'Mo', '' ) ), $this->alert_events() );
	}

	public function test_pending_person_unsubscribing_does_not_alert() {
		$this->settings( array( 'alert_enabled' => true ) );
		$sub = Sesan_Subscribers::create( 'never@example.com', 'pending' );
		$this->unsubscribe( $sub );
		$this->assertSame( array(), $this->alert_events(), 'They never subscribed, so there is nothing to report.' );
	}

	public function test_no_valid_recipient_sends_and_schedules_nothing() {
		// WordPress refuses to save an invalid admin_email, so inject it.
		add_filter( 'pre_option_admin_email', static function () {
			return 'not-an-email';
		} );
		$this->settings( array( 'alert_enabled' => true, 'alert_email' => 'bad', 'reply_to' => 'bad', 'from_email' => 'bad' ) );
		$this->assertSame( '', Sesan_Alerts::recipient() );
		$sub = Sesan_Subscribers::create( 'nr@example.com', 'pending' );
		$this->confirm( $sub );
		$this->assertSame( array(), $this->alert_events() );
		Sesan_Alerts::handle( 'subscribed', 'nr@example.com', '', '' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	public function test_cron_hook_reaches_handler() {
		Sesan_Plugin::boot();
		$this->settings( array( 'alert_email' => 'me@example.org' ) );
		do_action( 'sesan_send_alert', 'subscribed', 'hook@example.com', '', '' );
		$this->assertStringEndsWith( '] New subscriber: hook@example.com', tests_retrieve_phpmailer_instance()->get_sent()->subject );
	}

	public function test_racing_confirms_alert_once() {
		$this->settings( array( 'alert_enabled' => true ) );
		$sub = Sesan_Subscribers::create( 'race@example.com', 'pending' );
		// Both requests loaded the row while it was still pending.
		$stale = Sesan_Subscribers::find( $sub->id );
		$this->confirm( $sub );
		$fired = 0;
		$count = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'sesan_subscriber_confirmed', $count );
		$method = new ReflectionMethod( 'Sesan_Pages', 'do_confirm' );
		$method->setAccessible( true );
		$method->invoke( null, $stale );
		remove_action( 'sesan_subscriber_confirmed', $count );
		$this->assertSame( 0, $fired, 'The second, racing confirm must not fire again.' );
	}

	public function test_alert_subject_decodes_site_name_entities() {
		update_option( 'blogname', 'Tom & Jerry\'s' );
		$this->settings( array( 'alert_email' => 'me@example.org' ) );
		Sesan_Alerts::handle( 'subscribed', 'a@example.com', '', '' );
		$this->assertSame( "[Tom & Jerry's] New subscriber: a@example.com", tests_retrieve_phpmailer_instance()->get_sent()->subject );
	}
}


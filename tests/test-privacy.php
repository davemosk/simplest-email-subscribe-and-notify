<?php
/**
 * Privacy tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Privacy and the daily cleanup.
 */
class Sesan_Test_Privacy extends WP_UnitTestCase {

	public function test_exporter_returns_subscriber_data() {
		$row = Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		Sesan_Subscribers::activate( $row->id );
		$row    = Sesan_Subscribers::find( $row->id );
		$result = Sesan_Privacy::export( 'bob@example.com' );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$item = $result['data'][0];
		$this->assertSame( 'sesan-subscription', $item['group_id'] );
		$this->assertSame( 'Email subscription', $item['group_label'] );
		$this->assertSame( 'sesan-subscriber-' . $row->id, $item['item_id'] );
		$map = wp_list_pluck( $item['data'], 'value', 'name' );
		$this->assertSame( 'bob@example.com', $map['Email'] );
		$this->assertSame( 'active', $map['Status'] );
		$this->assertSame( $row->created_at, $map['Subscribed'] );
		$this->assertSame( $row->confirmed_at, $map['Confirmed'] );
	}

	public function test_exporter_unconfirmed_shows_dash_and_unknown_is_empty() {
		Sesan_Subscribers::create( 'p@example.com', 'pending' );
		$map = wp_list_pluck( Sesan_Privacy::export( 'p@example.com' )['data'][0]['data'], 'value', 'name' );
		$this->assertSame( '—', $map['Confirmed'] );
		$none = Sesan_Privacy::export( 'nobody@example.com' );
		$this->assertSame( array(), $none['data'] );
		$this->assertTrue( $none['done'] );
	}

	public function test_exporter_case_insensitive() {
		Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$this->assertCount( 1, Sesan_Privacy::export( ' BOB@Example.com ' )['data'] );
	}

	public function test_eraser_deletes_and_reports() {
		Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$result = Sesan_Privacy::erase( 'BOB@example.com' );
		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertTrue( $result['done'] );
		$this->assertNull( Sesan_Subscribers::find_by_email( 'bob@example.com' ) );
		$again = Sesan_Privacy::erase( 'bob@example.com' );
		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['done'] );
	}

	public function test_registered_under_key() {
		Sesan_Plugin::boot();
		$ex = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$er = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertArrayHasKey( 'simplest-email-subscribe-and-notify', $ex );
		$this->assertArrayHasKey( 'simplest-email-subscribe-and-notify', $er );
		$this->assertTrue( is_callable( $ex['simplest-email-subscribe-and-notify']['callback'] ) );
		$this->assertTrue( is_callable( $er['simplest-email-subscribe-and-notify']['callback'] ) );
	}

	public function test_policy_text_covers_required_points() {
		$text = Sesan_Privacy::policy_text();
		foreach ( array( 'email address', 'tracking', 'unsubscribe', '7 days', 'keyed hash', 'IP address for up to one hour', 'email address for up to 24 hours', 'change-of-address requests per subscriber for 24 hours', 'held until the confirmation email is sent', 'the site owner may be emailed your name and email address', 'Turnstile', 'Cloudflare', 'mail service' ) as $needle ) {
			$this->assertStringContainsString( $needle, $text );
		}
		$this->assertStringNotContainsString( 'signup and change-of-address requests store', $text );
		// Compare decoded: WP 7.2 kses rewrites &#039; as &#39;, which is the same character.
		$this->assertSame(
			html_entity_decode( $text, ENT_QUOTES | ENT_HTML5 ),
			html_entity_decode( wp_kses_post( $text ), ENT_QUOTES | ENT_HTML5 )
		);
	}

	public function test_exporter_includes_pending_change_for_subscriber_and_new_address() {
		$sub = Sesan_Subscribers::create( 'old@example.com', 'active' );
		Sesan_Mailer::schedule_change_confirmation( $sub, 'new@example.com' );

		$items = Sesan_Privacy::export( 'old@example.com' )['data'];
		$this->assertContains( 'sesan-pending-change-' . $sub->id, wp_list_pluck( $items, 'item_id' ) );

		$items = Sesan_Privacy::export( 'NEW@example.com' )['data'];
		$this->assertCount( 1, $items );
		$this->assertSame( 'sesan-pending-change-' . $sub->id, $items[0]['item_id'] );
		$map = wp_list_pluck( $items[0]['data'], 'value', 'name' );
		$this->assertSame( 'new@example.com', $map['Requested new email'] );
	}

	public function test_eraser_unschedules_pending_change_by_new_address() {
		$sub = Sesan_Subscribers::create( 'old@example.com', 'active' );
		Sesan_Mailer::schedule_change_confirmation( $sub, 'new@example.com' );
		$result = Sesan_Privacy::erase( 'new@example.com' );
		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_change_confirmation', array( (int) $sub->id, 'new@example.com' ) ) );
		$this->assertNotNull( Sesan_Subscribers::find( $sub->id ), 'The existing subscription belongs to someone else and stays.' );
	}

	public function test_deleting_subscriber_unschedules_pending_events() {
		Sesan_Plugin::boot();
		$sub = Sesan_Subscribers::create( 'old@example.com', 'pending' );
		Sesan_Mailer::schedule_confirmation( $sub );
		Sesan_Mailer::schedule_change_confirmation( $sub, 'new@example.com' );
		Sesan_Subscribers::delete( (int) $sub->id );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_confirmation', array( (int) $sub->id ) ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_change_confirmation', array( (int) $sub->id, 'new@example.com' ) ) );
	}

	public function test_daily_cleanup_purges() {
		global $wpdb;
		$old = Sesan_Subscribers::create( 'old@example.com', 'pending' );
		$new = Sesan_Subscribers::create( 'new@example.com', 'pending' );
		$wpdb->update(
			Sesan_Install::subscribers_table(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ),
			array( 'id' => $old->id )
		);
		Sesan_Plugin::boot();
		do_action( 'sesan_daily_cleanup' );
		$this->assertNull( Sesan_Subscribers::find( $old->id ) );
		$this->assertNotNull( Sesan_Subscribers::find( $new->id ) );
	}

	public function test_exporter_includes_names() {
		Sesan_Subscribers::create( 'nm@example.com', 'active', 'Aroha', 'Whare' );
		$map = wp_list_pluck( Sesan_Privacy::export( 'nm@example.com' )['data'][0]['data'], 'value', 'name' );
		$this->assertSame( 'Aroha', $map['First name'] );
		$this->assertSame( 'Whare', $map['Last name'] );
	}

	public function test_policy_text_mentions_name() {
		$this->assertStringContainsString( 'If you give your name, we store it with your subscription and use it to greet you in emails.', Sesan_Privacy::policy_text() );
	}
}

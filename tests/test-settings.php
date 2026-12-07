<?php
/**
 * Settings tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Settings.
 */
class Sesan_Test_Settings extends WP_UnitTestCase {

	public function test_defaults_returned_when_unset() {
		delete_option( Sesan_Settings::OPTION );
		$this->assertSame( 20, Sesan_Settings::get( 'batch_size' ) );
	}

	public function test_sanitize_strips_tags_and_clamps() {
		$out = Sesan_Settings::sanitize(
			array(
				'subject'    => "Hi <b>x</b>\nInjected: y",
				'batch_size' => 9999,
				'ip_source'  => 'evil',
			)
		);
		$this->assertSame( 'Hi x Injected: y', $out['subject'] );
		$this->assertSame( 500, $out['batch_size'] );
		$this->assertSame( 'auto', $out['ip_source'] );
		$this->assertSame( 'auto', Sesan_Settings::sanitize( array( 'ip_source' => 'auto' ) )['ip_source'] );
		$this->assertSame( 'direct', Sesan_Settings::sanitize( array( 'ip_source' => 'direct' ) )['ip_source'] );
	}

	public function test_settings_sanitize_greeting_and_ask_first_name() {
		$defaults = Sesan_Settings::defaults();
		$this->assertSame( 'Hi {first_name},', $defaults['greeting'] );
		$this->assertTrue( $defaults['ask_first_name'] );

		$out = Sesan_Settings::sanitize(
			array(
				'greeting'       => "Kia ora <b>{first_name}</b>\nthere",
				'ask_first_name' => '0',
			)
		);
		$this->assertSame( 'Kia ora {first_name} there', $out['greeting'] );
		$this->assertFalse( $out['ask_first_name'] );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'ask_first_name' => '1' ) )['ask_first_name'] );
		$this->assertSame( '', Sesan_Settings::sanitize( array( 'greeting' => '' ) )['greeting'] );
	}

	public function test_sanitize_keeps_ask_first_name_when_missing() {
		delete_option( Sesan_Settings::OPTION );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'greeting' => 'Hi' ) )['ask_first_name'] );

		update_option(
			Sesan_Settings::OPTION,
			array_merge( Sesan_Settings::defaults(), array( 'ask_first_name' => false ) )
		);
		$this->assertFalse( Sesan_Settings::sanitize( array( 'greeting' => 'Hi' ) )['ask_first_name'] );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'ask_first_name' => '1' ) )['ask_first_name'] );

		update_option(
			Sesan_Settings::OPTION,
			array_merge( Sesan_Settings::defaults(), array( 'ask_first_name' => true ) )
		);
		$this->assertTrue( Sesan_Settings::sanitize( array( 'greeting' => 'Hi' ) )['ask_first_name'] );
		$this->assertFalse( Sesan_Settings::sanitize( array( 'ask_first_name' => '0' ) )['ask_first_name'] );
	}

	public function test_default_template_text_is_translatable() {
		$filter = static function ( $translation, $text, $domain ) {
			return 'simplest-email-subscribe-and-notify' === $domain ? 'T:' . $text : $translation;
		};
		add_filter( 'gettext', $filter, 10, 3 );
		$defaults = Sesan_Settings::defaults();
		remove_filter( 'gettext', $filter, 10 );
		$this->assertSame( 'T:New post on {site_name}: {post_title}', $defaults['subject'] );
		$this->assertSame( 'T:A new post has been published on {site_name}.', $defaults['intro'] );
		$this->assertSame( 'T:Read the post', $defaults['button_label'] );
		$this->assertSame( "T:You're receiving this because you subscribed to {site_name}.", $defaults['footer'] );
	}

	public function test_ask_last_name_default_and_sanitize() {
		delete_option( Sesan_Settings::OPTION );
		$this->assertTrue( Sesan_Settings::defaults()['ask_last_name'] );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'greeting' => 'Hi' ) )['ask_last_name'] );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'ask_last_name' => '1' ) )['ask_last_name'] );
		update_option( Sesan_Settings::OPTION, array_merge( Sesan_Settings::defaults(), array( 'ask_last_name' => true ) ) );
		$this->assertTrue( Sesan_Settings::sanitize( array( 'greeting' => 'Hi' ) )['ask_last_name'], 'Missing key keeps the stored value.' );
		$this->assertFalse( Sesan_Settings::sanitize( array( 'ask_last_name' => '0' ) )['ask_last_name'] );
	}

	public function test_signoff_default_empty_and_keeps_lines() {
		$this->assertSame( '', Sesan_Settings::defaults()['signoff'] );
		$out = Sesan_Settings::sanitize( array( 'signoff' => "Ngā mihi\n<b>Dave</b>" ) );
		$this->assertSame( "Ngā mihi\nDave", $out['signoff'] );
	}

	public function test_post_body_sanitize() {
		$this->assertSame( 'more', Sesan_Settings::defaults()['post_body'] );
		foreach ( array( 'excerpt', 'more', 'full' ) as $v ) {
			$this->assertSame( $v, Sesan_Settings::sanitize( array( 'post_body' => $v ) )['post_body'] );
		}
		$this->assertSame( 'more', Sesan_Settings::sanitize( array( 'post_body' => 'bogus' ) )['post_body'] );
	}

	public function test_sanitize_from_and_reply_to() {
		$d = Sesan_Settings::defaults();
		$this->assertSame( '', $d['from_name'] );
		$this->assertSame( '', $d['from_email'] );
		$this->assertSame( '', $d['reply_to'] );

		$out = Sesan_Settings::sanitize(
			array(
				'from_name'  => "Reshape <b>Updates</b>\r\nBcc: x@evil.test",
				'from_email' => ' News@Example.org ',
				'reply_to'   => 'not an email',
			)
		);
		$this->assertSame( 'Reshape Updates Bcc: x@evil.test', $out['from_name'], 'Tags and line breaks are removed.' );
		$this->assertStringNotContainsString( "\n", $out['from_name'] );
		$this->assertSame( 'News@Example.org', $out['from_email'] );
		$this->assertSame( '', $out['reply_to'], 'An invalid address is cleared.' );
		$this->assertSame( 'Quote', Sesan_Settings::sanitize( array( 'from_name' => '"Quote" <>' ) )['from_name'], 'Quotes and angle brackets are removed.' );
		$this->assertSame( 100, mb_strlen( Sesan_Settings::sanitize( array( 'from_name' => str_repeat( 'é', 150 ) ) )['from_name'] ) );
		$this->assertSame( 'Foo Bar', Sesan_Settings::sanitize( array( 'from_name' => 'Foo < Bar' ) )['from_name'], 'A lone < is removed, not stored as &lt;.' );
		$this->assertSame( 'Back slash', Sesan_Settings::sanitize( array( 'from_name' => 'Back\\ slash' ) )['from_name'] );
	}

	/**
	 * Changing a setting that alters the form's HTML clears page caches;
	 * other settings don't.
	 */
	public function test_form_setting_change_purges_page_caches() {
		delete_option( Sesan_Settings::OPTION );
		$purges = 0;
		$count  = static function () use ( &$purges ) {
			++$purges;
		};
		add_action( 'wphb_clear_page_cache', $count );

		update_option( Sesan_Settings::OPTION, array( 'subject' => 'Hello' ) );
		$this->assertSame( 0, $purges, 'Adding the option without form settings changes nothing.' );

		update_option( Sesan_Settings::OPTION, array( 'subject' => 'Changed' ) );
		$this->assertSame( 0, $purges, 'Email-only settings leave the form alone.' );

		update_option(
			Sesan_Settings::OPTION,
			array(
				'subject'              => 'Changed',
				'turnstile_site_key'   => 'site',
				'turnstile_secret_key' => 'secret',
			)
		);
		$this->assertSame( 1, $purges, 'Turning Turnstile on purges.' );

		update_option(
			Sesan_Settings::OPTION,
			array(
				'subject'              => 'Changed',
				'turnstile_site_key'   => 'site',
				'turnstile_secret_key' => 'secret',
				'ask_last_name'        => false,
			)
		);
		$this->assertSame( 2, $purges, 'Hiding a form field purges.' );

		delete_option( Sesan_Settings::OPTION );
		add_option( Sesan_Settings::OPTION, array( 'ask_first_name' => false ) );
		$this->assertSame( 3, $purges, 'Adding the option with a form change purges.' );

		remove_action( 'wphb_clear_page_cache', $count );
	}

	/**
	 * The purge also fires the plugin's own action, for other cache plugins.
	 */
	public function test_purge_fires_own_action() {
		$fired = did_action( 'sesan_purge_page_cache' );
		Sesan_Settings::purge_page_caches();
		$this->assertSame( $fired + 1, did_action( 'sesan_purge_page_cache' ) );
	}
}


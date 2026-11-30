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
		$this->assertSame( 50, Sesan_Settings::get( 'batch_size' ) );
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
		$this->assertSame( 'direct', $out['ip_source'] );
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
}

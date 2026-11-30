<?php
/**
 * Signed link tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Links.
 */
class Sesan_Test_Links extends WP_UnitTestCase {

	/**
	 * Parse a URL's query string into args.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private function args( string $url ): array {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	/**
	 * Sign args the way the plugin does.
	 *
	 * @param array  $args Args.
	 * @param object $sub  Subscriber.
	 * @return string
	 */
	private function sign( array $args, object $sub ): string {
		return hash_hmac( 'sha256', "{$args['sesan_action']}|{$args['sesan_sid']}|{$args['sesan_p']}|{$args['sesan_exp']}", wp_salt( 'auth' ) . $sub->secret );
	}

	public function test_url_round_trip() {
		$sub  = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$url  = Sesan_Links::url( 'manage', $sub );
		$this->assertStringStartsWith( home_url( '/' ), $url );
		$args = $this->args( $url );
		$this->assertSame( $sub->id, Sesan_Links::verify( $args )->id );
	}

	public function test_tampered_payload_rejected() {
		$sub      = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$args     = $this->args( Sesan_Links::url( 'change', $sub, 'new@example.com' ) );
		$this->assertSame( $sub->id, Sesan_Links::verify( $args )->id );
		$args['sesan_p'] = 'evil@example.com';
		$this->assertNull( Sesan_Links::verify( $args ) );
	}

	public function test_expired_link_rejected() {
		$sub         = Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$args        = $this->args( Sesan_Links::url( 'confirm', $sub ) );
		$args['sesan_exp'] = (string) ( time() - 1 );
		$args['sesan_sig'] = $this->sign( $args, $sub );
		$this->assertNull( Sesan_Links::verify( $args ) );
	}

	public function test_confirm_with_zero_exp_rejected() {
		$sub         = Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$args        = $this->args( Sesan_Links::url( 'confirm', $sub ) );
		$args['sesan_exp'] = '0';
		$args['sesan_sig'] = $this->sign( $args, $sub );
		$this->assertNull( Sesan_Links::verify( $args ) );
	}

	public function test_action_swap_rejected() {
		$sub                  = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$args                 = $this->args( Sesan_Links::url( 'unsubscribe', $sub ) );
		$args['sesan_action'] = 'manage';
		$this->assertNull( Sesan_Links::verify( $args ) );
	}

	public function test_missing_keys_and_unknown_sid_rejected() {
		$sub = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$this->assertNull( Sesan_Links::verify( array() ) );
		$args = $this->args( Sesan_Links::url( 'manage', $sub ) );
		unset( $args['sesan_sig'] );
		$this->assertNull( Sesan_Links::verify( $args ) );
		$args        = $this->args( Sesan_Links::url( 'manage', $sub ) );
		$args['sesan_sid'] = '999999';
		$this->assertNull( Sesan_Links::verify( $args ) );
	}

	public function test_secret_regeneration_invalidates_links() {
		$sub  = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$args = $this->args( Sesan_Links::url( 'manage', $sub ) );
		Sesan_Subscribers::change_email( $sub->id, 'new@example.com' );
		$this->assertNull( Sesan_Links::verify( $args ) );
	}

	public function test_manage_link_never_expires() {
		$sub  = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$args = $this->args( Sesan_Links::url( 'manage', $sub ) );
		$this->assertSame( '0', $args['sesan_exp'] );
		$this->assertNotNull( Sesan_Links::verify( $args ) );
	}

	public function test_payload_with_special_characters_round_trips() {
		$sub     = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$payload = 'a+b&c=d@example.com';
		$args    = $this->args( Sesan_Links::url( 'change', $sub, $payload ) );
		$this->assertSame( $payload, $args['sesan_p'] );
		$this->assertSame( $sub->id, Sesan_Links::verify( $args )->id );
	}
}

<?php
/**
 * Subscribers repository tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Subscribers.
 */
class Sesan_Test_Subscribers extends WP_UnitTestCase {

	/**
	 * Backdate a subscriber's created_at.
	 *
	 * @param int $id   Subscriber ID.
	 * @param int $days Days ago.
	 */
	private function backdate( int $id, int $days ): void {
		global $wpdb;
		$wpdb->update(
			Sesan_Install::subscribers_table(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ),
			array( 'id' => $id )
		);
	}

	public function test_normalize_email_case_and_whitespace() {
		$this->assertSame( 'bob@example.com', Sesan_Subscribers::normalize_email( ' Bob@Example.COM ' ) );
		$this->assertSame( '', Sesan_Subscribers::normalize_email( 'not-an-email' ) );
	}

	public function test_create_rejects_duplicate_differing_in_case() {
		$this->assertNotNull( Sesan_Subscribers::create( 'bob@example.com', 'pending' ) );
		$this->assertNull( Sesan_Subscribers::create( 'BOB@example.com ', 'pending' ) );
	}

	public function test_create_sets_fields() {
		$pending = Sesan_Subscribers::create( 'p@example.com', 'pending' );
		$active  = Sesan_Subscribers::create( 'a@example.com', 'active' );
		$this->assertIsInt( $pending->id );
		$this->assertSame( 64, strlen( $pending->secret ) );
		$this->assertNull( $pending->confirmed_at );
		$this->assertNotNull( $active->confirmed_at );
		$this->assertNull( Sesan_Subscribers::create( 'bad', 'pending' ) );
	}

	public function test_find_by_email_normalizes() {
		$sub   = Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$found = Sesan_Subscribers::find_by_email( ' BOB@Example.com' );
		$this->assertSame( $sub->id, $found->id );
		$this->assertSame( $sub->id, Sesan_Subscribers::find( $sub->id )->id );
		$this->assertNull( Sesan_Subscribers::find( 999999 ) );
	}

	public function test_activate() {
		$sub = Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$this->assertTrue( Sesan_Subscribers::activate( $sub->id ) );
		$after = Sesan_Subscribers::find( $sub->id );
		$this->assertSame( 'active', $after->status );
		$this->assertNotNull( $after->confirmed_at );
	}

	public function test_change_email_regenerates_secret_and_refuses_taken() {
		$sub = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		Sesan_Subscribers::create( 'other@example.com', 'active' );
		$this->assertTrue( Sesan_Subscribers::change_email( $sub->id, 'New@Example.com' ) );
		$after = Sesan_Subscribers::find( $sub->id );
		$this->assertSame( 'new@example.com', $after->email );
		$this->assertNotSame( $sub->secret, $after->secret );
		$this->assertFalse( Sesan_Subscribers::change_email( $sub->id, 'other@example.com' ) );
		$this->assertFalse( Sesan_Subscribers::change_email( $sub->id, 'nope' ) );
	}

	public function test_purge_stale_pending_only_old_pending() {
		$old    = Sesan_Subscribers::create( 'old@example.com', 'pending' );
		$recent = Sesan_Subscribers::create( 'recent@example.com', 'pending' );
		$active = Sesan_Subscribers::create( 'active@example.com', 'active' );
		$this->backdate( $old->id, 8 );
		$this->backdate( $recent->id, 1 );
		$this->backdate( $active->id, 30 );
		$this->assertSame( 1, Sesan_Subscribers::purge_stale_pending() );
		$this->assertNull( Sesan_Subscribers::find( $old->id ) );
		$this->assertNotNull( Sesan_Subscribers::find( $recent->id ) );
		$this->assertNotNull( Sesan_Subscribers::find( $active->id ) );
	}

	public function test_delete_fires_action() {
		$sub    = Sesan_Subscribers::create( 'bob@example.com', 'active' );
		$before = did_action( 'sesan_subscriber_deleted' );
		Sesan_Subscribers::delete( $sub->id );
		$this->assertSame( $before + 1, did_action( 'sesan_subscriber_deleted' ) );
		$this->assertNull( Sesan_Subscribers::find( $sub->id ) );
	}

	public function test_active_ids() {
		$a = Sesan_Subscribers::create( 'a@example.com', 'active' );
		Sesan_Subscribers::create( 'p@example.com', 'pending' );
		$this->assertSame( array( $a->id ), Sesan_Subscribers::active_ids() );
	}

	public function test_query_search_status_paging_and_order() {
		Sesan_Subscribers::create( 'alice@example.com', 'active' );
		Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		Sesan_Subscribers::create( 'carol@other.org', 'active' );

		$res = Sesan_Subscribers::query( array( 'search' => 'example' ) );
		$this->assertSame( 2, $res['total'] );

		$res = Sesan_Subscribers::query( array( 'status' => 'active', 'orderby' => 'email', 'order' => 'ASC' ) );
		$this->assertSame( 2, $res['total'] );
		$this->assertSame( 'alice@example.com', $res['items'][0]->email );

		$res = Sesan_Subscribers::query( array( 'per_page' => 1, 'paged' => 2, 'orderby' => 'email', 'order' => 'ASC' ) );
		$this->assertSame( 3, $res['total'] );
		$this->assertCount( 1, $res['items'] );
		$this->assertSame( 'bob@example.com', $res['items'][0]->email );

		$res = Sesan_Subscribers::query( array( 'orderby' => 'id; DROP TABLE x', 'order' => 'sideways' ) );
		$this->assertSame( 3, $res['total'] );
	}

	public function test_normalize_name_cleans_and_caps() {
		$this->assertSame( 'Aroha Te Whare', Sesan_Subscribers::normalize_name( "  Aroha \t <b>Te</b>  Whare " ) );
		$this->assertSame( 100, mb_strlen( Sesan_Subscribers::normalize_name( str_repeat( 'é', 150 ) ) ) );
	}

	public function test_create_stores_names() {
		$row = Sesan_Subscribers::create( 'n@example.com', 'active', ' Aroha ', 'Te  Whare' );
		$this->assertSame( 'Aroha', $row->first_name );
		$this->assertSame( 'Te Whare', $row->last_name );
		$plain = Sesan_Subscribers::create( 'p@example.com', 'pending' );
		$this->assertSame( '', $plain->first_name );
		$this->assertSame( '', $plain->last_name );
	}

	public function test_set_names_null_leaves_field() {
		$row = Sesan_Subscribers::create( 's@example.com', 'active', 'Aroha', 'Whare' );
		$this->assertTrue( Sesan_Subscribers::set_names( $row->id, null, 'Ngata' ) );
		$row = Sesan_Subscribers::find( $row->id );
		$this->assertSame( 'Aroha', $row->first_name );
		$this->assertSame( 'Ngata', $row->last_name );
		$this->assertTrue( Sesan_Subscribers::set_names( $row->id, '', null ) );
		$row = Sesan_Subscribers::find( $row->id );
		$this->assertSame( '', $row->first_name );
		$this->assertSame( 'Ngata', $row->last_name );
		$this->assertTrue( Sesan_Subscribers::set_names( $row->id, null, null ) );
	}

	public function test_query_search_matches_first_name() {
		Sesan_Subscribers::create( 'a@example.com', 'active', 'Zelda', 'Quux' );
		Sesan_Subscribers::create( 'b@example.com', 'active', 'Bob', 'Marley' );
		$this->assertSame( 1, Sesan_Subscribers::query( array( 'search' => 'zeld' ) )['total'] );
		$this->assertSame( 1, Sesan_Subscribers::query( array( 'search' => 'Marl' ) )['total'] );
		$this->assertSame( 1, Sesan_Subscribers::query( array( 'search' => 'b@exa' ) )['total'] );
	}

	public function test_activate_only_activates_pending_once() {
		$sub = Sesan_Subscribers::create( 'once@example.com', 'pending' );
		$this->assertTrue( Sesan_Subscribers::activate( (int) $sub->id ) );
		$first = Sesan_Subscribers::find( (int) $sub->id )->confirmed_at;
		$this->assertFalse( Sesan_Subscribers::activate( (int) $sub->id ), 'A second activation (e.g. a racing request) changes nothing.' );
		$this->assertSame( $first, Sesan_Subscribers::find( (int) $sub->id )->confirmed_at );
		$this->assertFalse( Sesan_Subscribers::activate( 999999 ), 'Unknown id.' );
	}
}

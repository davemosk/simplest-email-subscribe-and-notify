<?php
/**
 * Subscribers admin page tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Admin_Subscribers.
 */
class Sesan_Test_Admin_Subscribers extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function set_up() {
		parent::set_up();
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
	 * Become an administrator.
	 */
	private function be_admin() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Skip confirmation creates an active subscriber, no mail.
	 */
	public function test_add_with_skip_is_active_no_mail() {
		$this->assertSame( 'added', Sesan_Admin_Subscribers::add( 'a@example.com', true ) );
		$this->assertSame( 'active', Sesan_Subscribers::find_by_email( 'a@example.com' )->status );
		$this->assertCount( 0, $GLOBALS['phpmailer']->mock_sent );
	}

	/**
	 * Without skip: pending and a confirmation mail.
	 */
	public function test_add_without_skip_pending_and_mailed() {
		$this->assertSame( 'invited', Sesan_Admin_Subscribers::add( 'b@example.com', false ) );
		$this->assertSame( 'pending', Sesan_Subscribers::find_by_email( 'b@example.com' )->status );
		$this->assertCount( 1, $GLOBALS['phpmailer']->mock_sent );
	}

	/**
	 * Existing address is reported, untouched, unmailed.
	 */
	public function test_add_existing_reports_exists() {
		Sesan_Subscribers::create( 'c@example.com', 'pending' );
		$this->assertSame( 'exists', Sesan_Admin_Subscribers::add( 'C@Example.com', true ) );
		$this->assertSame( 'pending', Sesan_Subscribers::find_by_email( 'c@example.com' )->status );
		$this->assertCount( 0, $GLOBALS['phpmailer']->mock_sent );
	}

	/**
	 * Invalid address.
	 */
	public function test_add_invalid() {
		$this->assertSame( 'invalid', Sesan_Admin_Subscribers::add( 'not-an-email', true ) );
		$this->assertSame( 'invalid', Sesan_Admin_Subscribers::add( '', false ) );
	}

	/**
	 * Deleting removes rows and their queue entries.
	 */
	public function test_delete_ids_removes_and_drops_queue() {
		global $wpdb;
		$a    = Sesan_Subscribers::create( 'd1@example.com', 'active' );
		$b    = Sesan_Subscribers::create( 'd2@example.com', 'active' );
		$post = self::factory()->post->create();
		Sesan_Queue::enqueue_post( $post );
		$this->assertSame( 2, Sesan_Admin_Subscribers::delete_ids( array( $a->id, $b->id, 0, 999999 ) ) );
		$this->assertNull( Sesan_Subscribers::find( (int) $a->id ) );
		$table = Sesan_Install::queue_table();
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Non-admins cannot add.
	 */
	public function test_non_admin_cannot_add() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_add_subscriber' );
		$_POST['email']       = 'x@example.com';
		try {
			Sesan_Admin_Subscribers::handle_add();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( Sesan_Subscribers::find_by_email( 'x@example.com' ) );
		}
	}

	/**
	 * Add handler works for an admin and redirects with a notice.
	 */
	public function test_handle_add_as_admin() {
		$this->be_admin();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_add_subscriber' );
		$_POST['email']       = 'y@example.com';
		$_POST['skip']        = '1';
		$seen                 = '';
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$seen ) {
				$seen = $location;
				return $location;
			},
			5
		);
		Sesan_Admin_Subscribers::handle_add();
		$this->assertSame( 'active', Sesan_Subscribers::find_by_email( 'y@example.com' )->status );
		$this->assertStringContainsString( 'sesan_notice=added', $seen );
	}

	/**
	 * Single delete link needs a valid nonce.
	 */
	public function test_handle_delete_nonce_and_capability() {
		$sub = Sesan_Subscribers::create( 'z@example.com', 'active' );
		$this->be_admin();
		$_REQUEST['id']       = (string) $sub->id;
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			Sesan_Admin_Subscribers::handle_delete();
			$this->fail( 'Expected die.' );
		} catch ( WPDieException $e ) {
			$this->assertNotNull( Sesan_Subscribers::find( (int) $sub->id ) );
		}
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_delete_subscriber' );
		Sesan_Admin_Subscribers::handle_delete();
		$this->assertNull( Sesan_Subscribers::find( (int) $sub->id ) );
	}

	/**
	 * Search uses a partial match; hostile search term is escaped on output.
	 */
	public function test_list_table_search_and_escaping() {
		Sesan_Subscribers::create( 'alice@example.com', 'active' );
		Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		Sesan_Subscribers::create( 'a_c@example.com', 'active' );
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );

		$_REQUEST['s'] = 'lic';
		$table         = Sesan_Admin_Subscribers::list_table();
		$table->prepare_items();
		$this->assertCount( 1, $table->items );
		$this->assertSame( 'alice@example.com', $table->items[0]->email );

		$_REQUEST['s'] = 'a_c'; // Underscore is literal, not a wildcard.
		$table         = Sesan_Admin_Subscribers::list_table();
		$table->prepare_items();
		$this->assertCount( 1, $table->items );

		$_REQUEST['s'] = '"><script>alert(1)</script>';
		$_GET['s']     = $_REQUEST['s'];
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)', $html );
	}

	/**
	 * Rows render the email, status and views show counts.
	 */
	public function test_list_table_renders_rows_and_views() {
		Sesan_Subscribers::create( 'alice@example.com', 'active' );
		Sesan_Subscribers::create( 'bob@example.com', 'pending' );
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		unset( $_REQUEST['s'] );
		$_REQUEST['status'] = 'pending';
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'bob@example.com', $html );
		$this->assertStringNotContainsString( 'alice@example.com', $html );
		$this->assertStringContainsString( 'Active', $html );
		$this->assertStringContainsString( 'sesan_delete_subscriber', $html );
	}

	/**
	 * Bulk delete uses the standard bulk nonce and capability.
	 */
	public function test_bulk_delete() {
		$a = Sesan_Subscribers::create( 'k1@example.com', 'active' );
		$b = Sesan_Subscribers::create( 'k2@example.com', 'pending' );
		$this->be_admin();
		$_POST['action']      = 'delete';
		$_POST['subscriber']  = array( (string) $a->id, (string) $b->id );
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			Sesan_Admin_Subscribers::handle_bulk();
			$this->fail( 'Expected die.' );
		} catch ( WPDieException $e ) {
			$this->assertNotNull( Sesan_Subscribers::find( (int) $a->id ) );
		}
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-subscribers' );
		Sesan_Admin_Subscribers::handle_bulk();
		$this->assertNull( Sesan_Subscribers::find( (int) $a->id ) );
		$this->assertNull( Sesan_Subscribers::find( (int) $b->id ) );
	}
}

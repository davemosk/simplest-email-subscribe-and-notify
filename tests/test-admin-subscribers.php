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
		wp_unschedule_hook( 'sesan_send_confirmation' );
	}

	/**
	 * Args of every scheduled confirmation event.
	 *
	 * @return array[]
	 */
	private function events(): array {
		$found = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( $hooks['sesan_send_confirmation'] ?? array() as $event ) {
				$found[] = $event['args'];
			}
		}
		return $found;
	}

	/**
	 * Clean globals.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_FILES   = array();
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
	 * Without skip: pending, and the confirmation goes through the scheduled event.
	 */
	public function test_add_without_skip_pending_and_scheduled() {
		$this->assertSame( 'invited', Sesan_Admin_Subscribers::add( 'b@example.com', false ) );
		$sub = Sesan_Subscribers::find_by_email( 'b@example.com' );
		$this->assertSame( 'pending', $sub->status );
		$this->assertCount( 0, $GLOBALS['phpmailer']->mock_sent );
		$this->assertSame( array( array( $sub->id ) ), $this->events() );
		do_action( 'sesan_send_confirmation', $sub->id );
		$this->assertCount( 1, $GLOBALS['phpmailer']->mock_sent );
		$this->assertSame( array( 'b@example.com' ), array_column( $GLOBALS['phpmailer']->getToAddresses(), 0 ) );
	}

	/**
	 * A failure to schedule is reported.
	 */
	public function test_add_reports_invite_failed_when_scheduling_fails() {
		add_filter( 'pre_schedule_event', '__return_false' );
		$this->assertSame( 'invite_failed', Sesan_Admin_Subscribers::add( 'f@example.com', false ) );
		remove_filter( 'pre_schedule_event', '__return_false' );
		$this->assertSame( 'pending', Sesan_Subscribers::find_by_email( 'f@example.com' )->status );

		$error = static function () {
			return new WP_Error( 'x', 'no' );
		};
		add_filter( 'pre_schedule_event', $error );
		$this->assertSame( 'invite_failed', Sesan_Admin_Subscribers::add( 'g@example.com', false ) );
		remove_filter( 'pre_schedule_event', $error );
	}

	/**
	 * The invite_failed notice text.
	 */
	public function test_invite_failed_notice() {
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		$_GET['sesan_notice'] = 'invite_failed';
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Subscriber added, but the confirmation email could not be scheduled.', $html );
	}

	/**
	 * The invited notice says the email is on its way, not that it was sent.
	 */
	public function test_invited_notice_says_scheduled() {
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		$_GET['sesan_notice'] = 'invited';
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Subscriber added. A confirmation email will be sent shortly; they stay pending until they confirm.', $html );
		$this->assertStringNotContainsString( 'Confirmation email sent', $html );
	}

	/**
	 * Existing pending address without "Already consented" is reported, untouched, unmailed.
	 */
	public function test_add_existing_reports_exists() {
		Sesan_Subscribers::create( 'c@example.com', 'pending' );
		$this->assertSame( 'exists', Sesan_Admin_Subscribers::add( 'C@Example.com', false ) );
		$this->assertSame( 'pending', Sesan_Subscribers::find_by_email( 'c@example.com' )->status );
		$this->assertCount( 0, $GLOBALS['phpmailer']->mock_sent );
		$this->assertSame( array(), $this->events() );

		Sesan_Subscribers::create( 'e@example.com', 'active' );
		$this->assertSame( 'exists', Sesan_Admin_Subscribers::add( 'e@example.com', true ) );
	}

	/**
	 * Existing pending address with "Already consented" is activated.
	 */
	public function test_add_consented_activates_pending() {
		Sesan_Subscribers::create( 'p@example.com', 'pending' );
		$this->assertSame( 'added', Sesan_Admin_Subscribers::add( 'P@example.com', true ) );
		$sub = Sesan_Subscribers::find_by_email( 'p@example.com' );
		$this->assertSame( 'active', $sub->status );
		$this->assertNotEmpty( $sub->confirmed_at );
		$this->assertCount( 0, $GLOBALS['phpmailer']->mock_sent );
		$this->assertSame( array(), $this->events() );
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
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_delete_subscriber_' . ( $sub->id + 1 ) );
		try {
			Sesan_Admin_Subscribers::handle_delete();
			$this->fail( 'Expected die for another row\'s nonce.' );
		} catch ( WPDieException $e ) {
			$this->assertNotNull( Sesan_Subscribers::find( (int) $sub->id ) );
		}
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_delete_subscriber_' . $sub->id );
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
		$bob = Sesan_Subscribers::find_by_email( 'bob@example.com' );
		$this->assertStringContainsString( 'action=sesan_delete_subscriber', $html );
		$this->assertStringContainsString( '_wpnonce=' . wp_create_nonce( 'sesan_delete_subscriber_' . $bob->id ), $html );
	}

	/**
	 * Render the Subscribers page with the given GET args.
	 *
	 * @param array $get Query args.
	 * @return string
	 */
	private function render( array $get = array() ): string {
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		$_GET     = $get;
		$_REQUEST = $get;
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		return (string) ob_get_clean();
	}

	/**
	 * Run the edit handler as an admin, returning the redirect location.
	 *
	 * @param int   $id   Subscriber ID.
	 * @param array $post Posted fields.
	 * @return string
	 */
	private function edit( int $id, array $post ): string {
		$this->be_admin();
		$_POST                = array_merge( array( 'id' => (string) $id ), $post );
		$_REQUEST             = $_POST;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_edit_subscriber_' . $id );
		$seen                 = '';
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$seen ) {
				$seen = $location;
				return $location;
			},
			5
		);
		Sesan_Admin_Subscribers::handle_edit();
		return $seen;
	}

	public function test_list_rows_have_edit_action() {
		$sub  = Sesan_Subscribers::create( 'ed@example.com', 'active' );
		$html = $this->render();
		$url  = esc_url( Sesan_Admin_Subscribers::edit_url( (int) $sub->id ) );
		$this->assertStringContainsString( 'page=sesan-subscribers&#038;edit=' . $sub->id, $url );
		$this->assertStringContainsString( '<a class="row-title" href="' . $url . '">ed@example.com</a>', $html );
		$this->assertStringContainsString( '<a href="' . $url . '">Edit</a>', $html );
	}

	public function test_edit_screen_shows_fields_status_and_delete() {
		$sub  = Sesan_Subscribers::create( 'ed@example.com', 'pending', '<b>Ann</b>"', 'Lee' );
		$html = $this->render( array( 'edit' => (string) $sub->id ) );
		$this->assertStringContainsString( 'Edit subscriber', $html );
		$this->assertStringContainsString( 'name="email" required autocomplete="email" value="ed@example.com"', $html );
		$this->assertStringContainsString( 'name="first_name"', $html );
		$this->assertStringNotContainsString( '<b>Ann', $html );
		$this->assertStringContainsString( 'name="last_name" maxlength="100" autocomplete="family-name" value="Lee"', $html );
		$this->assertStringContainsString( 'value="sesan_edit_subscriber"', $html );
		$this->assertStringContainsString( 'name="_wpnonce" value="' . wp_create_nonce( 'sesan_edit_subscriber_' . $sub->id ) . '"', $html );
		$this->assertStringContainsString( 'Pending', $html );
		$this->assertStringContainsString( esc_url( Sesan_Admin_Subscribers::delete_url( (int) $sub->id ) ), $html );
		$this->assertStringNotContainsString( 'Add subscriber', $html, 'Edit screen replaces the list page.' );
	}

	public function test_edit_screen_shows_last_name_even_when_not_collected() {
		update_option( Sesan_Settings::OPTION, array( 'ask_last_name' => false ) );
		$sub  = Sesan_Subscribers::create( 'ed@example.com', 'active' );
		$html = $this->render( array( 'edit' => (string) $sub->id ) );
		$this->assertStringContainsString( 'autocomplete="family-name"', $html, 'Uses the edit form, not the Add form.' );
	}

	public function test_edit_screen_for_missing_subscriber() {
		$html = $this->render( array( 'edit' => '999999' ) );
		$this->assertStringContainsString( 'That subscriber no longer exists.', $html );
		$this->assertStringNotContainsString( 'value="sesan_edit_subscriber"', $html );
	}

	public function test_handle_edit_saves_directly_without_mail() {
		$sub    = Sesan_Subscribers::create( 'old@example.com', 'active', 'Ann', 'Lee' );
		$secret = $sub->secret;
		reset_phpmailer_instance();
		$seen = $this->edit(
			(int) $sub->id,
			array(
				'email'      => ' New@Example.com ',
				'first_name' => 'Annie',
				'last_name'  => '',
			)
		);
		$after = Sesan_Subscribers::find( (int) $sub->id );
		$this->assertSame( 'new@example.com', $after->email );
		$this->assertSame( 'Annie', $after->first_name );
		$this->assertSame( '', $after->last_name );
		$this->assertNotSame( $secret, $after->secret, 'Old links stop working after an address change.' );
		$this->assertStringContainsString( 'sesan_notice=updated', $seen );
		$this->assertStringNotContainsString( 'edit=', $seen );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertSame( array(), $this->events() );
	}

	public function test_handle_edit_same_email_keeps_secret() {
		$sub  = Sesan_Subscribers::create( 'same@example.com', 'active' );
		$this->edit(
			(int) $sub->id,
			array(
				'email'      => 'same@example.com',
				'first_name' => 'Bo',
				'last_name'  => 'Ng',
			)
		);
		$after = Sesan_Subscribers::find( (int) $sub->id );
		$this->assertSame( $sub->secret, $after->secret );
		$this->assertSame( 'Bo', $after->first_name );
	}

	public function test_handle_edit_rejects_invalid_or_taken_email_and_changes_nothing() {
		Sesan_Subscribers::create( 'taken@example.com', 'active' );
		$sub = Sesan_Subscribers::create( 'me@example.com', 'active', 'Ann' );
		foreach ( array(
			'not-an-email'      => 'invalid',
			'Taken@example.com' => 'exists',
		) as $email => $notice ) {
			$seen  = $this->edit(
				(int) $sub->id,
				array(
					'email'      => $email,
					'first_name' => 'Changed',
					'last_name'  => '',
				)
			);
			$after = Sesan_Subscribers::find( (int) $sub->id );
			$this->assertSame( 'me@example.com', $after->email );
			$this->assertSame( 'Ann', $after->first_name );
			$this->assertStringContainsString( 'sesan_notice=' . $notice, $seen );
			$this->assertStringContainsString( 'edit=' . $sub->id, $seen );
		}
	}

	public function test_handle_edit_nonce_and_capability() {
		$sub                  = Sesan_Subscribers::create( 'n@example.com', 'active' );
		$_POST                = array(
			'id'    => (string) $sub->id,
			'email' => 'x@example.com',
		);
		$_REQUEST             = $_POST;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_edit_subscriber_' . $sub->id );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			Sesan_Admin_Subscribers::handle_edit();
			$this->fail( 'Expected die for non-admin.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'n@example.com', Sesan_Subscribers::find( (int) $sub->id )->email );
		}
		$this->be_admin();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_edit_subscriber_' . ( $sub->id + 1 ) );
		try {
			Sesan_Admin_Subscribers::handle_edit();
			$this->fail( 'Expected die for another row\'s nonce.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'n@example.com', Sesan_Subscribers::find( (int) $sub->id )->email );
		}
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

	/**
	 * Names given on add are stored.
	 */
	public function test_admin_add_with_names() {
		$this->assertSame( 'added', Sesan_Admin_Subscribers::add( 'n@example.com', true, 'Ann', 'Lee' ) );
		$sub = Sesan_Subscribers::find_by_email( 'n@example.com' );
		$this->assertSame( 'Ann', $sub->first_name );
		$this->assertSame( 'Lee', $sub->last_name );
	}

	/**
	 * Existing rows only get empty names filled.
	 */
	public function test_admin_add_existing_fills_empty_names_only() {
		Sesan_Subscribers::create( 'e@example.com', 'active', 'Keep', '' );
		$this->assertSame( 'names_updated', Sesan_Admin_Subscribers::add( 'e@example.com', false, 'Other', 'Fill' ) );
		$sub = Sesan_Subscribers::find_by_email( 'e@example.com' );
		$this->assertSame( 'Keep', $sub->first_name );
		$this->assertSame( 'Fill', $sub->last_name );

		Sesan_Subscribers::create( 'p@example.com', 'pending' );
		$this->assertSame( 'added', Sesan_Admin_Subscribers::add( 'p@example.com', true, 'Pat', '' ) );
		$sub = Sesan_Subscribers::find_by_email( 'p@example.com' );
		$this->assertSame( 'active', $sub->status );
		$this->assertSame( 'Pat', $sub->first_name );
	}

	/**
	 * Name column escapes, shows a dash when empty, and search covers names.
	 */
	public function test_list_table_name_column_escaped() {
		Sesan_Subscribers::create( 'x@example.com', 'active', '<script>a</script>', 'Zed' );
		Sesan_Subscribers::create( 'y@example.com', 'active' );
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		$_REQUEST['s'] = '';
		$table         = Sesan_Admin_Subscribers::list_table();
		$table->prepare_items();
		ob_start();
		$table->display();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script>a', $html );
		$this->assertStringContainsString( 'Zed', $html );
		$this->assertStringContainsString( '&mdash;', $html );

		$_REQUEST['s'] = 'Zed';
		$table         = Sesan_Admin_Subscribers::list_table();
		$table->prepare_items();
		$this->assertCount( 1, $table->items );
		unset( $_REQUEST['s'] );
	}

	/**
	 * Run a callable and capture the redirect location.
	 *
	 * @param callable $fn Callback.
	 * @return string Location.
	 */
	private function redirect_of( callable $fn ): string {
		$loc = '';
		$cap = static function ( $l ) use ( &$loc ) {
			$loc = $l;
			return $l;
		};
		add_filter( 'wp_redirect', $cap, 5 );
		$fn();
		remove_filter( 'wp_redirect', $cap, 5 );
		return $loc;
	}

	/**
	 * Fake an uploaded file.
	 *
	 * @param string $contents Body.
	 * @param int    $error    Upload error.
	 */
	private function fake_upload( string $contents, int $error = UPLOAD_ERR_OK ) {
		$tmp = wp_tempnam( 'sesan-csv' );
		file_put_contents( $tmp, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$_FILES['csv'] = array(
			'name'     => 'subs.csv',
			'type'     => 'text/csv',
			'tmp_name' => $tmp,
			'error'    => $error,
			'size'     => strlen( $contents ),
		);
		add_filter( 'sesan_import_is_uploaded_file', '__return_true' );
	}

	/**
	 * Import row outcomes.
	 */
	public function test_import_rows_counts_and_states() {
		Sesan_Subscribers::create( 'pend@example.com', 'pending' );
		Sesan_Subscribers::create( 'named@example.com', 'active', 'Keep', 'Me' );
		$rows = array(
			array(
				'email'      => 'New@Example.com',
				'first_name' => '  Ann  ',
				'last_name'  => 'Lee',
			),
			array(
				'email'      => 'pend@example.com',
				'first_name' => 'Pat',
				'last_name'  => '',
			),
			array(
				'email'      => 'named@example.com',
				'first_name' => 'Other',
				'last_name'  => 'Name',
			),
			array(
				'email'      => 'bad',
				'first_name' => '',
				'last_name'  => '',
			),
			array(
				'email'      => 'new@example.com',
				'first_name' => 'Dup',
				'last_name'  => '',
			),
		);
		$this->assertSame(
			array(
				'added'    => 1,
				'updated'  => 1,
				'existing' => 1,
				'invalid'  => 1,
				'skipped'  => 0,
			),
			Sesan_Admin_Subscribers::import_rows( $rows )
		);
		$new = Sesan_Subscribers::find_by_email( 'new@example.com' );
		$this->assertSame( 'active', $new->status );
		$this->assertNotEmpty( $new->confirmed_at );
		$this->assertSame( 'Ann', $new->first_name );
		$pend = Sesan_Subscribers::find_by_email( 'pend@example.com' );
		$this->assertSame( 'pending', $pend->status );
		$this->assertSame( 'Pat', $pend->first_name );
		$named = Sesan_Subscribers::find_by_email( 'named@example.com' );
		$this->assertSame( 'Keep', $named->first_name );
		$this->assertSame( 'Me', $named->last_name );
		$this->assertSame( array(), $this->events() );
		$this->assertCount( 0, $GLOBALS['phpmailer']->mock_sent );
	}

	/**
	 * Only rows marked active, subscribed or confirmed (or with no status) import.
	 */
	public function test_import_rows_skips_rows_not_active_in_file() {
		$csv = "email,status\n";
		foreach ( array( 'active', 'subscribed', 'confirmed', 'c', '', 'pending', 'unsubscribed', 'bounced', 'unconfirmed', 's', 'u', 'b' ) as $i => $status ) {
			$csv .= 'r' . $i . '@example.com,' . strtoupper( $status ) . "\n";
		}
		$parsed = Sesan_Csv::parse( $csv );
		$this->assertSame(
			array(
				'added'    => 5,
				'updated'  => 0,
				'existing' => 0,
				'invalid'  => 0,
				'skipped'  => 7,
			),
			Sesan_Admin_Subscribers::import_rows( $parsed['rows'] )
		);
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'active', Sesan_Subscribers::find_by_email( 'r' . $i . '@example.com' )->status );
		}
		for ( $i = 5; $i < 12; $i++ ) {
			$this->assertNull( Sesan_Subscribers::find_by_email( 'r' . $i . '@example.com' ) );
		}
	}

	/**
	 * An opt-out anywhere in the file wins over an active row for the same address, in either order.
	 */
	public function test_import_conflicting_duplicate_rows_opt_out_wins() {
		Sesan_Subscribers::create( 'known@example.com', 'active' );
		$csv    = "email,first_name,status\n"
			. "first@example.com,A,unsubscribed\n"
			. "FIRST@example.com,A,active\n"
			. "second@example.com,B,active\n"
			. "second@example.com,B,bounced\n"
			. "known@example.com,K,active\n"
			. "known@example.com,K,unsubscribed\n"
			. "ok@example.com,C,active\n"
			. "ok@example.com,C,active\n";
		$parsed = Sesan_Csv::parse( $csv );
		$this->assertSame(
			array(
				'added'    => 1,
				'updated'  => 0,
				'existing' => 0,
				'invalid'  => 0,
				'skipped'  => 3,
			),
			Sesan_Admin_Subscribers::import_rows( $parsed['rows'] )
		);
		$this->assertNull( Sesan_Subscribers::find_by_email( 'first@example.com' ) );
		$this->assertNull( Sesan_Subscribers::find_by_email( 'second@example.com' ) );
		$this->assertSame( '', Sesan_Subscribers::find_by_email( 'known@example.com' )->first_name, 'Existing subscriber untouched.' );
		$this->assertSame( 'active', Sesan_Subscribers::find_by_email( 'ok@example.com' )->status );
	}

	/**
	 * Re-importing our own export skips pending rows.
	 */
	public function test_import_own_export_skips_pending() {
		Sesan_Subscribers::create( 'act@example.com', 'active', 'Ann', 'Lee' );
		Sesan_Subscribers::create( 'pen@example.com', 'pending' );
		$csv = Sesan_Csv::build(
			array(
				Sesan_Subscribers::find_by_email( 'act@example.com' ),
				Sesan_Subscribers::find_by_email( 'pen@example.com' ),
			)
		);
		Sesan_Subscribers::delete( (int) Sesan_Subscribers::find_by_email( 'pen@example.com' )->id );
		$parsed = Sesan_Csv::parse( $csv );
		$this->assertSame(
			array(
				'added'    => 0,
				'updated'  => 0,
				'existing' => 1,
				'invalid'  => 0,
				'skipped'  => 1,
			),
			Sesan_Admin_Subscribers::import_rows( $parsed['rows'] )
		);
		$this->assertNull( Sesan_Subscribers::find_by_email( 'pen@example.com' ) );
	}

	/**
	 * A skipped row never touches an existing subscriber.
	 */
	public function test_import_skipped_row_does_not_modify_existing() {
		Sesan_Subscribers::create( 'ex@example.com', 'pending' );
		$result = Sesan_Admin_Subscribers::import_rows(
			array(
				array(
					'email'      => 'ex@example.com',
					'first_name' => 'Pat',
					'last_name'  => 'Lee',
					'status'     => 'unsubscribed',
				),
			)
		);
		$this->assertSame( 1, $result['skipped'] );
		$sub = Sesan_Subscribers::find_by_email( 'ex@example.com' );
		$this->assertSame( 'pending', $sub->status );
		$this->assertSame( '', $sub->first_name );
		$this->assertSame( '', $sub->last_name );
	}

	/**
	 * A pending subscriber needing no change counts as existing and stays pending.
	 */
	public function test_import_unchanged_pending_counts_existing_and_stays_pending() {
		Sesan_Subscribers::create( 'pn@example.com', 'pending', 'Pat', 'Lee' );
		$result = Sesan_Admin_Subscribers::import_rows(
			array(
				array(
					'email'      => 'pn@example.com',
					'first_name' => 'Pat',
					'last_name'  => 'Lee',
					'status'     => 'active',
				),
			)
		);
		$this->assertSame( 1, $result['existing'] );
		$sub = Sesan_Subscribers::find_by_email( 'pn@example.com' );
		$this->assertSame( 'pending', $sub->status );
		$this->assertNull( $sub->confirmed_at );
	}

	/**
	 * Filling names on an existing subscriber has its own notice.
	 */
	public function test_add_existing_with_names_filled_notice() {
		Sesan_Subscribers::create( 'nu@example.com', 'active' );
		$this->assertSame( 'names_updated', Sesan_Admin_Subscribers::add( 'nu@example.com', false, 'Ann', '' ) );
		$this->assertSame( 'exists', Sesan_Admin_Subscribers::add( 'nu@example.com', false, 'Other', '' ) );
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		$_GET['sesan_notice'] = 'names_updated';
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'That address is already subscribed. Missing name details were added.', $html );
	}

	/**
	 * Import handler: nonce, capability, success.
	 */
	public function test_import_handler_requires_nonce_and_cap() {
		$this->fake_upload( "email,first_name\na@example.com,Ann\n" );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_import' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			Sesan_Admin_Subscribers::handle_import();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( Sesan_Subscribers::find_by_email( 'a@example.com' ) );
		}
		$this->be_admin();
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			Sesan_Admin_Subscribers::handle_import();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( Sesan_Subscribers::find_by_email( 'a@example.com' ) );
		}
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_import' );
		$loc                  = $this->redirect_of( array( Sesan_Admin_Subscribers::class, 'handle_import' ) );
		$this->assertStringContainsString( 'sesan_notice=imported', $loc );
		$this->assertStringContainsString( 'added=1', $loc );
		$this->assertStringContainsString( 'skipped=0', $loc );
		$this->assertSame( 'Ann', Sesan_Subscribers::find_by_email( 'a@example.com' )->first_name );
	}

	/**
	 * Import handler rejects bad uploads.
	 */
	public function test_import_handler_rejects_too_large() {
		$this->be_admin();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_import' );

		$this->fake_upload( "email\na@example.com\n" . str_repeat( 'x', 2 * MB_IN_BYTES ) );
		$loc = $this->redirect_of( array( Sesan_Admin_Subscribers::class, 'handle_import' ) );
		$this->assertStringContainsString( 'sesan_notice=import_too_large', $loc );
		$this->assertNull( Sesan_Subscribers::find_by_email( 'a@example.com' ) );

		$this->fake_upload( "email\na@example.com\n", UPLOAD_ERR_NO_FILE );
		$loc = $this->redirect_of( array( Sesan_Admin_Subscribers::class, 'handle_import' ) );
		$this->assertStringContainsString( 'sesan_notice=import_no_file', $loc );

		$this->fake_upload( "email\na@example.com\n" );
		remove_filter( 'sesan_import_is_uploaded_file', '__return_true' );
		$loc = $this->redirect_of( array( Sesan_Admin_Subscribers::class, 'handle_import' ) );
		$this->assertStringContainsString( 'sesan_notice=import_no_file', $loc );

		$this->fake_upload( "name\nAnn\n" );
		$loc = $this->redirect_of( array( Sesan_Admin_Subscribers::class, 'handle_import' ) );
		$this->assertStringContainsString( 'sesan_notice=import_no_email_column', $loc );

		unset( $_FILES['csv'] );
		$loc = $this->redirect_of( array( Sesan_Admin_Subscribers::class, 'handle_import' ) );
		$this->assertStringContainsString( 'sesan_notice=import_no_file', $loc );
		remove_filter( 'sesan_import_is_uploaded_file', '__return_true' );
	}

	/**
	 * Export output.
	 */
	public function test_export_handler_outputs_csv_with_defused_cells() {
		$this->be_admin();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_export' );
		Sesan_Subscribers::create( 'a@example.com', 'active', '=cmd', 'Lee' );
		Sesan_Subscribers::create( 'b@example.com', 'pending' );
		ob_start();
		Sesan_Admin_Subscribers::handle_export();
		$out = (string) ob_get_clean();
		$this->assertStringStartsWith( "\xEF\xBB\xBFemail,first_name,last_name,status,subscribed,confirmed\n", $out );
		$this->assertStringContainsString( "a@example.com,'=cmd,Lee,active,", $out );
		$this->assertStringContainsString( 'b@example.com,,,pending,', $out );
		$this->assertLessThan( strpos( $out, 'b@example.com' ), strpos( $out, 'a@example.com' ) );
	}

	/**
	 * Export needs capability and nonce.
	 */
	public function test_export_requires_cap() {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_export' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			Sesan_Admin_Subscribers::handle_export();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertTrue( true );
		}
		$this->be_admin();
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			Sesan_Admin_Subscribers::handle_export();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertTrue( true );
		}
	}

	/**
	 * Page shows import form, export link and the result notice.
	 */
	public function test_import_section_and_export_link_render() {
		$this->be_admin();
		set_current_screen( 'toplevel_page_sesan-subscribers' );
		$_GET['sesan_notice'] = 'imported';
		$_GET['added']        = '3';
		$_GET['updated']      = '2';
		$_GET['existing']     = '1';
		$_GET['invalid']      = '4';
		$_GET['skipped']      = '5';
		ob_start();
		Sesan_Admin_Subscribers::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'multipart/form-data', $html );
		$this->assertStringContainsString( 'value="sesan_import"', $html );
		$this->assertStringContainsString( 'name="csv"', $html );
		$this->assertStringContainsString( 'accept=".csv,text/csv"', $html );
		$this->assertStringContainsString( 'If the file has a status column, only rows marked active, subscribed or confirmed are imported; unsubscribed, bounced and unconfirmed people are skipped.', $html );
		$this->assertStringContainsString( 'Save the file as UTF-8 if you can.', $html );
		$this->assertStringContainsString( 'action=sesan_export', $html );
		$this->assertStringContainsString( '_wpnonce=' . wp_create_nonce( 'sesan_export' ), $html );
		$this->assertStringContainsString( 'Imported: 3 added, 2 updated, 1 already subscribed, 4 invalid, 5 skipped (not active in the file).', $html );
		$this->assertStringContainsString( 'Imported subscribers are active immediately and receive no confirmation email.', $html );
	}
}

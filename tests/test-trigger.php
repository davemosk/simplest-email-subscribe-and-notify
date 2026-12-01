<?php
/**
 * Publish trigger tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Trigger.
 */
class Sesan_Test_Trigger extends WP_UnitTestCase {

	/**
	 * Reset state and add one active subscriber.
	 */
	public function set_up() {
		parent::set_up();
		// WP_UnitTestCase unregisters all meta keys after every test.
		Sesan_Trigger::register_meta();
		delete_option( Sesan_Settings::OPTION );
		Sesan_Subscribers::create( 'trigger-' . wp_generate_password( 6, false ) . '@example.com', 'active' );
	}

	/**
	 * Queue rows for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	private function total( int $post_id ): int {
		return Sesan_Queue::status_for_post( $post_id )['total'];
	}

	/**
	 * Publishing enqueues exactly once.
	 */
	public function test_publish_enqueues_once() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'A',
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 1, $this->total( $id ) );
		$this->assertSame( '1', get_post_meta( $id, '_sesan_notified', true ) );
	}

	/**
	 * Updating a published post does not enqueue again.
	 */
	public function test_update_published_post_no_new_enqueue() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'A',
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'B',
			)
		);
		$this->assertSame( 1, $this->total( $id ) );
	}

	/**
	 * Unpublishing and republishing does not send again.
	 */
	public function test_republish_after_draft_no_second_send() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'A',
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 1, $this->total( $id ) );
	}

	/**
	 * Scheduled post enqueues when it goes live.
	 */
	public function test_future_to_publish_enqueues() {
		$id = wp_insert_post(
			array(
				'post_title'    => 'F',
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( 0, $this->total( $id ) );
		wp_publish_post( $id );
		$this->assertSame( 1, $this->total( $id ) );
	}

	/**
	 * A skip flag supplied in the same insert is respected.
	 */
	public function test_skip_meta_in_same_insert_respected() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'S',
				'post_status' => 'publish',
				'meta_input'  => array( '_sesan_skip' => '1' ),
			)
		);
		$this->assertSame( 0, $this->total( $id ) );
	}

	/**
	 * A skip flag sent through the REST API is respected.
	 */
	public function test_skip_via_rest_respected() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_body_params(
			array(
				'title'  => 'R',
				'status' => 'publish',
				'meta'   => array( '_sesan_skip' => true ),
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 0, $this->total( (int) $response->get_data()['id'] ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_body_params(
			array(
				'title'  => 'R2',
				'status' => 'publish',
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 1, $this->total( (int) $response->get_data()['id'] ) );
	}

	/**
	 * The skip flag's auth check is per post, not just "can edit some posts".
	 */
	public function test_skip_meta_auth_is_per_post() {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$own    = self::factory()->post->create( array( 'post_author' => $author ) );
		$other  = self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );
		$auth   = get_registered_meta_keys( 'post', 'post' )['_sesan_skip']['auth_callback'];
		wp_set_current_user( $author );
		$this->assertTrue( (bool) $auth( false, '_sesan_skip', $own, $author, 'edit_post_meta', array() ) );
		$this->assertFalse( (bool) $auth( false, '_sesan_skip', $other, $author, 'edit_post_meta', array() ) );
		$this->assertTrue( user_can( $author, 'edit_post_meta', $own, '_sesan_skip' ) );
	}

	/**
	 * Password-protected posts are skipped.
	 */
	public function test_password_post_skipped() {
		$id = wp_insert_post(
			array(
				'post_title'    => 'P',
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$this->assertSame( 0, $this->total( $id ) );
	}

	/**
	 * Pages and custom post types are skipped.
	 */
	public function test_page_and_cpt_skipped() {
		register_post_type( 'sesan_cpt', array( 'public' => true ) );
		$page = wp_insert_post(
			array(
				'post_title'  => 'Pg',
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$cpt  = wp_insert_post(
			array(
				'post_title'  => 'C',
				'post_type'   => 'sesan_cpt',
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 0, $this->total( $page ) );
		$this->assertSame( 0, $this->total( $cpt ) );
		unregister_post_type( 'sesan_cpt' );
	}

	/**
	 * Posts dated before activation are skipped.
	 */
	public function test_post_dated_before_activation_skipped() {
		$old = gmdate( 'Y-m-d H:i:s', (int) get_option( 'sesan_activated_at' ) - DAY_IN_SECONDS );
		$id  = wp_insert_post(
			array(
				'post_title'    => 'Old',
				'post_status'   => 'publish',
				'post_date'     => $old,
				'post_date_gmt' => $old,
			)
		);
		$this->assertSame( 0, $this->total( $id ) );
	}

	/**
	 * A draft with a zero GMT date published now is still notified.
	 */
	public function test_draft_with_zero_gmt_date_published_now_enqueues() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Z',
				'post_status' => 'draft',
			)
		);
		$this->assertSame( '0000-00-00 00:00:00', get_post( $id )->post_date_gmt );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 1, $this->total( $id ) );
	}

	/**
	 * Imports are skipped.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_importing_skipped() {
		define( 'WP_IMPORTING', true );
		$id = wp_insert_post(
			array(
				'post_title'  => 'I',
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 0, $this->total( $id ) );
	}

	/**
	 * Retry needs the edit_post capability.
	 */
	public function test_retry_requires_capability() {
		add_filter( 'sesan_exit_after_redirect', '__return_false' );
		add_filter( 'wp_redirect', '__return_false' );
		$id = wp_insert_post(
			array(
				'post_title'  => 'Rt',
				'post_status' => 'publish',
			)
		);
		global $wpdb;
		$table = Sesan_Install::queue_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed' WHERE post_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, Sesan_Queue::status_for_post( $id )['failed'] );

		$_REQUEST['post_id'] = $id;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_retry_' . $id );
		try {
			Sesan_Trigger::handle_retry();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 1, Sesan_Queue::status_for_post( $id )['failed'] );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sesan_retry_' . $id );
		Sesan_Trigger::handle_retry();
		$this->assertSame( 0, Sesan_Queue::status_for_post( $id )['failed'] );
	}

	/**
	 * The meta box shows status once notified.
	 */
	public function test_meta_box_status_line() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'M',
				'post_status' => 'publish',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Sesan_Trigger::render_meta_box( get_post( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Sent 0 of 1, 0 failed', $html );
	}

	/**
	 * The retry control is a nonce link, never a nested form.
	 */
	public function test_meta_box_retry_is_nonce_link_not_form() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'L',
				'post_status' => 'publish',
			)
		);
		global $wpdb;
		$table = Sesan_Install::queue_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed' WHERE post_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Sesan_Trigger::render_meta_box( get_post( $id ) );
		$html = ob_get_clean();

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertSame( 1, preg_match( '/<a class="button" href="([^"]+)"[^>]*>Retry failed<\/a>/', $html, $m ) );
		$url = html_entity_decode( $m[1] );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( 'sesan_retry', $q['action'] );
		$this->assertSame( (string) $id, $q['post_id'] );
		$this->assertNotFalse( wp_verify_nonce( $q['_wpnonce'], 'sesan_retry_' . $id ) );
	}
}

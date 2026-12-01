<?php
/**
 * Queue tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Queue.
 */
class Sesan_Test_Queue extends WP_UnitTestCase {

	/**
	 * Post under test (created before subscribers).
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Reset state.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Sesan_Settings::OPTION );
		delete_transient( 'sesan_queue_lock' );
		reset_phpmailer_instance();
		add_filter(
			'wp_mail_from',
			static function () {
				return 'site@example.com';
			}
		);
		$this->post_id = self::factory()->post->create( array( 'post_title' => 'Hello' ) );
	}

	/**
	 * Create an active subscriber.
	 *
	 * @return object
	 */
	private function sub(): object {
		static $n = 0;
		return Sesan_Subscribers::create( 'q' . ( ++$n ) . '@example.com', 'active' );
	}

	/**
	 * Mails sent so far.
	 *
	 * @return int
	 */
	private function sent_count(): int {
		return count( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Run a batch with wp_mail forced to fail.
	 *
	 * @return int
	 */
	private function failing_batch(): int {
		$filter = static function () {
			do_action( 'wp_mail_failed', new WP_Error( 'x', 'boom' ) );
			return false;
		};
		add_filter( 'pre_wp_mail', $filter );
		$n = Sesan_Queue::process_batch();
		remove_filter( 'pre_wp_mail', $filter );
		return $n;
	}

	/**
	 * Count rows with a status.
	 *
	 * @param string $status Status.
	 * @return int
	 */
	private function count_status( string $status ): int {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) ); // phpcs:ignore WordPress.DB
	}

	public function test_enqueue_one_row_per_active_subscriber_only() {
		$this->sub();
		$this->sub();
		Sesan_Subscribers::create( 'pending@example.com', 'pending' );
		$this->assertSame( 2, Sesan_Queue::enqueue_post( $this->post_id ) );
	}

	public function test_enqueue_idempotent() {
		$this->sub();
		$this->assertSame( 1, Sesan_Queue::enqueue_post( $this->post_id ) );
		$this->assertSame( 0, Sesan_Queue::enqueue_post( $this->post_id ) );
		$this->assertSame( 1, Sesan_Queue::status_for_post( $this->post_id )['total'] );
	}

	public function test_batch_respects_limit() {
		$this->sub();
		$this->sub();
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		$this->assertSame( 2, Sesan_Queue::process_batch( 2 ) );
		$this->assertSame( 2, $this->sent_count() );
		$this->assertSame( 2, $this->count_status( 'sent' ) );
		$this->assertSame( 1, $this->count_status( 'pending' ) );
	}

	public function test_batch_defaults_to_batch_size_setting() {
		$this->sub();
		$this->sub();
		update_option( Sesan_Settings::OPTION, array( 'batch_size' => 1 ) );
		Sesan_Queue::enqueue_post( $this->post_id );
		$this->assertSame( 1, Sesan_Queue::process_batch() );
	}

	public function test_failure_retried_then_failed() {
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		$this->failing_batch();
		$this->assertSame( 1, $this->count_status( 'pending' ) );
		$this->failing_batch();
		$this->assertSame( 1, $this->count_status( 'pending' ) );
		$this->failing_batch();
		$this->assertSame( 1, $this->count_status( 'failed' ) );
		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Sesan_Install::queue_table() ); // phpcs:ignore WordPress.DB
		$this->assertSame( 3, (int) $row->attempts );
		$this->assertNotEmpty( $row->last_error );
		$this->assertSame( 0, $this->failing_batch() );
	}

	public function test_sent_rows_never_resent() {
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		$this->assertSame( 1, Sesan_Queue::process_batch() );
		$this->assertSame( 0, Sesan_Queue::process_batch() );
		Sesan_Queue::enqueue_post( $this->post_id );
		$this->assertSame( 0, Sesan_Queue::process_batch() );
		$this->assertSame( 1, $this->sent_count() );
	}

	public function test_lock_prevents_overlap() {
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		set_transient( 'sesan_queue_lock', 1, 300 );
		$this->assertSame( 0, Sesan_Queue::process_batch() );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * Insert a raw queue row.
	 *
	 * @param int    $post_id Post.
	 * @param int    $sub_id  Subscriber.
	 * @param string $status  Status.
	 * @param string $claimed Claimed-at GMT or empty.
	 * @param int    $attempts Attempts.
	 * @return int Row id.
	 */
	private function raw_row( int $post_id, int $sub_id, string $status, string $claimed = '', int $attempts = 0 ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Sesan_Install::queue_table(),
			array(
				'post_id'       => $post_id,
				'subscriber_id' => $sub_id,
				'status'        => $status,
				'attempts'      => $attempts,
				'created_at'    => current_time( 'mysql', true ),
				'claimed_at'    => '' === $claimed ? null : $claimed,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch a queue row.
	 *
	 * @param int $id Row id.
	 * @return object
	 */
	private function row( int $id ): object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Sesan_Install::queue_table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB
	}

	public function test_expired_lock_and_crash_recovery() {
		$old  = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$s1   = $this->sub();
		$s2   = $this->sub();
		$s3   = $this->sub();
		$sent = $this->raw_row( $this->post_id, (int) $s1->id, 'sent' );
		$pend = $this->raw_row( $this->post_id, (int) $s2->id, 'pending' );
		$stuck = $this->raw_row( $this->post_id, (int) $s3->id, 'sending', $old, 1 );
		set_transient( 'sesan_queue_lock', 1, 300 );
		update_option( '_transient_timeout_sesan_queue_lock', time() - 10 );
		wp_cache_delete( '_transient_timeout_sesan_queue_lock', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertSame( 2, Sesan_Queue::process_batch() );
		$this->assertSame( 2, $this->sent_count() );
		$this->assertSame( 'sent', $this->row( $sent )->status );
		$this->assertSame( 'sent', $this->row( $pend )->status );
		$this->assertSame( 'sent', $this->row( $stuck )->status );
	}

	public function test_stale_sending_sweep_fails_when_attempts_exhausted() {
		$old = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$s1  = $this->sub();
		$id  = $this->raw_row( $this->post_id, (int) $s1->id, 'sending', $old, 3 );
		Sesan_Queue::process_batch();
		$row = $this->row( $id );
		$this->assertSame( 'failed', $row->status );
		$this->assertSame( 'Interrupted', $row->last_error );
		$this->assertSame( 0, $this->sent_count() );
	}

	public function test_fresh_sending_row_not_sent() {
		$s1 = $this->sub();
		$id = $this->raw_row( $this->post_id, (int) $s1->id, 'sending', current_time( 'mysql', true ), 1 );
		$this->assertSame( 0, Sesan_Queue::process_batch() );
		$this->assertSame( 0, $this->sent_count() );
		$this->assertSame( 'sending', $this->row( $id )->status );
		$this->assertSame( 1, Sesan_Queue::status_for_post( $this->post_id )['pending'] );
	}

	public function test_claim_is_conditional() {
		$s1 = $this->sub();
		$id = $this->raw_row( $this->post_id, (int) $s1->id, 'pending' );
		$this->assertTrue( Sesan_Queue::claim( $id ) );
		$this->assertFalse( Sesan_Queue::claim( $id ) );
		$row = $this->row( $id );
		$this->assertSame( 'sending', $row->status );
		$this->assertSame( 1, (int) $row->attempts );
		$this->assertNotNull( $row->claimed_at );
	}

	public function test_exception_counts_as_failed_attempt_and_continues() {
		$other = self::factory()->post->create( array( 'post_title' => 'Boom' ) );
		$this->sub();
		Sesan_Queue::enqueue_post( $other );
		Sesan_Queue::enqueue_post( $this->post_id );
		$thrower = static function ( $title, $id ) use ( $other ) {
			if ( (int) $id === $other ) {
				throw new RuntimeException( 'render exploded' );
			}
			return $title;
		};
		add_filter( 'the_title', $thrower, 10, 2 );
		$this->assertSame( 2, Sesan_Queue::process_batch() );
		remove_filter( 'the_title', $thrower, 10 );
		$this->assertSame( 1, $this->sent_count() );
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Sesan_Install::queue_table() . ' WHERE post_id = %d', $other ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( 1, (int) $row->attempts );
		$this->assertSame( 'render exploded', $row->last_error );
	}

	public function test_unpublished_post_cancels_remaining() {
		$this->sub();
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		wp_trash_post( $this->post_id );
		Sesan_Queue::process_batch();
		$this->assertSame( 0, $this->sent_count() );
		$this->assertSame( 0, Sesan_Queue::status_for_post( $this->post_id )['total'] );
	}

	public function test_password_added_after_queueing_cancels_remaining() {
		$this->sub();
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		wp_update_post(
			array(
				'ID'            => $this->post_id,
				'post_password' => 'secret',
			)
		);
		Sesan_Queue::process_batch();
		$this->assertSame( 0, $this->sent_count() );
		$this->assertSame( 0, Sesan_Queue::status_for_post( $this->post_id )['total'] );
	}

	public function test_unsubscribed_mid_send_row_dropped() {
		$a = $this->sub();
		$b = $this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		global $wpdb;
		$wpdb->update( Sesan_Install::subscribers_table(), array( 'status' => 'pending' ), array( 'id' => $a->id ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 2, Sesan_Queue::process_batch() );
		$this->assertSame( 1, $this->sent_count() );
		$this->assertSame( 1, Sesan_Queue::status_for_post( $this->post_id )['total'] );
		$this->assertSame( 1, $this->count_status( 'sent' ) );
		$this->assertNotNull( Sesan_Subscribers::find( (int) $b->id ) );
	}

	public function test_drop_for_subscriber_on_delete_keeps_sent() {
		$a = $this->sub();
		$b = $this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		Sesan_Queue::process_batch( 1 );
		Sesan_Subscribers::delete( (int) $a->id );
		Sesan_Subscribers::delete( (int) $b->id );
		$status = Sesan_Queue::status_for_post( $this->post_id );
		$this->assertSame( 1, $status['total'] );
		$this->assertSame( 1, $status['sent'] );
	}

	public function test_status_and_retry_failed() {
		$this->sub();
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		Sesan_Queue::process_batch( 1 );
		$this->failing_batch();
		$this->failing_batch();
		$this->failing_batch();
		$this->assertSame(
			array(
				'total'   => 2,
				'sent'    => 1,
				'failed'  => 1,
				'pending' => 0,
			),
			Sesan_Queue::status_for_post( $this->post_id )
		);
		$this->assertSame( 1, Sesan_Queue::retry_failed( $this->post_id ) );
		$this->assertSame( 1, Sesan_Queue::status_for_post( $this->post_id )['pending'] );
		$this->assertSame( 1, Sesan_Queue::process_batch() );
		$this->assertSame( 2, Sesan_Queue::status_for_post( $this->post_id )['sent'] );
	}
}

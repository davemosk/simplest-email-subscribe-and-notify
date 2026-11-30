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

	public function test_stale_lock_expires() {
		$this->sub();
		Sesan_Queue::enqueue_post( $this->post_id );
		set_transient( 'sesan_queue_lock', 1, 300 );
		delete_transient( 'sesan_queue_lock' );
		$this->assertSame( 1, Sesan_Queue::process_batch() );
		$this->assertFalse( get_transient( 'sesan_queue_lock' ) );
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

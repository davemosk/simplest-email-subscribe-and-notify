<?php
/**
 * Send queue and cron batch processing.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queues notification emails and delivers them in batches.
 */
class Sesan_Queue {

	const MAX_ATTEMPTS = 3;
	const LOCK         = 'sesan_queue_lock';
	const LOCK_TTL     = 300;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'sesan_process_queue', array( __CLASS__, 'process_batch' ) );
		add_action( 'sesan_subscriber_deleted', array( __CLASS__, 'drop_for_subscriber' ) );
	}

	/**
	 * Queue a post for every active subscriber (idempotent).
	 *
	 * @param int $post_id Post ID.
	 * @return int Rows inserted.
	 */
	public static function enqueue_post( int $post_id ): int {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		$now   = current_time( 'mysql', true );
		$count = 0;
		foreach ( Sesan_Subscribers::active_ids() as $sub_id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$count += (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (post_id, subscriber_id, status, attempts, created_at) VALUES (%d, %d, 'pending', 0, %s)", $post_id, $sub_id, $now ) );
		}
		return $count;
	}

	/**
	 * Send up to $limit pending rows.
	 *
	 * @param int|null $limit Max rows; defaults to the batch size setting.
	 * @return int Rows attempted.
	 */
	public static function process_batch( ?int $limit = null ): int {
		global $wpdb;
		if ( get_transient( self::LOCK ) ) {
			return 0;
		}
		set_transient( self::LOCK, 1, self::LOCK_TTL );
		$attempted = 0;
		try {
			$limit = $limit ?? (int) Sesan_Settings::get( 'batch_size' );
			$table = Sesan_Install::queue_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' ORDER BY id LIMIT %d", max( 0, $limit ) ) );
			foreach ( $rows as $row ) {
				++$attempted;
				self::process_row( $row );
			}
		} finally {
			delete_transient( self::LOCK );
		}
		return $attempted;
	}

	/**
	 * Handle one queue row.
	 *
	 * @param object $row Queue row.
	 * @return void
	 */
	private static function process_row( object $row ): void {
		global $wpdb;
		$table   = Sesan_Install::queue_table();
		$post_id = (int) $row->post_id;
		$post    = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete(
				$table,
				array(
					'post_id' => $post_id,
					'status'  => 'pending',
				)
			);
			return;
		}
		$sub = Sesan_Subscribers::find( (int) $row->subscriber_id );
		if ( ! $sub || 'active' !== $sub->status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $table, array( 'id' => (int) $row->id ) );
			return;
		}
		$result = Sesan_Mailer::send_notification( $post, $sub );
		if ( true === $result ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$table,
				array(
					'status'  => 'sent',
					'sent_at' => current_time( 'mysql', true ),
				),
				array( 'id' => (int) $row->id )
			);
			return;
		}
		$attempts = (int) $row->attempts + 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$table,
			array(
				'attempts'   => $attempts,
				'last_error' => (string) $result,
				'status'     => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
			),
			array( 'id' => (int) $row->id )
		);
	}

	/**
	 * Remove a deleted subscriber's unsent rows.
	 *
	 * @param int $subscriber_id Subscriber ID.
	 * @return void
	 */
	public static function drop_for_subscriber( int $subscriber_id ): void {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE subscriber_id = %d AND status IN ('pending','failed')", $subscriber_id ) );
	}

	/**
	 * Per-status counts for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array{total: int, sent: int, failed: int, pending: int}
	 */
	public static function status_for_post( int $post_id ): array {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$table} WHERE post_id = %d GROUP BY status", $post_id ) );
		$out  = array(
			'total'   => 0,
			'sent'    => 0,
			'failed'  => 0,
			'pending' => 0,
		);
		foreach ( $rows as $r ) {
			$out['total'] += (int) $r->n;
			if ( isset( $out[ $r->status ] ) ) {
				$out[ $r->status ] = (int) $r->n;
			}
		}
		return $out;
	}

	/**
	 * Reset failed rows for a post to pending.
	 *
	 * @param int $post_id Post ID.
	 * @return int Rows reset.
	 */
	public static function retry_failed( int $post_id ): int {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0 WHERE post_id = %d AND status = 'failed'", $post_id ) );
	}
}

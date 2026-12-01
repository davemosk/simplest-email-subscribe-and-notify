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
	const STALE_CLAIM  = 600;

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
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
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
			self::sweep_stale();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' ORDER BY id LIMIT %d", max( 0, $limit ) ) );
			foreach ( $rows as $row ) {
				++$attempted;
				try {
					self::process_row( $row );
				} catch ( \Throwable $e ) {
					self::finish( (int) $row->id, $e->getMessage() );
				}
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
		// Also stop if the post gained a password after it was queued.
		if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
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
		if ( ! self::claim( (int) $row->id ) ) {
			return;
		}
		$result = Sesan_Mailer::send_notification( $post, $sub );
		self::finish( (int) $row->id, true === $result ? null : (string) $result );
	}

	/**
	 * Atomically claim a pending row for sending.
	 *
	 * @param int $id Row ID.
	 * @return bool True if this caller now owns the row.
	 */
	public static function claim( int $id ): bool {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'sending', attempts = attempts + 1, claimed_at = %s WHERE id = %d AND status = 'pending'", current_time( 'mysql', true ), $id ) );
		return 1 === $n;
	}

	/**
	 * Record the outcome of a claimed row.
	 *
	 * @param int         $id    Row ID.
	 * @param string|null $error Error message, or null on success.
	 * @return void
	 */
	private static function finish( int $id, ?string $error ): void {
		global $wpdb;
		$table = Sesan_Install::queue_table();
		if ( null === $error ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'sent', sent_at = %s WHERE id = %d", current_time( 'mysql', true ), $id ) );
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_error = %s, status = IF(attempts >= %d, 'failed', 'pending') WHERE id = %d", $error, self::MAX_ATTEMPTS, $id ) );
	}

	/**
	 * Release rows whose claim is older than the stale threshold.
	 *
	 * @return void
	 */
	private static function sweep_stale(): void {
		global $wpdb;
		$table  = Sesan_Install::queue_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::STALE_CLAIM );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_error = 'Interrupted', status = IF(attempts >= %d, 'failed', 'pending') WHERE status = 'sending' AND claimed_at < %s", self::MAX_ATTEMPTS, $cutoff ) );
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
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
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
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$table} WHERE post_id = %d GROUP BY status", $post_id ) );
		$out  = array(
			'total'   => 0,
			'sent'    => 0,
			'failed'  => 0,
			'pending' => 0,
		);
		foreach ( $rows as $r ) {
			$out['total'] += (int) $r->n;
			$key           = 'sending' === $r->status ? 'pending' : $r->status;
			$out[ $key ]  += (int) $r->n;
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
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0 WHERE post_id = %d AND status = 'failed'", $post_id ) );
	}
}

<?php
/**
 * Subscriber table repository.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes subscriber rows.
 */
class Sesan_Subscribers {

	/**
	 * Lowercase and trim an address; empty string if invalid.
	 *
	 * @param string $email Raw address.
	 * @return string
	 */
	public static function normalize_email( string $email ): string {
		$email = strtolower( trim( $email ) );
		return is_email( $email ) ? $email : '';
	}

	/**
	 * Clean a name: strip tags, collapse whitespace, trim, cap at 100 characters.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	public static function normalize_name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 100 );
	}

	/**
	 * Cast a raw row.
	 *
	 * @param object|null $row Row.
	 * @return object|null
	 */
	private static function cast( ?object $row ): ?object {
		if ( $row ) {
			$row->id = (int) $row->id;
		}
		return $row;
	}

	/**
	 * Find by ID.
	 *
	 * @param int $id Subscriber ID.
	 * @return object|null
	 */
	public static function find( int $id ): ?object {
		global $wpdb;
		$table = Sesan_Install::subscribers_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		return self::cast( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ) );
	}

	/**
	 * Find by email (normalized first).
	 *
	 * @param string $email Address.
	 * @return object|null
	 */
	public static function find_by_email( string $email ): ?object {
		global $wpdb;
		$email = self::normalize_email( $email );
		if ( '' === $email ) {
			return null;
		}
		$table = Sesan_Install::subscribers_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		return self::cast( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s", $email ) ) );
	}

	/**
	 * Create a subscriber.
	 *
	 * @param string $email  Address.
	 * @param string $status     'pending' or 'active'.
	 * @param string $first_name Optional first name.
	 * @param string $last_name  Optional last name.
	 * @return object|null Null if invalid or already present.
	 */
	public static function create( string $email, string $status, string $first_name = '', string $last_name = '' ): ?object {
		global $wpdb;
		$email = self::normalize_email( $email );
		if ( '' === $email || self::find_by_email( $email ) ) {
			return null;
		}
		$status = 'active' === $status ? 'active' : 'pending';
		$now    = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			Sesan_Install::subscribers_table(),
			array(
				'email'        => $email,
				'status'       => $status,
				'first_name'   => self::normalize_name( $first_name ),
				'last_name'    => self::normalize_name( $last_name ),
				'secret'       => bin2hex( random_bytes( 32 ) ),
				'created_at'   => $now,
				'confirmed_at' => 'active' === $status ? $now : null,
			)
		);
		return $ok ? self::find( (int) $wpdb->insert_id ) : null;
	}

	/**
	 * Mark a subscriber active.
	 *
	 * @param int $id Subscriber ID.
	 * @return bool
	 */
	public static function activate( int $id ): bool {
		global $wpdb;
		// Only a pending row is activated, so two racing confirms can't both succeed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$res = $wpdb->update(
			Sesan_Install::subscribers_table(),
			array(
				'status'       => 'active',
				'confirmed_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => $id,
				'status' => 'pending',
			)
		);
		return is_int( $res ) && $res > 0;
	}

	/**
	 * Update names. A null argument leaves that field unchanged.
	 *
	 * @param int         $id         Subscriber ID.
	 * @param string|null $first_name New first name, or null to keep.
	 * @param string|null $last_name  New last name, or null to keep.
	 * @return bool
	 */
	public static function set_names( int $id, ?string $first_name, ?string $last_name ): bool {
		global $wpdb;
		$data = array();
		if ( null !== $first_name ) {
			$data['first_name'] = self::normalize_name( $first_name );
		}
		if ( null !== $last_name ) {
			$data['last_name'] = self::normalize_name( $last_name );
		}
		if ( ! $data ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$res = $wpdb->update( Sesan_Install::subscribers_table(), $data, array( 'id' => $id ) );
		return false !== $res;
	}

	/**
	 * Change a subscriber's address and regenerate the secret.
	 *
	 * @param int    $id        Subscriber ID.
	 * @param string $new_email New address.
	 * @return bool
	 */
	public static function change_email( int $id, string $new_email ): bool {
		global $wpdb;
		$new_email = self::normalize_email( $new_email );
		if ( '' === $new_email ) {
			return false;
		}
		$existing = self::find_by_email( $new_email );
		if ( $existing && $existing->id !== $id ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$res = $wpdb->update(
			Sesan_Install::subscribers_table(),
			array(
				'email'  => $new_email,
				'secret' => bin2hex( random_bytes( 32 ) ),
			),
			array( 'id' => $id )
		);
		return false !== $res;
	}

	/**
	 * Delete a subscriber.
	 *
	 * @param int $id Subscriber ID.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( Sesan_Install::subscribers_table(), array( 'id' => $id ) );
		do_action( 'sesan_subscriber_deleted', $id );
	}

	/**
	 * Delete pending subscribers older than the cutoff.
	 *
	 * @param int $max_age Max age in seconds.
	 * @return int Rows deleted.
	 */
	public static function purge_stale_pending( int $max_age = 7 * DAY_IN_SECONDS ): int {
		global $wpdb;
		$table  = Sesan_Install::subscribers_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $max_age );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'pending' AND created_at < %s", $cutoff ) );
		foreach ( $ids as $id ) {
			self::delete( (int) $id );
		}
		return count( $ids );
	}

	/**
	 * IDs of all active subscribers.
	 *
	 * @return int[]
	 */
	public static function active_ids(): array {
		global $wpdb;
		$table = Sesan_Install::subscribers_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
		return array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$table} WHERE status = 'active' ORDER BY id" ) );
	}

	/**
	 * Paged, filtered listing.
	 *
	 * @param array $args search, status, per_page, paged, orderby, order.
	 * @return array{items: object[], total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'search'   => '',
				'status'   => '',
				'per_page' => 20,
				'paged'    => 1,
				'orderby'  => 'created_at',
				'order'    => 'DESC',
			)
		);

		$table   = Sesan_Install::subscribers_table();
		$where   = array( '1=1' );
		$params  = array();
		$search  = trim( (string) $args['search'] );
		$status  = (string) $args['status'];
		$orderby = in_array( $args['orderby'], array( 'email', 'created_at' ), true ) ? $args['orderby'] : 'created_at';
		$order   = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$per     = max( 1, (int) $args['per_page'] );
		$offset  = ( max( 1, (int) $args['paged'] ) - 1 ) * $per;

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(email LIKE %s OR first_name LIKE %s OR last_name LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		if ( in_array( $status, array( 'pending', 'active' ), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$list_sql  = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order}, id {$order} LIMIT %d OFFSET %d";

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per, $offset ) ) ) );
		// phpcs:enable

		return array(
			'items' => array_map( array( __CLASS__, 'cast' ), $rows ? $rows : array() ),
			'total' => $total,
		);
	}
}

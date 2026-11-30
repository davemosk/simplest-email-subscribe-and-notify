<?php
/**
 * Install tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for table creation, activation and multisite hooks.
 */
class Sesan_Test_Install extends WP_UnitTestCase {

	/**
	 * Use real tables so existence checks are meaningful.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public function test_activate_creates_tables() {
		Sesan_Install::drop_tables();
		$this->assertFalse( $this->table_exists( Sesan_Install::subscribers_table() ) );
		$this->assertFalse( $this->table_exists( Sesan_Install::queue_table() ) );
		Sesan_Install::activate( false );
		$this->assertTrue( $this->table_exists( Sesan_Install::subscribers_table() ) );
		$this->assertTrue( $this->table_exists( Sesan_Install::queue_table() ) );
	}

	public function test_activated_at_not_overwritten() {
		update_option( 'sesan_activated_at', 123 );
		Sesan_Install::install_site();
		$this->assertSame( 123, (int) get_option( 'sesan_activated_at' ) );
	}

	public function test_cron_events_scheduled() {
		Sesan_Install::install_site();
		$this->assertNotFalse( wp_next_scheduled( 'sesan_process_queue' ) );
		$this->assertNotFalse( wp_next_scheduled( 'sesan_daily_cleanup' ) );
	}

	public function test_queue_table_has_claimed_at_column() {
		global $wpdb;
		$cols = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Sesan_Install::queue_table() ); // phpcs:ignore WordPress.DB
		$this->assertContains( 'claimed_at', $cols );
	}

	/**
	 * Re-running the install on an up-to-date schema must not alter our tables.
	 */
	public function test_install_on_current_schema_issues_no_alter() {
		Sesan_Install::install_site();
		$alters = array();
		$spy    = function ( $sql ) use ( &$alters ) {
			if ( preg_match( '/^\s*ALTER\s+TABLE/i', $sql ) && false !== strpos( $sql, 'sesan_' ) ) {
				$alters[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		Sesan_Install::install_site();
		remove_filter( 'query', $spy );
		$this->assertSame( array(), $alters );
	}

	/**
	 * Column names of the queue table.
	 *
	 * @return string[]
	 */
	private function queue_columns(): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM ' . Sesan_Install::queue_table() ); // phpcs:ignore WordPress.DB
	}

	/**
	 * DDL (ours, or dbDelta's) commits the test transaction implicitly, so the
	 * option deletion would outlive the test while the healed value is rolled
	 * back. Commit the healed state so later tests start from it.
	 */
	private function commit_healed_state(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB
	}

	public function test_install_site_records_db_version() {
		delete_option( 'sesan_db_version' );
		Sesan_Install::install_site();
		$this->commit_healed_state();
		$this->assertSame( '3', Sesan_Install::DB_VERSION );
		$this->assertSame( Sesan_Install::DB_VERSION, get_option( 'sesan_db_version' ) );
	}

	public function test_maybe_upgrade_heals_outdated_schema() {
		global $wpdb;
		delete_option( 'sesan_db_version' );
		$wpdb->query( 'ALTER TABLE ' . Sesan_Install::queue_table() . ' DROP COLUMN claimed_at' ); // phpcs:ignore WordPress.DB
		$this->assertNotContains( 'claimed_at', $this->queue_columns() );
		Sesan_Install::maybe_upgrade();
		$this->commit_healed_state();
		$this->assertContains( 'claimed_at', $this->queue_columns() );
		$this->assertSame( Sesan_Install::DB_VERSION, get_option( 'sesan_db_version' ) );
	}

	public function test_maybe_upgrade_does_nothing_when_current() {
		update_option( 'sesan_db_version', Sesan_Install::DB_VERSION );
		delete_option( 'sesan_activated_at' );
		Sesan_Install::maybe_upgrade();
		$this->assertFalse( get_option( 'sesan_activated_at' ) );
	}

	public function test_boot_runs_upgrade_check() {
		delete_option( 'sesan_db_version' );
		Sesan_Plugin::boot();
		$this->commit_healed_state();
		$this->assertSame( Sesan_Install::DB_VERSION, get_option( 'sesan_db_version' ) );
	}

	/**
	 * Pretend the plugin is network-active.
	 */
	private function network_activate(): void {
		add_filter(
			'pre_site_option_active_sitewide_plugins',
			static function () {
				return array( plugin_basename( SESAN_FILE ) => time() );
			}
		);
	}

	/**
	 * Drop plugin tables left behind for non-main sites by earlier runs, so a
	 * reused blog ID does not look installed.
	 */
	private function drop_orphaned_site_tables(): void {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( '_sesan_' ) . '%';
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) as $table ) { // phpcs:ignore WordPress.DB
			if ( ! in_array( $table, array( Sesan_Install::subscribers_table(), Sesan_Install::queue_table() ), true ) ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB
			}
		}
	}

	public function test_new_site_skipped_when_not_network_active() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->drop_orphaned_site_tables();
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		$subs  = Sesan_Install::subscribers_table();
		$queue = Sesan_Install::queue_table();
		$this->assertFalse( $this->table_exists( $subs ) );
		$this->assertFalse( $this->table_exists( $queue ) );
		$this->assertFalse( get_option( 'sesan_db_version' ) );
		restore_current_blog();
		wp_delete_site( $id );
	}

	public function test_new_site_gets_tables() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_activate();
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		$subs  = Sesan_Install::subscribers_table();
		$queue = Sesan_Install::queue_table();
		$this->assertTrue( $this->table_exists( $subs ) );
		$this->assertTrue( $this->table_exists( $queue ) );
		restore_current_blog();
		wp_delete_site( $id );
	}

	public function test_deleted_site_tables_dropped() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_activate();
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		$subs  = Sesan_Install::subscribers_table();
		$queue = Sesan_Install::queue_table();
		$this->assertTrue( $this->table_exists( $subs ) );
		restore_current_blog();
		wp_delete_site( $id );
		$this->assertFalse( $this->table_exists( $subs ) );
		$this->assertFalse( $this->table_exists( $queue ) );
	}

	public function test_deactivation_hook_registered() {
		$this->assertNotFalse( has_action( 'deactivate_' . plugin_basename( SESAN_FILE ), array( 'Sesan_Install', 'deactivate' ) ) );
	}

	public function test_deactivate_clears_cron_and_keeps_data() {
		Sesan_Install::install_site();
		$sub = Sesan_Subscribers::create( 'keep@example.com', 'active' );
		Sesan_Install::deactivate( false );
		$this->assertFalse( wp_next_scheduled( 'sesan_process_queue' ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_daily_cleanup' ) );
		$this->assertNotNull( Sesan_Subscribers::find( $sub->id ) );
		$this->assertSame( Sesan_Install::DB_VERSION, get_option( 'sesan_db_version' ) );
	}

	public function test_network_deactivate_clears_cron_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_activate();
		$id = self::factory()->blog->create();
		Sesan_Install::install_site();
		switch_to_blog( $id );
		$this->assertNotFalse( wp_next_scheduled( 'sesan_process_queue' ) );
		restore_current_blog();

		Sesan_Install::deactivate( true );

		$this->assertFalse( wp_next_scheduled( 'sesan_process_queue' ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_daily_cleanup' ) );
		switch_to_blog( $id );
		$this->assertFalse( wp_next_scheduled( 'sesan_process_queue' ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_daily_cleanup' ) );
		$this->assertTrue( $this->table_exists( Sesan_Install::subscribers_table() ) );
		restore_current_blog();

		// Site deletion commits the transaction; reschedule here first.
		Sesan_Install::install_site();
		wp_delete_site( $id );
	}

	public function test_upgrade_from_v2_adds_name_columns() {
		global $wpdb;
		$row = Sesan_Subscribers::create( 'v2@example.com', 'active' );
		$t   = Sesan_Install::subscribers_table();
		$wpdb->query( "ALTER TABLE {$t} DROP COLUMN first_name, DROP COLUMN last_name" ); // phpcs:ignore WordPress.DB
		update_option( 'sesan_db_version', '2' );
		$this->commit_healed_state();
		Sesan_Install::maybe_upgrade();
		$this->commit_healed_state();
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ); // phpcs:ignore WordPress.DB
		$this->assertContains( 'first_name', $cols );
		$this->assertContains( 'last_name', $cols );
		$this->assertSame( '', Sesan_Subscribers::find( $row->id )->first_name );
		Sesan_Subscribers::delete( $row->id );
		$this->commit_healed_state();
		$this->assertSame( '3', get_option( 'sesan_db_version' ) );
	}
}

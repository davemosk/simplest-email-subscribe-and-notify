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

	public function test_new_site_gets_tables() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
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
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		$subs  = Sesan_Install::subscribers_table();
		$queue = Sesan_Install::queue_table();
		restore_current_blog();
		wp_delete_site( $id );
		$this->assertFalse( $this->table_exists( $subs ) );
		$this->assertFalse( $this->table_exists( $queue ) );
	}
}

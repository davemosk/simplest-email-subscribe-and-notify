<?php
/**
 * Uninstall tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Install::uninstall_site() and uninstall.php.
 */
class Sesan_Test_Uninstall extends WP_UnitTestCase {

	/**
	 * Use real tables so existence checks are meaningful.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Recreate tables for later tests.
	 */
	public function tear_down() {
		Sesan_Install::activate( false );
		parent::tear_down();
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Create data this plugin owns on the current site.
	 *
	 * @return int Post ID.
	 */
	private function seed(): int {
		Sesan_Install::install_site();
		update_option( Sesan_Settings::OPTION, array( 'batch_size' => 10 ) );
		set_transient( 'sesan_rl_abc', 1, HOUR_IN_SECONDS );
		set_transient( 'sesan_queue_lock', 1, HOUR_IN_SECONDS );
		set_transient( 'other_keep', 1, HOUR_IN_SECONDS );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_sesan_skip', '1' );
		update_post_meta( $post, '_sesan_notified', '1' );
		update_post_meta( $post, 'keep_me', '1' );
		return $post;
	}

	private function assert_clean( int $post ): void {
		$this->assertFalse( $this->table_exists( Sesan_Install::subscribers_table() ) );
		$this->assertFalse( $this->table_exists( Sesan_Install::queue_table() ) );
		foreach ( array( 'sesan_settings', 'sesan_activated_at', 'sesan_db_version' ) as $opt ) {
			$this->assertFalse( get_option( $opt ) );
		}
		$this->assertFalse( wp_next_scheduled( 'sesan_process_queue' ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_daily_cleanup' ) );
		$this->assertFalse( get_transient( 'sesan_rl_abc' ) );
		$this->assertFalse( get_transient( 'sesan_queue_lock' ) );
		$this->assertSame( 1, (int) get_transient( 'other_keep' ) );
		$this->assertSame( '', get_post_meta( $post, '_sesan_skip', true ) );
		$this->assertSame( '', get_post_meta( $post, '_sesan_notified', true ) );
		$this->assertSame( '1', get_post_meta( $post, 'keep_me', true ) );
	}

	public function test_uninstall_site_removes_everything() {
		$post = $this->seed();
		Sesan_Install::uninstall_site();
		$this->assert_clean( $post );
	}

	public function test_uninstall_removes_waiting_one_off_emails() {
		$this->seed();
		wp_schedule_single_event( time(), 'sesan_send_alert', array( 'subscribed', 'a@example.com', '', '' ) );
		wp_schedule_single_event( time(), 'sesan_send_confirmation', array( 7 ) );
		wp_schedule_single_event( time(), 'sesan_send_already_subscribed', array( 7 ) );
		wp_schedule_single_event( time(), 'sesan_send_change_confirmation', array( 7, 'n@example.com' ) );
		Sesan_Install::uninstall_site();
		$this->assertFalse( wp_next_scheduled( 'sesan_send_alert', array( 'subscribed', 'a@example.com', '', '' ) ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_confirmation', array( 7 ) ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_already_subscribed', array( 7 ) ) );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_change_confirmation', array( 7, 'n@example.com' ) ) );
	}

	public function test_uninstall_all_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$other = self::factory()->blog->create();
		$post1 = $this->seed();
		switch_to_blog( $other );
		$post2 = $this->seed();
		restore_current_blog();

		define( 'WP_UNINSTALL_PLUGIN', 'simplest-email-subscribe-and-notify/simplest-email-subscribe-and-notify.php' );
		include dirname( __DIR__ ) . '/plugin/uninstall.php';

		$this->assert_clean( $post1 );
		switch_to_blog( $other );
		$this->assert_clean( $post2 );
		restore_current_blog();
		wp_delete_site( $other );
	}
}

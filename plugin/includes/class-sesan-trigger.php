<?php
/**
 * Publish detection, editor skip control and send status box.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides when a published post is queued for subscribers.
 */
class Sesan_Trigger {

	/**
	 * Post IDs that just transitioned to publish in this request.
	 *
	 * @var int[]
	 */
	private static $pending = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_after_insert' ), 20, 2 );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_panel' ) );
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_post', array( __CLASS__, 'save_meta_box' ) );
		add_action( 'admin_post_sesan_retry', array( __CLASS__, 'handle_retry' ) );
	}

	/**
	 * Register the skip meta key for REST and the editor.
	 *
	 * @return void
	 */
	public static function register_meta(): void {
		register_post_meta(
			'post',
			'_sesan_skip',
			array(
				'type'          => 'boolean',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
	}

	/**
	 * Remember posts that just became published. Meta is not saved yet.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public static function on_transition( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			self::$pending[ $post->ID ] = $post->ID;
		}
	}

	/**
	 * After meta is saved, queue the notification if allowed.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 * @return void
	 */
	public static function on_after_insert( int $post_id, WP_Post $post ): void {
		if ( ! isset( self::$pending[ $post_id ] ) ) {
			return;
		}
		unset( self::$pending[ $post_id ] );
		if ( ! self::should_notify( $post ) ) {
			return;
		}
		update_post_meta( $post_id, '_sesan_notified', '1' );
		Sesan_Queue::enqueue_post( $post_id );
	}

	/**
	 * Whether a post should be sent to subscribers.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function should_notify( WP_Post $post ): bool {
		if ( 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}
		if ( get_post_meta( $post->ID, '_sesan_notified', true ) || get_post_meta( $post->ID, '_sesan_skip', true ) ) {
			return false;
		}
		if ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
			return false;
		}
		$published = '0000-00-00 00:00:00' === $post->post_date_gmt ? time() : (int) strtotime( $post->post_date_gmt . ' UTC' );
		return $published >= (int) get_option( 'sesan_activated_at' );
	}

	/**
	 * Load the block editor toggle for posts.
	 *
	 * @return void
	 */
	public static function enqueue_editor_panel(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script(
			'sesan-editor-panel',
			SESAN_URL . 'assets/editor-panel.js',
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-components', 'wp-data', 'wp-core-data', 'wp-element', 'wp-i18n' ),
			SESAN_VERSION,
			true
		);
		wp_set_script_translations( 'sesan-editor-panel', 'simplest-email-subscribe-and-notify' );
	}

	/**
	 * Add the side meta box.
	 *
	 * @return void
	 */
	public static function add_meta_box(): void {
		add_meta_box(
			'sesan_notifications',
			__( 'Subscriber notifications', 'simplest-email-subscribe-and-notify' ),
			array( __CLASS__, 'render_meta_box' ),
			'post',
			'side'
		);
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post $post Post.
	 * @return void
	 */
	public static function render_meta_box( WP_Post $post ): void {
		if ( ! use_block_editor_for_post( $post ) ) {
			wp_nonce_field( 'sesan_skip_' . $post->ID, 'sesan_skip_nonce' );
			echo '<p><label><input type="checkbox" name="sesan_skip" value="1"' . checked( (bool) get_post_meta( $post->ID, '_sesan_skip', true ), true, false ) . ' /> ';
			echo esc_html__( "Don't notify subscribers", 'simplest-email-subscribe-and-notify' ) . '</label></p>';
		}
		if ( ! get_post_meta( $post->ID, '_sesan_notified', true ) ) {
			return;
		}
		$status = Sesan_Queue::status_for_post( $post->ID );
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: emails sent, 2: total recipients, 3: failed count. */
				__( 'Sent %1$d of %2$d, %3$d failed', 'simplest-email-subscribe-and-notify' ),
				$status['sent'],
				$status['total'],
				$status['failed']
			)
		) . '</p>';
		if ( $status['failed'] > 0 && current_user_can( 'edit_post', $post->ID ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="sesan_retry" />';
			echo '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post->ID ) . '" />';
			wp_nonce_field( 'sesan_retry_' . $post->ID );
			echo '<button type="submit" class="button">' . esc_html__( 'Retry failed', 'simplest-email-subscribe-and-notify' ) . '</button></form>';
		}
	}

	/**
	 * Save the classic-editor checkbox.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function save_meta_box( int $post_id ): void {
		if ( ! isset( $_POST['sesan_skip_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sesan_skip_nonce'] ) ), 'sesan_skip_' . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST['sesan_skip'] ) ) {
			update_post_meta( $post_id, '_sesan_skip', '1' );
		} else {
			delete_post_meta( $post_id, '_sesan_skip' );
		}
	}

	/**
	 * Handle the Retry failed button.
	 *
	 * @return void
	 */
	public static function handle_retry(): void {
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		check_admin_referer( 'sesan_retry_' . $post_id );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'simplest-email-subscribe-and-notify' ), '', array( 'response' => 403 ) );
		}
		Sesan_Queue::retry_failed( $post_id );
		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
		if ( apply_filters( 'sesan_exit_after_redirect', true ) ) {
			exit;
		}
	}
}

<?php
/**
 * Subscribers admin page.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Top-level Subscribers menu: list, add, delete.
 */
class Sesan_Admin_Subscribers {

	const SLUG = 'sesan-subscribers';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_sesan_add_subscriber', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_sesan_delete_subscriber', array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * Add the top-level menu.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		$hook = add_menu_page(
			__( 'Subscribers', 'simplest-email-subscribe-and-notify' ),
			__( 'Subscribers', 'simplest-email-subscribe-and-notify' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-email',
			30
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle_bulk' ) );
		}
	}

	/**
	 * Build the list table (loads WP_List_Table on demand).
	 *
	 * @return Sesan_Subscribers_List_Table
	 */
	public static function list_table(): Sesan_Subscribers_List_Table {
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		require_once SESAN_DIR . 'includes/class-sesan-subscribers-list-table.php';
		return new Sesan_Subscribers_List_Table();
	}

	/**
	 * Add one subscriber.
	 *
	 * @param string $email        Address.
	 * @param bool   $skip_confirm Already consented: create (or activate a pending row) as active, send nothing.
	 * @param string $first_name   Optional first name.
	 * @param string $last_name    Optional last name.
	 * @return string added|invited|invite_failed|exists|invalid
	 */
	public static function add( string $email, bool $skip_confirm, string $first_name = '', string $last_name = '' ): string {
		$email = Sesan_Subscribers::normalize_email( $email );
		if ( '' === $email || ! is_email( $email ) ) {
			return 'invalid';
		}
		$existing = Sesan_Subscribers::find_by_email( $email );
		if ( $existing ) {
			// Fill only name fields that are given and currently empty.
			$first = '' === $existing->first_name && '' !== Sesan_Subscribers::normalize_name( $first_name ) ? $first_name : null;
			$last  = '' === $existing->last_name && '' !== Sesan_Subscribers::normalize_name( $last_name ) ? $last_name : null;
			Sesan_Subscribers::set_names( (int) $existing->id, $first, $last );
			if ( $skip_confirm && 'pending' === $existing->status ) {
				Sesan_Subscribers::activate( (int) $existing->id );
				return 'added';
			}
			return 'exists';
		}
		$sub = Sesan_Subscribers::create( $email, $skip_confirm ? 'active' : 'pending', $first_name, $last_name );
		if ( ! $sub ) {
			return 'exists';
		}
		if ( $skip_confirm ) {
			return 'added';
		}
		return Sesan_Mailer::schedule_confirmation( $sub ) ? 'invited' : 'invite_failed';
	}

	/**
	 * Delete subscribers by ID.
	 *
	 * @param int[] $ids IDs.
	 * @return int Number deleted.
	 */
	public static function delete_ids( array $ids ): int {
		$count = 0;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 && Sesan_Subscribers::find( $id ) ) {
				Sesan_Subscribers::delete( $id );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Die unless the current user may manage subscribers.
	 *
	 * @return void
	 */
	private static function require_cap(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'simplest-email-subscribe-and-notify' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirect back to the list with a notice.
	 *
	 * @param string $notice Notice key.
	 * @param int    $count  Optional count.
	 * @return void
	 */
	private static function back( string $notice, int $count = 0 ): void {
		$args = array(
			'page'         => self::SLUG,
			'sesan_notice' => $notice,
		);
		if ( $count > 0 ) {
			$args['count'] = $count;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		if ( apply_filters( 'sesan_exit_after_redirect', true ) ) {
			exit;
		}
	}

	/**
	 * Handle the Add subscriber form.
	 *
	 * @return void
	 */
	public static function handle_add(): void {
		self::require_cap();
		check_admin_referer( 'sesan_add_subscriber' );
		$email = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
		$first = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		$skip  = ! empty( $_POST['skip'] );
		self::back( self::add( $email, $skip, $first, $last ) );
	}

	/**
	 * Handle a single Delete row action link.
	 *
	 * @return void
	 */
	public static function handle_delete(): void {
		self::require_cap();
		$id = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		check_admin_referer( 'sesan_delete_subscriber_' . $id );
		self::back( 'deleted', self::delete_ids( array( $id ) ) );
	}

	/**
	 * Handle the list table bulk Delete (runs on page load).
	 *
	 * @return void
	 */
	public static function handle_bulk(): void {
		if ( empty( $_POST['subscriber'] ) || ! is_array( $_POST['subscriber'] ) ) {
			return;
		}
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( 'delete' !== $action && isset( $_POST['action2'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['action2'] ) );
		}
		if ( 'delete' !== $action ) {
			return;
		}
		self::require_cap();
		check_admin_referer( 'bulk-subscribers' );
		self::back( 'deleted', self::delete_ids( array_map( 'absint', wp_unslash( $_POST['subscriber'] ) ) ) );
	}

	/**
	 * Notice HTML for the whitelisted query arg.
	 *
	 * @return string
	 */
	private static function notice_html(): string {
		$key   = isset( $_GET['sesan_notice'] ) ? sanitize_key( wp_unslash( $_GET['sesan_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Whitelisted display flag only.
		$count = isset( $_GET['count'] ) ? absint( $_GET['count'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map   = array(
			'added'         => array( 'success', __( 'Subscriber added.', 'simplest-email-subscribe-and-notify' ) ),
			'invited'       => array( 'success', __( 'Subscriber added. A confirmation email will be sent shortly; they stay pending until they confirm.', 'simplest-email-subscribe-and-notify' ) ),
			'invite_failed' => array( 'warning', __( 'Subscriber added, but the confirmation email could not be scheduled.', 'simplest-email-subscribe-and-notify' ) ),
			'exists'        => array( 'warning', __( 'That address is already subscribed or pending. Nothing was changed.', 'simplest-email-subscribe-and-notify' ) ),
			'invalid'       => array( 'error', __( 'That is not a valid email address.', 'simplest-email-subscribe-and-notify' ) ),
			'deleted'       => array(
				'success',
				sprintf(
					/* translators: %d: number of subscribers. */
					_n( '%d subscriber deleted.', '%d subscribers deleted.', $count, 'simplest-email-subscribe-and-notify' ),
					$count
				),
			),
		);
		if ( ! isset( $map[ $key ] ) ) {
			return '';
		}
		return '<div class="notice notice-' . esc_attr( $map[ $key ][0] ) . ' is-dismissible"><p>' . esc_html( $map[ $key ][1] ) . '</p></div>';
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$table = self::list_table();
		$table->prepare_items();

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Subscribers', 'simplest-email-subscribe-and-notify' ) . '</h1><hr class="wp-header-end" />';
		echo self::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice_html().

		echo '<h2>' . esc_html__( 'Add subscriber', 'simplest-email-subscribe-and-notify' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="sesan_add_subscriber" />';
		wp_nonce_field( 'sesan_add_subscriber' );
		echo '<p><label for="sesan_add_email" class="screen-reader-text">' . esc_html__( 'Email address', 'simplest-email-subscribe-and-notify' ) . '</label>';
		echo '<input type="email" id="sesan_add_email" name="email" class="regular-text" required placeholder="' . esc_attr__( 'name@example.com', 'simplest-email-subscribe-and-notify' ) . '" /> ';
		echo '<label for="sesan_add_first_name" class="screen-reader-text">' . esc_html__( 'First name', 'simplest-email-subscribe-and-notify' ) . '</label>';
		echo '<input type="text" id="sesan_add_first_name" name="first_name" maxlength="100" placeholder="' . esc_attr__( 'First name (optional)', 'simplest-email-subscribe-and-notify' ) . '" /> ';
		echo '<label for="sesan_add_last_name" class="screen-reader-text">' . esc_html__( 'Last name', 'simplest-email-subscribe-and-notify' ) . '</label>';
		echo '<input type="text" id="sesan_add_last_name" name="last_name" maxlength="100" placeholder="' . esc_attr__( 'Last name (optional)', 'simplest-email-subscribe-and-notify' ) . '" /> ';
		echo '<label><input type="checkbox" name="skip" value="1" /> ' . esc_html__( 'Already consented — skip confirmation', 'simplest-email-subscribe-and-notify' ) . '</label></p>';
		submit_button( __( 'Add subscriber', 'simplest-email-subscribe-and-notify' ), 'secondary', 'submit', false );
		echo '</form>';

		$table->views();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		$status = $table->current_status();
		if ( '' !== $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '" />';
		}
		$table->search_box( __( 'Search subscribers', 'simplest-email-subscribe-and-notify' ), 'sesan-subscriber' );
		echo '</form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">';
		$table->display();
		echo '</form></div>';
	}
}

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
		add_action( 'admin_post_sesan_edit_subscriber', array( __CLASS__, 'handle_edit' ) );
		add_action( 'admin_post_sesan_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_sesan_export', array( __CLASS__, 'handle_export' ) );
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
	 * @return string added|invited|invite_failed|exists|names_updated|invalid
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
			return null !== $first || null !== $last ? 'names_updated' : 'exists';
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
	 * URL of the edit screen for a subscriber.
	 *
	 * @param int $id Subscriber ID.
	 * @return string
	 */
	public static function edit_url( int $id ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'edit' => $id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The nonced Delete link for a subscriber.
	 *
	 * @param int    $id    Subscriber ID.
	 * @param string $label Optional link text.
	 * @return string
	 */
	public static function delete_link( int $id, string $label = '' ): string {
		return '<a href="' . esc_url( self::delete_url( $id ) ) . '" class="submitdelete">'
			. esc_html( '' !== $label ? $label : __( 'Delete', 'simplest-email-subscribe-and-notify' ) ) . '</a>';
	}

	/**
	 * Nonced URL that deletes a subscriber.
	 *
	 * @param int $id Subscriber ID.
	 * @return string
	 */
	public static function delete_url( int $id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'sesan_delete_subscriber',
					'id'     => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'sesan_delete_subscriber_' . $id
		);
	}

	/**
	 * Translated status label.
	 *
	 * @param object $sub Subscriber.
	 * @return string
	 */
	public static function status_label( object $sub ): string {
		return 'active' === $sub->status ? __( 'Active', 'simplest-email-subscribe-and-notify' ) : __( 'Pending', 'simplest-email-subscribe-and-notify' );
	}

	/**
	 * Subscribed date and time in the site's timezone and formats.
	 *
	 * @param object $sub Subscriber.
	 * @return string
	 */
	public static function subscribed_at( object $sub ): string {
		return (string) get_date_from_gmt( $sub->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	/**
	 * A sanitised text field from the POST body, or ''.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify the nonce first.
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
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
	 * @param int[]  $extra  Optional extra integer query args, e.g. edit => ID.
	 * @return void
	 */
	private static function back( string $notice, int $count = 0, array $extra = array() ): void {
		$args = array(
			'page'         => self::SLUG,
			'sesan_notice' => $notice,
		);
		if ( $count > 0 ) {
			$args['count'] = $count;
		}
		$args = array_merge( $args, $extra );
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
		self::back( self::add( self::posted( 'email' ), ! empty( $_POST['skip'] ), self::posted( 'first_name' ), self::posted( 'last_name' ) ) );
	}

	/**
	 * Handle the edit screen form. Applies the changes at once: no
	 * confirmation email and no alert, like the admin's other changes.
	 *
	 * @return void
	 */
	public static function handle_edit(): void {
		self::require_cap();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'sesan_edit_subscriber_' . $id );
		$sub = Sesan_Subscribers::find( $id );
		if ( ! $sub ) {
			self::back( 'not_found' );
			return;
		}
		$back  = array( 'edit' => $id );
		$email = Sesan_Subscribers::normalize_email( self::posted( 'email' ) );
		if ( '' === $email ) {
			self::back( 'invalid', 0, $back );
			return;
		}
		if ( $email !== $sub->email && ! Sesan_Subscribers::change_email( $id, $email ) ) {
			self::back( 'exists', 0, $back );
			return;
		}
		Sesan_Subscribers::set_names( $id, self::posted( 'first_name' ), self::posted( 'last_name' ) );
		self::back( 'updated' );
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
	 * Whether a path is a genuine HTTP upload (seam so tests can bypass it).
	 *
	 * @param string $path Temp path.
	 * @return bool
	 */
	protected static function is_uploaded( string $path ): bool {
		return (bool) apply_filters( 'sesan_import_is_uploaded_file', is_uploaded_file( $path ), $path );
	}

	/**
	 * Import parsed rows. Never sends mail.
	 *
	 * @param array $rows Rows from Sesan_Csv::parse().
	 * @return array{added:int,updated:int,existing:int,invalid:int,skipped:int}
	 */
	public static function import_rows( array $rows ): array {
		$result = array(
			'added'    => 0,
			'updated'  => 0,
			'existing' => 0,
			'invalid'  => 0,
			'skipped'  => 0,
		);
		// An opt-out anywhere in the file wins: if any row for an address is
		// marked not active, the address is skipped whatever the row order.
		$opted_out = array();
		foreach ( $rows as $row ) {
			$email = Sesan_Subscribers::normalize_email( (string) ( $row['email'] ?? '' ) );
			if ( '' !== $email && ! self::row_is_active( $row ) ) {
				$opted_out[ $email ] = true;
			}
		}
		$seen = array();
		foreach ( $rows as $row ) {
			$email = Sesan_Subscribers::normalize_email( (string) ( $row['email'] ?? '' ) );
			if ( '' === $email || ! is_email( $email ) ) {
				++$result['invalid'];
				continue;
			}
			if ( isset( $seen[ $email ] ) ) {
				continue;
			}
			$seen[ $email ] = true;
			if ( isset( $opted_out[ $email ] ) ) {
				++$result['skipped'];
				continue;
			}
			$first    = Sesan_Subscribers::normalize_name( (string) ( $row['first_name'] ?? '' ) );
			$last     = Sesan_Subscribers::normalize_name( (string) ( $row['last_name'] ?? '' ) );
			$existing = Sesan_Subscribers::find_by_email( $email );
			if ( ! $existing ) {
				if ( Sesan_Subscribers::create( $email, 'active', $first, $last ) ) {
					++$result['added'];
				} else {
					++$result['invalid'];
				}
				continue;
			}
			$fill_first = '' === $existing->first_name && '' !== $first ? $first : null;
			$fill_last  = '' === $existing->last_name && '' !== $last ? $last : null;
			if ( null !== $fill_first || null !== $fill_last ) {
				Sesan_Subscribers::set_names( (int) $existing->id, $fill_first, $fill_last );
				++$result['updated'];
			} else {
				++$result['existing'];
			}
		}
		return $result;
	}

	/**
	 * Whether a parsed row's status (if any) marks the person as active.
	 *
	 * @param array $row Parsed row.
	 * @return bool
	 */
	private static function row_is_active( array $row ): bool {
		$status = (string) ( $row['status'] ?? '' );
		// "c" is The Newsletter Plugin's code for confirmed.
		return '' === $status || in_array( $status, array( 'active', 'subscribed', 'confirmed', 'c' ), true );
	}

	/**
	 * Handle the CSV import upload.
	 *
	 * @return void
	 */
	public static function handle_import(): void {
		self::require_cap();
		check_admin_referer( 'sesan_import' );
		$file = isset( $_FILES['csv'] ) && is_array( $_FILES['csv'] ) ? $_FILES['csv'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated below; contents are parsed, never trusted.
		$tmp  = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		if ( ! isset( $file['error'] ) || UPLOAD_ERR_OK !== $file['error'] || '' === $tmp || ! self::is_uploaded( $tmp ) ) {
			if ( isset( $file['error'] ) && in_array( $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
				self::back( 'import_too_large' );
				return;
			}
			self::back( 'import_no_file' );
			return;
		}
		$limit = 2 * MB_IN_BYTES;
		$size  = filesize( $tmp );
		if ( false === $size || $size > $limit ) {
			self::back( 'import_too_large' );
			return;
		}
		$contents = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $contents || strlen( $contents ) > $limit ) {
			self::back( 'import_no_file' );
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Large imports need more time; may be disabled by the host; the import still runs within the default limit.
		}
		wp_raise_memory_limit( 'admin' );
		$parsed = Sesan_Csv::parse( $contents );
		if ( '' !== $parsed['error'] ) {
			self::back( 'import_no_email_column' );
			return;
		}
		self::back( 'imported', 0, self::import_rows( $parsed['rows'] ) );
	}

	/**
	 * Handle the CSV export download.
	 *
	 * @return void
	 */
	public static function handle_export(): void {
		self::require_cap();
		check_admin_referer( 'sesan_export' );
		global $wpdb;
		$table = Sesan_Install::subscribers_table();
		$items = array();
		$last  = 0;
		$more  = true;
		while ( $more ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name, not user input.
			$batch = $wpdb->get_results( $wpdb->prepare( "SELECT email, first_name, last_name, status, created_at, confirmed_at, id FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 500", $last ) );
			$batch = (array) $batch;
			foreach ( $batch as $row ) {
				$items[] = $row;
				$last    = (int) $row->id;
			}
			$more = 500 === count( $batch );
		}

		$slug = sanitize_title( get_bloginfo( 'name' ) );
		$name = 'subscribers-' . ( '' !== $slug ? $slug : 'site' ) . '-' . gmdate( 'Y-m-d' ) . '.csv';
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		}
		echo Sesan_Csv::build( $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells defused in Sesan_Csv.
		if ( apply_filters( 'sesan_exit_after_redirect', true ) ) {
			exit;
		}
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
			'added'                  => array( 'success', __( 'Subscriber added.', 'simplest-email-subscribe-and-notify' ) ),
			'invited'                => array( 'success', __( 'Subscriber added. A confirmation email will be sent shortly; they stay pending until they confirm.', 'simplest-email-subscribe-and-notify' ) ),
			'invite_failed'          => array( 'warning', __( 'Subscriber added, but the confirmation email could not be scheduled.', 'simplest-email-subscribe-and-notify' ) ),
			'exists'                 => array( 'warning', __( 'That address is already subscribed or pending. Nothing was changed.', 'simplest-email-subscribe-and-notify' ) ),
			'names_updated'          => array( 'success', __( 'That address is already subscribed. Missing name details were added.', 'simplest-email-subscribe-and-notify' ) ),
			'invalid'                => array( 'error', __( 'That is not a valid email address.', 'simplest-email-subscribe-and-notify' ) ),
			'updated'                => array( 'success', __( 'Subscriber updated.', 'simplest-email-subscribe-and-notify' ) ),
			'not_found'              => array( 'error', __( 'That subscriber no longer exists.', 'simplest-email-subscribe-and-notify' ) ),
			'import_no_file'         => array( 'error', __( 'No file was uploaded, or the upload failed. Choose a .csv file and try again.', 'simplest-email-subscribe-and-notify' ) ),
			'import_too_large'       => array( 'error', __( 'That file is larger than 2 MB. Split it and import the parts.', 'simplest-email-subscribe-and-notify' ) ),
			'import_no_email_column' => array( 'error', __( 'No email column found. Add a header row with a column named "email".', 'simplest-email-subscribe-and-notify' ) ),
			'deleted'                => array(
				'success',
				sprintf(
					/* translators: %d: number of subscribers. */
					_n( '%d subscriber deleted.', '%d subscribers deleted.', $count, 'simplest-email-subscribe-and-notify' ),
					$count
				),
			),
		);
		if ( 'imported' === $key ) {
			$n = array();
			foreach ( array( 'added', 'updated', 'existing', 'invalid', 'skipped' ) as $k ) {
				$n[ $k ] = isset( $_GET[ $k ] ) ? absint( $_GET[ $k ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			$text = sprintf(
				/* translators: 1: added, 2: updated, 3: already subscribed, 4: invalid, 5: skipped. */
				__( 'Imported: %1$d added, %2$d updated, %3$d already subscribed, %4$d invalid, %5$d skipped (not active in the file).', 'simplest-email-subscribe-and-notify' ),
				$n['added'],
				$n['updated'],
				$n['existing'],
				$n['invalid'],
				$n['skipped']
			);
			return '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p><p>' . esc_html__( 'Imported subscribers are active immediately and receive no confirmation email.', 'simplest-email-subscribe-and-notify' ) . '</p></div>';
		}
		if ( ! isset( $map[ $key ] ) ) {
			return '';
		}
		return '<div class="notice notice-' . esc_attr( $map[ $key ][0] ) . ' is-dismissible"><p>' . esc_html( $map[ $key ][1] ) . '</p></div>';
	}

	/**
	 * Render the edit screen, built from the manage page's fields.
	 *
	 * @param int $id Subscriber ID.
	 * @return void
	 */
	private static function render_edit( int $id ): void {
		$sub  = Sesan_Subscribers::find( $id );
		$list = admin_url( 'admin.php?page=' . self::SLUG );
		echo '<div class="wrap sesan-edit"><h1 class="wp-heading-inline">' . esc_html__( 'Edit subscriber', 'simplest-email-subscribe-and-notify' ) . '</h1><hr class="wp-header-end" />';
		if ( ! $sub ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That subscriber no longer exists.', 'simplest-email-subscribe-and-notify' ) . '</p></div>';
			echo '<p><a href="' . esc_url( $list ) . '">' . esc_html__( 'Back to subscribers', 'simplest-email-subscribe-and-notify' ) . '</a></p></div>';
			return;
		}
		echo self::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice_html().
		echo '<style>.sesan-edit form label{display:block;font-weight:600}.sesan-edit form input[type=text],.sesan-edit form input[type=email]{width:25em;max-width:100%}</style>';
		echo '<p>' . esc_html__( 'Status:', 'simplest-email-subscribe-and-notify' ) . ' <strong>' . esc_html( self::status_label( $sub ) ) . '</strong> &middot; '
			. esc_html__( 'Subscribed:', 'simplest-email-subscribe-and-notify' ) . ' ' . esc_html( self::subscribed_at( $sub ) ) . '</p>';
		echo '<p>' . esc_html__( 'Saved changes apply at once: no confirmation email is sent, even for a new address. Changing the address stops links in earlier emails from working.', 'simplest-email-subscribe-and-notify' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="sesan_edit_subscriber" /><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '" />';
		wp_nonce_field( 'sesan_edit_subscriber_' . $id );
		echo Sesan_Pages::field( 'email', 'email', __( 'Email address', 'simplest-email-subscribe-and-notify' ), (string) $sub->email, 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in field().
		echo Sesan_Pages::name_fields( $sub, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in field().
		echo '<p>';
		submit_button( __( 'Save changes', 'simplest-email-subscribe-and-notify' ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( $list ) . '">' . esc_html__( 'Cancel', 'simplest-email-subscribe-and-notify' ) . '</a></p></form>';
		echo '<p>' . self::delete_link( $id, __( 'Delete subscriber', 'simplest-email-subscribe-and-notify' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in delete_link().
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
		if ( isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
			self::render_edit( absint( $_GET['edit'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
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

		echo '<h2>' . esc_html__( 'Import subscribers', 'simplest-email-subscribe-and-notify' ) . '</h2>';
		echo '<p>' . esc_html__( 'Upload a .csv file (up to 2 MB) with a header row. Recognised columns: email, first name, last name, or a single name column. Imported subscribers are active immediately and receive no confirmation email.', 'simplest-email-subscribe-and-notify' ) . '</p>';
		echo '<p>' . esc_html__( 'If the file has a status column, only rows marked active, subscribed or confirmed are imported; unsubscribed, bounced and unconfirmed people are skipped.', 'simplest-email-subscribe-and-notify' ) . ' '
			. esc_html__( 'Existing subscribers keep their status; only missing names are filled in. Save the file as UTF-8 if you can.', 'simplest-email-subscribe-and-notify' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="sesan_import" />';
		wp_nonce_field( 'sesan_import' );
		echo '<p><label for="sesan_import_csv" class="screen-reader-text">' . esc_html__( 'CSV file', 'simplest-email-subscribe-and-notify' ) . '</label>';
		echo '<input type="file" id="sesan_import_csv" name="csv" accept=".csv,text/csv" required /> ';
		submit_button( __( 'Import CSV', 'simplest-email-subscribe-and-notify' ), 'secondary', 'submit', false );
		echo '</p></form>';
		$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=sesan_export' ), 'sesan_export' );
		echo '<p><a class="button" href="' . esc_url( $export_url ) . '">' . esc_html__( 'Export CSV', 'simplest-email-subscribe-and-notify' ) . '</a></p>';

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

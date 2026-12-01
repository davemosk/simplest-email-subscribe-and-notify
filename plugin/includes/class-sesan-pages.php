<?php
/**
 * Front-end confirm, manage, change-email and unsubscribe pages.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles requests carrying a signed subscriber link. The signature is the
 * only authorisation, so there are no nonces. Only POST mutates.
 */
class Sesan_Pages {

	const QUERY_VARS = array( 'sesan_action', 'sesan_sid', 'sesan_p', 'sesan_exp', 'sesan_sig' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle' ), 1 );
	}

	/**
	 * Add the plugin's query vars.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function query_vars( $vars ): array {
		return array_merge( (array) $vars, self::QUERY_VARS );
	}

	/**
	 * Handle a request if it carries a sesan_action.
	 *
	 * @return void
	 */
	public static function maybe_handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- The HMAC signature is the authorisation.
		if ( ! isset( $_GET['sesan_action'] ) ) {
			return;
		}
		$query  = (array) wp_unslash( $_GET );
		$post   = (array) wp_unslash( $_POST );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:enable WordPress.Security.NonceVerification

		$page   = self::dispatch( $method, $query, $post );
		$title  = $page['title'];
		$body   = $page['body'];
		$status = $page['status'];
		if ( ! empty( $page['autosubmit'] ) ) {
			wp_register_script( 'sesan-confirm', SESAN_URL . 'assets/confirm.js', array(), SESAN_VERSION, true );
		}
		$autosubmit = ! empty( $page['autosubmit'] );

		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex' );
			// The URL carries a signature: don't leak it, and don't allow framing.
			header( 'Referrer-Policy: no-referrer' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Frame-Options: DENY' );
			status_header( $status );
		}
		include SESAN_DIR . 'templates/page.php';

		if ( apply_filters( 'sesan_exit_after_page', true ) ) {
			exit;
		}
	}

	/**
	 * Route a request. Pure apart from DB and mail access.
	 *
	 * @param string $method HTTP method. Only POST mutates.
	 * @param array  $query  Signed link args from the URL.
	 * @param array  $post   Form body.
	 * @return array{title:string,body:string,status:int}
	 */
	public static function dispatch( string $method, array $query, array $post ): array {
		$sub = Sesan_Links::verify( $query );
		if ( ! $sub ) {
			return self::invalid();
		}
		$action  = (string) $query['sesan_action'];
		$payload = isset( $query['sesan_p'] ) && is_scalar( $query['sesan_p'] ) ? (string) $query['sesan_p'] : '';
		$is_post = 'POST' === strtoupper( $method );
		$url     = self::signed_url( $query, $payload );

		switch ( $action ) {
			case 'confirm':
				return $is_post ? self::do_confirm( $sub ) : self::view_confirm( $url, $sub );
			case 'unsubscribe':
				if ( $is_post ) {
					return self::do_unsubscribe( $sub );
				}
				return self::view_unsubscribe( $url );
			case 'manage':
				if ( $is_post ) {
					$op = isset( $post['op'] ) && is_scalar( $post['op'] ) ? (string) $post['op'] : '';
					if ( 'unsubscribe' === $op ) {
						return self::do_unsubscribe( $sub );
					}
					if ( 'name' === $op ) {
						return self::do_name(
							$sub,
							isset( $post['first_name'] ) && is_scalar( $post['first_name'] ) ? (string) $post['first_name'] : '',
							isset( $post['last_name'] ) && is_scalar( $post['last_name'] ) ? (string) $post['last_name'] : null
						);
					}
					if ( 'change' === $op ) {
						return self::do_request_change( $sub, $url, isset( $post['new_email'] ) && is_scalar( $post['new_email'] ) ? (string) $post['new_email'] : '' );
					}
				}
				return self::view_manage( $sub, $url );
			case 'change':
				return $is_post ? self::do_change( $sub, $payload ) : self::view_change( $url, $payload );
		}
		return self::invalid();
	}

	/**
	 * Rebuild the received signed URL (without re-signing).
	 *
	 * @param array  $query   Verified args.
	 * @param string $payload Payload.
	 * @return string
	 */
	private static function signed_url( array $query, string $payload ): string {
		return add_query_arg(
			array(
				'sesan_action' => (string) $query['sesan_action'],
				'sesan_sid'    => (int) $query['sesan_sid'],
				'sesan_p'      => rawurlencode( $payload ),
				'sesan_exp'    => (int) $query['sesan_exp'],
				'sesan_sig'    => (string) $query['sesan_sig'],
			),
			home_url( '/' )
		);
	}

	/**
	 * Build a page array.
	 *
	 * @param string $title      Plain title.
	 * @param string $body       Safe HTML.
	 * @param int    $status     HTTP status.
	 * @param bool   $autosubmit Load the script that submits the page's marked form.
	 * @return array
	 */
	private static function page( string $title, string $body, int $status = 200, bool $autosubmit = false ): array {
		return array(
			'title'      => $title,
			'body'       => $body,
			'status'     => $status,
			'autosubmit' => $autosubmit,
		);
	}

	/**
	 * A one-button POST form to the signed URL.
	 *
	 * @param string $url    Signed URL.
	 * @param string $label  Button label.
	 * @param string $op     Optional op field.
	 * @param string $before Safe HTML before the button.
	 * @return string
	 */
	private static function form( string $url, string $label, string $op = '', string $before = '' ): string {
		$hidden = '' === $op ? '' : '<input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		return '<form method="post" action="' . esc_url( $url ) . '">' . $hidden . $before . '<button type="submit">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * A labelled input in a paragraph. Shared with the admin edit screen.
	 *
	 * @param string $type         Input type: text or email.
	 * @param string $name         Field name; the id is sesan-{name}.
	 * @param string $label        Plain label.
	 * @param string $value        Current value.
	 * @param string $autocomplete Autocomplete token.
	 * @return string
	 */
	public static function field( string $type, string $name, string $label, string $value, string $autocomplete ): string {
		$id = 'sesan-' . str_replace( '_', '-', $name );
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"'
			. ( 'email' === $type ? ' required' : ' maxlength="100"' )
			. ' autocomplete="' . esc_attr( $autocomplete ) . '" value="' . esc_attr( $value ) . '"></p>';
	}

	/**
	 * First and last name fields for a subscriber. Shared with the admin edit screen.
	 *
	 * @param object $sub       Subscriber.
	 * @param bool   $show_last Always show the last name. Otherwise it is shown when
	 *                          the site collects it, or when one is stored (so it can be seen and cleared).
	 * @return string
	 */
	public static function name_fields( object $sub, bool $show_last = false ): string {
		$html = self::field( 'text', 'first_name', __( 'First name', 'simplest-email-subscribe-and-notify' ), (string) $sub->first_name, 'given-name' );
		if ( $show_last || Sesan_Settings::get( 'ask_last_name' ) || '' !== (string) ( $sub->last_name ?? '' ) ) {
			$html .= self::field( 'text', 'last_name', __( 'Last name', 'simplest-email-subscribe-and-notify' ), (string) ( $sub->last_name ?? '' ), 'family-name' );
		}
		return $html;
	}

	/**
	 * Generic invalid-link page.
	 *
	 * @return array
	 */
	private static function invalid(): array {
		$title = __( 'Link not valid', 'simplest-email-subscribe-and-notify' );
		$body  = '<p>' . esc_html__( 'This link is invalid or has expired.', 'simplest-email-subscribe-and-notify' ) . '</p>'
			. '<p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Go to the home page', 'simplest-email-subscribe-and-notify' ) . '</a></p>';
		return self::page( $title, $body, 400 );
	}

	/**
	 * Escaped site name.
	 *
	 * @return string
	 */
	private static function site(): string {
		return esc_html( (string) get_bloginfo( 'name' ) );
	}

	/**
	 * Confirm page (GET).
	 *
	 * @param string $url Signed URL.
	 * @param object $sub Subscriber.
	 * @return array
	 */
	private static function view_confirm( string $url, object $sub ): array {
		if ( 'active' === $sub->status ) {
			// Showing a page for a valid link changes nothing, so this is safe for scanners too.
			/* translators: %s: site name (already escaped). */
			$msg = sprintf( esc_html__( "You're already subscribed to %s.", 'simplest-email-subscribe-and-notify' ), self::site() );
			return self::page( __( 'Already subscribed', 'simplest-email-subscribe-and-notify' ), '<p>' . $msg . '</p>' );
		}
		$title = __( 'Confirm subscription', 'simplest-email-subscribe-and-notify' );
		// Loading this page never confirms (mail scanners open links). A small
		// script submits the form for a real browser, so people don't need to
		// click; without JavaScript the button still works.
		$body = '<p data-sesan-confirming="' . esc_attr__( 'Confirming your subscription…', 'simplest-email-subscribe-and-notify' ) . '">'
			. esc_html__( 'Please confirm your subscription.', 'simplest-email-subscribe-and-notify' ) . '</p>'
			. '<form method="post" action="' . esc_url( $url ) . '" data-sesan-autosubmit="1"><button type="submit">' . esc_html( $title ) . '</button></form>';
		return self::page( $title, $body, 200, true );
	}

	/**
	 * Confirm (POST).
	 *
	 * @param object $sub Subscriber.
	 * @return array
	 */
	private static function do_confirm( object $sub ): array {
		// A replayed link shows the same page without rewriting confirmed_at.
		if ( 'pending' === $sub->status && Sesan_Subscribers::activate( (int) $sub->id ) ) {
			/**
			 * A subscriber confirmed (pending to active) through their own link.
			 *
			 * @param object $sub Subscriber row as it was before activation.
			 */
			do_action( 'sesan_subscriber_confirmed', $sub );
		}
		/* translators: %s: site name (already escaped). */
		$msg = sprintf( esc_html__( "You're subscribed to %s.", 'simplest-email-subscribe-and-notify' ), self::site() );
		return self::page( __( 'Subscribed', 'simplest-email-subscribe-and-notify' ), '<p>' . $msg . '</p>' );
	}

	/**
	 * Unsubscribe page (GET).
	 *
	 * @param string $url Signed URL.
	 * @return array
	 */
	private static function view_unsubscribe( string $url ): array {
		$title = __( 'Unsubscribe', 'simplest-email-subscribe-and-notify' );
		return self::page( $title, self::form( $url, $title ) );
	}

	/**
	 * Unsubscribe (POST). RFC 8058 one-click posts are identical: 200 and a short body.
	 *
	 * @param object $sub Subscriber.
	 * @return array
	 */
	private static function do_unsubscribe( object $sub ): array {
		/**
		 * A subscriber unsubscribed through their own link (page or one-click).
		 * Fires before the row is deleted. Admin deletions don't fire it.
		 *
		 * @param object $sub Subscriber row.
		 */
		do_action( 'sesan_subscriber_unsubscribed', $sub );
		Sesan_Subscribers::delete( (int) $sub->id );
		return self::page( __( 'Unsubscribed', 'simplest-email-subscribe-and-notify' ), '<p>' . esc_html__( "You've been unsubscribed.", 'simplest-email-subscribe-and-notify' ) . '</p>' );
	}

	/**
	 * Manage page.
	 *
	 * @param object $sub     Subscriber.
	 * @param string $url     Signed URL.
	 * @param string $message Optional safe HTML message shown first.
	 * @param int    $status  HTTP status.
	 * @return array
	 */
	private static function view_manage( object $sub, string $url, string $message = '', int $status = 200 ): array {
		$body  = $message;
		$body .= '<p>' . sprintf(
			/* translators: %s: email address (already escaped). */
			esc_html__( 'Subscribed address: %s', 'simplest-email-subscribe-and-notify' ),
			'<strong>' . esc_html( $sub->email ) . '</strong>'
		) . '</p>';
		$body .= self::form( $url, __( 'Unsubscribe', 'simplest-email-subscribe-and-notify' ), 'unsubscribe' );
		$body .= '<h2>' . esc_html__( 'Your name', 'simplest-email-subscribe-and-notify' ) . '</h2>';
		$body .= self::form( $url, __( 'Save name', 'simplest-email-subscribe-and-notify' ), 'name', self::name_fields( $sub ) );
		$body .= '<h2>' . esc_html__( 'Change email', 'simplest-email-subscribe-and-notify' ) . '</h2>';
		$field = self::field( 'email', 'new_email', __( 'New email address', 'simplest-email-subscribe-and-notify' ), '', 'email' );
		$body .= self::form( $url, __( 'Change email', 'simplest-email-subscribe-and-notify' ), 'change', $field );
		return self::page( __( 'Manage subscription', 'simplest-email-subscribe-and-notify' ), $body, $status );
	}

	/**
	 * Update the first name (POST from manage). An empty value clears it.
	 *
	 * @param object      $sub      Subscriber.
	 * @param string      $raw      Submitted first name.
	 * @param string|null $raw_last Submitted last name, or null when the form had no last-name field.
	 * @return array
	 */
	private static function do_name( object $sub, string $raw, ?string $raw_last = null ): array {
		Sesan_Subscribers::set_names(
			(int) $sub->id,
			Sesan_Subscribers::normalize_name( $raw ),
			null === $raw_last ? null : Sesan_Subscribers::normalize_name( $raw_last )
		);
		return self::page(
			__( 'Name updated', 'simplest-email-subscribe-and-notify' ),
			'<p>' . esc_html__( 'Your name has been updated.', 'simplest-email-subscribe-and-notify' ) . '</p>'
		);
	}

	/**
	 * Request an address change (POST from manage).
	 *
	 * @param object $sub  Subscriber.
	 * @param string $url  Signed URL.
	 * @param string $raw  Submitted address.
	 * @return array
	 */
	private static function do_request_change( object $sub, string $url, string $raw ): array {
		$new_email = Sesan_Subscribers::normalize_email( $raw );
		if ( '' === $new_email ) {
			$msg = '<p>' . esc_html__( 'Please enter a valid email address.', 'simplest-email-subscribe-and-notify' ) . '</p>';
			return self::view_manage( $sub, $url, $msg );
		}
		$generic = '<p>' . esc_html__( 'Check your new inbox to confirm the change.', 'simplest-email-subscribe-and-notify' ) . '</p>';
		$title   = __( 'Check your inbox', 'simplest-email-subscribe-and-notify' );

		if ( ! Sesan_Guard::allow( 'change', (string) (int) $sub->id, 3, DAY_IN_SECONDS ) ) {
			return self::page( $title, $generic );
		}
		if ( $new_email === $sub->email || Sesan_Subscribers::find_by_email( $new_email ) ) {
			return self::page( $title, $generic );
		}
		Sesan_Mailer::schedule_change_confirmation( $sub, $new_email );
		return self::page( $title, $generic );
	}

	/**
	 * Change confirmation page (GET).
	 *
	 * @param string $url Signed URL.
	 * @param string $new_email New address from the signed payload.
	 * @return array
	 */
	private static function view_change( string $url, string $new_email ): array {
		/* translators: %s: new email address. */
		$label = sprintf( __( 'Confirm new address %s', 'simplest-email-subscribe-and-notify' ), $new_email );
		$body  = '<p>' . esc_html( $label ) . '</p>' . self::form( $url, __( 'Confirm new address', 'simplest-email-subscribe-and-notify' ) );
		return self::page( __( 'Confirm new address', 'simplest-email-subscribe-and-notify' ), $body );
	}

	/**
	 * Change the address (POST).
	 *
	 * @param object $sub Subscriber.
	 * @param string $new_email New address from the signed payload.
	 * @return array
	 */
	private static function do_change( object $sub, string $new_email ): array {
		if ( ! Sesan_Subscribers::change_email( (int) $sub->id, $new_email ) ) {
			return self::invalid();
		}
		return self::page(
			__( 'Email updated', 'simplest-email-subscribe-and-notify' ),
			'<p>' . esc_html__( 'Your email address has been updated.', 'simplest-email-subscribe-and-notify' ) . '</p>'
		);
	}
}

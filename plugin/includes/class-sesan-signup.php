<?php
/**
 * Signup form, form-token REST route and submission handling.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public subscribe entry point.
 */
class Sesan_Signup {

	/**
	 * Count of forms rendered in this request, for unique ids.
	 *
	 * @var int
	 */
	private static $instance = 0;

	/**
	 * Register shortcode, block, REST route and admin-post handlers.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( 'sesan_subscribe', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'admin_post_sesan_subscribe', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_post_nopriv_sesan_subscribe', array( __CLASS__, 'handle_post' ) );
	}

	/**
	 * Register the subscribe block.
	 *
	 * @return void
	 */
	public static function register_block(): void {
		wp_register_script(
			'sesan-subscribe-editor',
			SESAN_URL . 'blocks/subscribe/editor.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-server-side-render', 'wp-i18n' ),
			SESAN_VERSION,
			true
		);
		register_block_type( SESAN_DIR . 'blocks/subscribe' );
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts = array() ): string {
		return self::render_form( is_array( $atts ) ? $atts : array() );
	}

	/**
	 * Register the public form-token route.
	 *
	 * @return void
	 */
	public static function register_route(): void {
		register_rest_route(
			'sesan/v1',
			'/form-token',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_token' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Return a fresh timing token, never cached.
	 *
	 * @return WP_REST_Response
	 */
	public static function rest_token(): WP_REST_Response {
		$response = new WP_REST_Response( array( 'token' => Sesan_Guard::issue_time_token() ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Current request URL: home scheme, host and port plus the request URI.
	 *
	 * @return string
	 */
	private static function current_url(): string {
		$home = wp_parse_url( home_url( '/' ) );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '/';
		if ( '' === $uri || '/' !== $uri[0] ) {
			$uri = '/';
		}
		$base = ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return remove_query_arg( 'sesan_subscribed', $base . $uri );
	}

	/**
	 * Render the signup form.
	 *
	 * @param array $atts Unused for now.
	 * @return string
	 */
	public static function render_form( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Reserved for shortcode attributes.
		++self::$instance;
		$id        = 'sesan-email-' . self::$instance;
		$name_id   = 'sesan-first-name-' . self::$instance;
		$last_id   = 'sesan-last-name-' . self::$instance;
		$turnstile = Sesan_Guard::turnstile_enabled();

		wp_enqueue_script( 'sesan-signup', SESAN_URL . 'assets/signup.js', array(), SESAN_VERSION, array( 'strategy' => 'defer' ) );
		if ( ! wp_style_is( 'sesan-signup', 'registered' ) ) {
			// Unstyled buttons use the browser's small default font. :where() keeps
			// this at zero specificity, so the theme's own button styles win.
			wp_register_style( 'sesan-signup', false, array(), SESAN_VERSION );
			wp_add_inline_style( 'sesan-signup', ':where(.sesan-subscribe) button{font:inherit}' );
		}
		wp_enqueue_style( 'sesan-signup' );
		if ( $turnstile ) {
			wp_enqueue_script( 'sesan-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'strategy' => 'async' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Optional Turnstile widget must load from Cloudflare (disclosed in readme.txt).
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag.
		$flag    = isset( $_GET['sesan_subscribed'] ) && is_string( $_GET['sesan_subscribed'] ) ? sanitize_text_field( wp_unslash( $_GET['sesan_subscribed'] ) ) : '';
		$message = '';
		if ( '1' === $flag ) {
			$message = __( 'Check your inbox to confirm your subscription.', 'simplest-email-subscribe-and-notify' );
		} elseif ( 'invalid' === $flag ) {
			$message = __( 'Please enter a valid email address.', 'simplest-email-subscribe-and-notify' );
		} elseif ( 'verify' === $flag ) {
			$message = __( 'Please complete the verification check and try again.', 'simplest-email-subscribe-and-notify' );
		}

		ob_start();
		?>
		<form class="sesan-subscribe" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sesan-token-url="<?php echo esc_url( rest_url( 'sesan/v1/form-token' ) ); ?>">
			<input type="hidden" name="action" value="sesan_subscribe" />
			<input type="hidden" name="redirect_to" value="<?php echo esc_url( self::current_url() ); ?>" />
			<input type="hidden" name="sesan_t" value="" />
			<?php if ( Sesan_Settings::get( 'ask_first_name' ) ) : ?>
				<p>
					<label for="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'First name (optional)', 'simplest-email-subscribe-and-notify' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $name_id ); ?>" name="first_name" maxlength="100" autocomplete="given-name" />
				</p>
			<?php endif; ?>
			<?php if ( Sesan_Settings::get( 'ask_last_name' ) ) : ?>
				<p>
					<label for="<?php echo esc_attr( $last_id ); ?>"><?php esc_html_e( 'Last name (optional)', 'simplest-email-subscribe-and-notify' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $last_id ); ?>" name="last_name" maxlength="100" autocomplete="family-name" />
				</p>
			<?php endif; ?>
			<p>
				<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Email address', 'simplest-email-subscribe-and-notify' ); ?></label>
				<input type="email" id="<?php echo esc_attr( $id ); ?>" name="email" required autocomplete="email" />
			</p>
			<div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
				<label for="<?php echo esc_attr( $id ); ?>-website"><?php esc_html_e( 'Leave this field empty', 'simplest-email-subscribe-and-notify' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $id ); ?>-website" name="website" value="" tabindex="-1" autocomplete="off" />
			</div>
			<?php if ( $turnstile ) : ?>
				<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( Sesan_Settings::get( 'turnstile_site_key' ) ); ?>" data-action="<?php echo esc_attr( Sesan_Guard::TURNSTILE_ACTION ); ?>" data-callback="sesanTurnstileDone" data-expired-callback="sesanTurnstileDone" data-error-callback="sesanTurnstileDone"></div>
			<?php endif; ?>
			<p><button type="submit" class="wp-element-button"<?php echo $turnstile ? ' disabled' : ''; ?>><?php esc_html_e( 'Subscribe', 'simplest-email-subscribe-and-notify' ); ?></button></p>
			<?php if ( '' !== $message ) : ?>
				<p class="sesan-message" role="status"><?php echo esc_html( $message ); ?></p>
			<?php endif; ?>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Core submission logic.
	 *
	 * @param array  $fields Unslashed submitted fields.
	 * @param string $ip     Client IP.
	 * @return string invalid|blocked|limited|unverified|created|resent|already|noop|capped
	 */
	public static function process( array $fields, string $ip ): string {
		$get   = static function ( string $key ) use ( $fields ): string {
			return isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ? $fields[ $key ] : '';
		};
		$email = Sesan_Subscribers::normalize_email( $get( 'email' ) );
		if ( '' === $email ) {
			return 'invalid';
		}
		if ( '' !== $get( 'website' ) || false === Sesan_Guard::check_time_token( $get( 'sesan_t' ) ) ) {
			return 'blocked';
		}
		// Count the attempt before Turnstile, so one IP can't make unlimited
		// (slow, outbound) verification calls by sending junk responses.
		if ( ! Sesan_Guard::allow( 'signup', Sesan_Guard::rate_key( $ip ), 5, HOUR_IN_SECONDS ) ) {
			return 'limited';
		}
		// Unlike the silent checks above, a failed Turnstile check is reported:
		// a real visitor can fix it, and the answer doesn't depend on the address.
		if ( Sesan_Guard::turnstile_enabled() && ! Sesan_Guard::verify_turnstile( $get( 'cf-turnstile-response' ), $ip ) ) {
			return 'unverified';
		}

		$first    = Sesan_Settings::get( 'ask_first_name' ) ? Sesan_Subscribers::normalize_name( $get( 'first_name' ) ) : '';
		$last     = Sesan_Settings::get( 'ask_last_name' ) ? Sesan_Subscribers::normalize_name( $get( 'last_name' ) ) : '';
		$existing = Sesan_Subscribers::find_by_email( $email );
		if ( null === $existing ) {
			// The first confirmation counts toward the address's daily limit too.
			Sesan_Guard::allow( 'confirm', $email, 3, DAY_IN_SECONDS );
			$sub = Sesan_Subscribers::create( $email, 'pending', $first, $last );
			if ( null === $sub ) {
				return 'noop';
			}
			Sesan_Mailer::schedule_confirmation( $sub );
			return 'created';
		}
		if ( 'pending' === $existing->status ) {
			if ( ! Sesan_Guard::allow( 'confirm', $email, 3, DAY_IN_SECONDS ) ) {
				return 'capped';
			}
			// Anyone can resubmit an address, so only fill in names that are
			// still empty; never overwrite what's stored. Once confirmed, the
			// subscriber can change their names on the manage page.
			$fill_first = '' !== $first && '' === (string) $existing->first_name;
			$fill_last  = '' !== $last && '' === (string) $existing->last_name;
			if ( $fill_first || $fill_last ) {
				Sesan_Subscribers::set_names( (int) $existing->id, $fill_first ? $first : null, $fill_last ? $last : null );
			}
			Sesan_Mailer::schedule_confirmation( $existing );
			return 'resent';
		}
		// Already subscribed: the form answers exactly as for anyone else (no
		// enumeration); only the address's owner learns, by email, that nothing changed.
		if ( ! Sesan_Guard::allow( 'confirm', $email, 3, DAY_IN_SECONDS ) ) {
			return 'capped';
		}
		Sesan_Mailer::schedule_already_subscribed( $existing );
		return 'already';
	}

	/**
	 * Handle the admin-post submission and redirect.
	 *
	 * @return void
	 */
	public static function handle_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public form; protected by honeypot, timing token, rate limits and Turnstile.
		$fields  = wp_unslash( $_POST );
		$outcome = self::process( is_array( $fields ) ? $fields : array(), Sesan_Guard::client_ip() );

		$redirect = isset( $fields['redirect_to'] ) && is_string( $fields['redirect_to'] ) ? $fields['redirect_to'] : '';
		$redirect = wp_validate_redirect( $redirect, home_url( '/' ) );
		$redirect = remove_query_arg( 'sesan_subscribed', $redirect );
		$flags    = array(
			'invalid'    => 'invalid',
			'unverified' => 'verify',
		);
		$redirect = add_query_arg( 'sesan_subscribed', $flags[ $outcome ] ?? '1', $redirect );

		wp_safe_redirect( $redirect );
		if ( apply_filters( 'sesan_exit_after_redirect', true ) ) {
			exit;
		}
	}
}

<?php
/**
 * Settings page: Settings > Subscribe and Notify.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin settings page, test email and SMTP warning.
 */
class Sesan_Admin_Settings {

	const SLUG = 'sesan-settings';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_sesan_test_email', array( __CLASS__, 'handle_test_email' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SESAN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the menu entry under Settings.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		add_options_page(
			__( 'Subscribe and Notify', 'simplest-email-subscribe-and-notify' ),
			__( 'Subscribe and Notify', 'simplest-email-subscribe-and-notify' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( array $links ): array {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'simplest-email-subscribe-and-notify' ) . '</a>' );
		return $links;
	}

	/**
	 * Whether a known SMTP plugin is active.
	 *
	 * @return bool
	 */
	public static function smtp_plugin_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = false;
		foreach ( array(
			'wp-mail-smtp/wp_mail_smtp.php',
			'wp-mail-smtp-pro/wp_mail_smtp.php',
			'fluent-smtp/fluent-smtp.php',
			'post-smtp/postman-smtp.php',
			'easy-wp-smtp/easy-wp-smtp.php',
		) as $plugin ) {
			if ( is_plugin_active( $plugin ) ) {
				$active = true;
				break;
			}
		}
		return (bool) apply_filters( 'sesan_smtp_plugin_active', $active );
	}

	/**
	 * Register the setting, sections and fields.
	 *
	 * @return void
	 */
	public static function register_settings(): void {
		register_setting(
			'sesan_settings',
			Sesan_Settings::OPTION,
			array( 'sanitize_callback' => array( 'Sesan_Settings', 'sanitize' ) )
		);

		add_settings_section( 'sesan_sending', __( 'Sending', 'simplest-email-subscribe-and-notify' ), '__return_null', self::SLUG );
		add_settings_field( 'batch_size', __( 'Emails per batch', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_batch_size' ), self::SLUG, 'sesan_sending', array( 'label_for' => 'sesan_batch_size' ) );

		add_settings_section( 'sesan_email', __( 'Email', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'section_email' ), self::SLUG );
		$text = array(
			'subject'        => array( __( 'Subject', 'simplest-email-subscribe-and-notify' ), false ),
			'greeting'       => array( __( 'Greeting', 'simplest-email-subscribe-and-notify' ), false ),
			'intro'          => array( __( 'Intro', 'simplest-email-subscribe-and-notify' ), true ),
			'button_label'   => array( __( 'Button label', 'simplest-email-subscribe-and-notify' ), false ),
			'signoff'        => array( __( 'Signoff', 'simplest-email-subscribe-and-notify' ), true ),
			'footer'         => array( __( 'Footer', 'simplest-email-subscribe-and-notify' ), true ),
			'postal_address' => array( __( 'Postal address', 'simplest-email-subscribe-and-notify' ), true ),
		);
		foreach ( $text as $key => $def ) {
			add_settings_field(
				$key,
				$def[0],
				array( __CLASS__, 'field_text' ),
				self::SLUG,
				'sesan_email',
				array(
					'key'       => $key,
					'multiline' => $def[1],
					'label_for' => 'sesan_' . $key,
				)
			);
			if ( 'intro' === $key ) {
				add_settings_field( 'post_body', __( 'Post body', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_post_body' ), self::SLUG, 'sesan_email' );
			}
		}

		add_settings_field( 'ask_first_name', __( 'Signup form', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_ask_first_name' ), self::SLUG, 'sesan_email' );

		add_settings_section( 'sesan_from', __( 'Sender', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'section_from' ), self::SLUG );
		add_settings_field( 'from_name', __( 'From name', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_from_name' ), self::SLUG, 'sesan_from', array( 'label_for' => 'sesan_from_name' ) );
		add_settings_field( 'from_email', __( 'From email', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_from_email' ), self::SLUG, 'sesan_from', array( 'label_for' => 'sesan_from_email' ) );
		add_settings_field( 'reply_to', __( 'Reply-To', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_reply_to' ), self::SLUG, 'sesan_from', array( 'label_for' => 'sesan_reply_to' ) );
		add_settings_field( 'alert_enabled', __( 'Subscriber alerts', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_alerts' ), self::SLUG, 'sesan_from' );

		add_settings_section( 'sesan_spam', __( 'Spam protection', 'simplest-email-subscribe-and-notify' ), '__return_null', self::SLUG );
		add_settings_field( 'ip_source', __( 'Where does your server get visitor IPs?', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_ip_source' ), self::SLUG, 'sesan_spam' );
		add_settings_field(
			'turnstile_site_key',
			__( 'Turnstile site key', 'simplest-email-subscribe-and-notify' ),
			array( __CLASS__, 'field_text' ),
			self::SLUG,
			'sesan_spam',
			array(
				'key'       => 'turnstile_site_key',
				'multiline' => false,
				'label_for' => 'sesan_turnstile_site_key',
			)
		);
		add_settings_field( 'turnstile_secret_key', __( 'Turnstile secret key', 'simplest-email-subscribe-and-notify' ), array( __CLASS__, 'field_secret' ), self::SLUG, 'sesan_spam', array( 'label_for' => 'sesan_turnstile_secret_key' ) );
	}

	/**
	 * Help under the Sender section title.
	 *
	 * @return void
	 */
	public static function section_from(): void {
		echo '<p class="description">' . esc_html__( 'Optional. Applies only to emails from this plugin. Leave empty to use your site\'s or SMTP plugin\'s defaults.', 'simplest-email-subscribe-and-notify' ) . '</p>';
	}

	/**
	 * Whether an email's domain is the site's domain, a subdomain of it, or a parent of it.
	 *
	 * @param string $email Address.
	 * @param string $host  Site host.
	 * @return bool
	 */
	public static function from_domain_matches( string $email, string $host ): bool {
		$at = strrpos( $email, '@' );
		if ( false === $at || '' === $host ) {
			return false;
		}
		$domain = strtolower( substr( $email, $at + 1 ) );
		$host   = strtolower( $host );
		$ends   = static function ( string $long, string $short ): bool {
			return $long === $short || str_ends_with( $long, '.' . $short );
		};
		return $ends( $host, $domain ) || $ends( $domain, $host );
	}

	/**
	 * Whether WP Mail SMTP forces its own From email or name.
	 *
	 * @param string $which from_email_force or from_name_force.
	 * @return bool
	 */
	private static function wp_mail_smtp_forces( string $which ): bool {
		$forced = false;
		// Ask WP Mail SMTP itself, so wp-config constants and network settings are
		// honoured; if it isn't active, a leftover option means nothing.
		if ( function_exists( 'wp_mail_smtp' ) ) {
			try {
				$forced = (bool) wp_mail_smtp()->get_options()->get( 'mail', $which );
			} catch ( \Throwable $e ) {
				$forced = false;
			}
		}
		/**
		 * Filter whether WP Mail SMTP forces its own From email or name.
		 *
		 * @param bool   $forced Detected value.
		 * @param string $which  from_email_force or from_name_force.
		 */
		return (bool) apply_filters( 'sesan_wp_mail_smtp_forces', $forced, $which );
	}

	/**
	 * Render an email input for a settings key.
	 *
	 * @param string $key Settings key.
	 * @return void
	 */
	private static function email_input( string $key ): void {
		printf(
			'<input type="email" class="regular-text" id="sesan_%1$s" name="%2$s[%1$s]" value="%3$s" />',
			esc_attr( $key ),
			esc_attr( Sesan_Settings::OPTION ),
			esc_attr( (string) Sesan_Settings::get( $key ) )
		);
	}

	/**
	 * From email field, with deliverability and override warnings.
	 *
	 * @return void
	 */
	public static function field_from_email(): void {
		self::email_input( 'from_email' );
		$email = (string) Sesan_Settings::get( 'from_email' );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' !== $email && ! self::from_domain_matches( $email, $host ) ) {
			echo '<p class="description"><strong>' . esc_html__( 'This address is not on your site\'s domain. Make sure your SMTP service is allowed to send for this domain, or emails may go to spam.', 'simplest-email-subscribe-and-notify' ) . '</strong></p>';
		}
		if ( '' !== $email && self::wp_mail_smtp_forces( 'from_email_force' ) ) {
			echo '<p class="description"><strong>' . esc_html__( 'WP Mail SMTP is set to force its own From email, so this field is overridden. Untick "Force From Email" in WP Mail SMTP to use it.', 'simplest-email-subscribe-and-notify' ) . '</strong></p>';
		}
	}

	/**
	 * From name field, with an override warning.
	 *
	 * @return void
	 */
	public static function field_from_name(): void {
		$name = (string) Sesan_Settings::get( 'from_name' );
		printf(
			'<input type="text" class="regular-text" id="sesan_from_name" name="%1$s[from_name]" value="%2$s" maxlength="100" />',
			esc_attr( Sesan_Settings::OPTION ),
			esc_attr( $name )
		);
		if ( '' !== $name && self::wp_mail_smtp_forces( 'from_name_force' ) ) {
			echo '<p class="description"><strong>' . esc_html__( 'WP Mail SMTP is set to force its own From name, so this field is overridden. Untick "Force From Name" in WP Mail SMTP to use it.', 'simplest-email-subscribe-and-notify' ) . '</strong></p>';
		}
	}

	/**
	 * Reply-To field.
	 *
	 * @return void
	 */
	public static function field_reply_to(): void {
		self::email_input( 'reply_to' );
		echo '<p class="description">' . esc_html__( 'Where replies to notification and confirmation emails go, for example a real inbox when the From address is a no-reply address.', 'simplest-email-subscribe-and-notify' ) . '</p>';
	}

	/**
	 * Subscriber-alert checkbox and address (empty = fallback, shown as the placeholder).
	 *
	 * @return void
	 */
	public static function field_alerts(): void {
		printf(
			'<p><input type="hidden" name="%1$s[alert_enabled]" value="0" /><label><input type="checkbox" name="%1$s[alert_enabled]" value="1"%2$s /> %3$s</label></p>',
			esc_attr( Sesan_Settings::OPTION ),
			checked( ! empty( Sesan_Settings::get( 'alert_enabled' ) ), true, false ),
			esc_html__( 'Email me when someone subscribes or unsubscribes', 'simplest-email-subscribe-and-notify' )
		);
		$saved    = (string) Sesan_Settings::get( 'alert_email' );
		$fallback = Sesan_Alerts::fallback();
		printf(
			'<p><label for="sesan_alert_email" class="screen-reader-text">%1$s</label><input type="email" class="regular-text" id="sesan_alert_email" name="%2$s[alert_email]" value="%3$s" placeholder="%4$s" /></p>',
			esc_html__( 'Send subscriber alerts to', 'simplest-email-subscribe-and-notify' ),
			esc_attr( Sesan_Settings::OPTION ),
			esc_attr( $saved ),
			esc_attr( $fallback )
		);
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: email address used when the field is empty. */
				__( 'Leave empty to use %s (your Reply-To, else From email, else the site\'s administration email). Alerts are sent when someone confirms a subscription or unsubscribes, not for your own imports, additions or deletions.', 'simplest-email-subscribe-and-notify' ),
				'' !== $fallback ? $fallback : __( 'no address', 'simplest-email-subscribe-and-notify' )
			)
		) . '</p>';
	}

	/**
	 * Placeholder help under the Email section title.
	 *
	 * @return void
	 */
	public static function section_email(): void {
		echo '<p class="description">' . esc_html__( 'Placeholders you can use:', 'simplest-email-subscribe-and-notify' ) . ' <code>{site_name}</code>, <code>{first_name}</code>, <code>{post_title}</code>, <code>{post_url}</code>, <code>{post_excerpt}</code>, <code>{manage_url}</code>, <code>{unsubscribe_url}</code></p>';
	}

	/**
	 * Batch size field.
	 *
	 * @return void
	 */
	public static function field_batch_size(): void {
		printf(
			'<input type="number" min="1" max="500" id="sesan_batch_size" name="%s[batch_size]" value="%d" class="small-text" />',
			esc_attr( Sesan_Settings::OPTION ),
			(int) Sesan_Settings::get( 'batch_size' )
		);
	}

	/**
	 * Text or textarea field.
	 *
	 * @param array $args Field args.
	 * @return void
	 */
	public static function field_text( array $args ): void {
		$key   = $args['key'];
		$name  = Sesan_Settings::OPTION . '[' . $key . ']';
		$value = (string) Sesan_Settings::get( $key );
		if ( $args['multiline'] ) {
			printf( '<textarea id="sesan_%1$s" name="%2$s" rows="3" class="large-text">%3$s</textarea>', esc_attr( $key ), esc_attr( $name ), esc_textarea( $value ) );
		} else {
			printf( '<input type="text" id="sesan_%1$s" name="%2$s" value="%3$s" class="regular-text" />', esc_attr( $key ), esc_attr( $name ), esc_attr( $value ) );
		}
		if ( 'signoff' === $key ) {
			echo '<p class="description">' . esc_html__( 'Optional. Shown below the button in post notification emails, for example "Ngā mihi" and your name on the next line. Leave empty for none.', 'simplest-email-subscribe-and-notify' ) . '</p>';
		}
		if ( 'greeting' === $key ) {
			echo '<p class="description">' . esc_html__( 'Use {first_name}. If a subscriber has no first name, it is left out: "Kia ora {first_name}" becomes "Kia ora".', 'simplest-email-subscribe-and-notify' ) . '</p>';
		}
	}

	/**
	 * How much of the post goes in the email.
	 *
	 * @return void
	 */
	public static function field_post_body(): void {
		$current = (string) Sesan_Settings::get( 'post_body' );
		$options = array(
			'excerpt' => __( 'Excerpt', 'simplest-email-subscribe-and-notify' ),
			'more'    => __( 'Everything up to the "More" block (or the excerpt if the post has none)', 'simplest-email-subscribe-and-notify' ),
			'full'    => __( 'Entire post', 'simplest-email-subscribe-and-notify' ),
		);
		echo '<fieldset>';
		foreach ( $options as $value => $label ) {
			printf(
				'<label><input type="radio" name="%1$s[post_body]" value="%2$s"%3$s /> %4$s</label><br />',
				esc_attr( Sesan_Settings::OPTION ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Shown between the intro and the button, as plain paragraphs: formatting, links and images are left out.', 'simplest-email-subscribe-and-notify' ) . '</p>';
	}

	/**
	 * Ask-for-name checkboxes. The hidden 0 makes an unchecked box save false.
	 *
	 * @return void
	 */
	public static function field_ask_first_name(): void {
		$boxes = array(
			'ask_first_name' => __( 'Ask for first name on the signup form', 'simplest-email-subscribe-and-notify' ),
			'ask_last_name'  => __( 'Ask for last name on the signup form', 'simplest-email-subscribe-and-notify' ),
		);
		foreach ( $boxes as $key => $label ) {
			printf(
				'<p><input type="hidden" name="%1$s[%2$s]" value="0" /><label><input type="checkbox" name="%1$s[%2$s]" value="1"%3$s /> %4$s</label></p>',
				esc_attr( Sesan_Settings::OPTION ),
				esc_attr( $key ),
				checked( ! empty( Sesan_Settings::get( $key ) ), true, false ),
				esc_html( $label )
			);
		}
	}

	/**
	 * Turnstile secret field. The stored value is never echoed.
	 *
	 * @return void
	 */
	public static function field_secret(): void {
		$stored = '' !== (string) Sesan_Settings::get( 'turnstile_secret_key' );
		printf(
			'<input type="password" id="sesan_turnstile_secret_key" name="%1$s[turnstile_secret_key]" value="" placeholder="%2$s" autocomplete="new-password" class="regular-text" />',
			esc_attr( Sesan_Settings::OPTION ),
			$stored ? esc_attr__( 'Saved — leave blank to keep', 'simplest-email-subscribe-and-notify' ) : ''
		);
		if ( $stored ) {
			printf(
				' <label><input type="checkbox" name="%s[turnstile_secret_clear]" value="1" /> %s</label>',
				esc_attr( Sesan_Settings::OPTION ),
				esc_html__( 'Clear', 'simplest-email-subscribe-and-notify' )
			);
		}
	}

	/**
	 * IP source radios, each with the IP it would give.
	 *
	 * @return void
	 */
	public static function field_ip_source(): void {
		$current  = (string) Sesan_Settings::get( 'ip_source' );
		$source   = Sesan_Guard::detected_source();
		$detected = array(
			'cloudflare'  => __( 'Automatic (recommended). Detected: Cloudflare', 'simplest-email-subscribe-and-notify' ),
			'local_proxy' => __( 'Automatic (recommended). Detected: a local proxy (see the note below)', 'simplest-email-subscribe-and-notify' ),
			'direct'      => __( 'Automatic (recommended). Detected: a direct connection', 'simplest-email-subscribe-and-notify' ),
		);
		$options  = array(
			'auto'       => $detected[ $source ],
			'direct'     => __( 'Directly from the connection', 'simplest-email-subscribe-and-notify' ),
			'cloudflare' => __( 'Behind Cloudflare', 'simplest-email-subscribe-and-notify' ),
			'proxy'      => __( 'Behind another proxy or load balancer', 'simplest-email-subscribe-and-notify' ),
		);
		if ( 'local_proxy' === $source ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Your server receives visitors through a local proxy, so Automatic sees every visitor as the proxy\'s address and they share one signup limit. If that proxy adds X-Forwarded-For, choose "Behind another proxy or load balancer" and check that the IP shown for it is yours.', 'simplest-email-subscribe-and-notify' ) . '</p></div>';
		}
		foreach ( $options as $value => $label ) {
			$ip = Sesan_Guard::client_ip_for( $value );
			printf(
				'<p><label><input type="radio" name="%1$s[ip_source]" value="%2$s"%3$s /> %4$s</label><br /><span class="description">%5$s <code>%6$s</code></span></p>',
				esc_attr( Sesan_Settings::OPTION ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label ),
				esc_html__( 'Your IP as seen with this setting:', 'simplest-email-subscribe-and-notify' ),
				esc_html( '' !== $ip ? $ip : __( 'unknown', 'simplest-email-subscribe-and-notify' ) )
			);
		}
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Subscribe and Notify', 'simplest-email-subscribe-and-notify' ) . '</h1>';

		if ( ! self::smtp_plugin_active() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( "No SMTP plugin detected. Emails will be sent with your server's default mail, which often lands in spam. Install an SMTP plugin such as WP Mail SMTP.", 'simplest-email-subscribe-and-notify' ) . '</p></div>';
		}

		$result = isset( $_GET['sesan_test'] ) ? sanitize_key( wp_unslash( $_GET['sesan_test'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Whitelisted display flag only.
		if ( 'sent' === $result ) {
			echo '<div class="notice notice-success"><p>' . esc_html(
				sprintf(
					/* translators: %s: email address. */
					__( 'Test email sent to %s.', 'simplest-email-subscribe-and-notify' ),
					wp_get_current_user()->user_email
				)
			) . '</p></div>';
		} elseif ( 'failed' === $result ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( "The test email could not be sent. Check your SMTP plugin's settings.", 'simplest-email-subscribe-and-notify' ) . '</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields( 'sesan_settings' );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Test email', 'simplest-email-subscribe-and-notify' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="sesan_test_email" />';
		wp_nonce_field( 'sesan_test_email' );
		submit_button( __( 'Send test email', 'simplest-email-subscribe-and-notify' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * Send a test email to the current user.
	 *
	 * @return void
	 */
	public static function handle_test_email(): void {
		check_admin_referer( 'sesan_test_email' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'simplest-email-subscribe-and-notify' ), '', array( 'response' => 403 ) );
		}
		$ok = Sesan_Mailer::send_test( wp_get_current_user()->user_email );
		wp_safe_redirect( add_query_arg( 'sesan_test', $ok ? 'sent' : 'failed', admin_url( 'options-general.php?page=' . self::SLUG ) ) );
		if ( apply_filters( 'sesan_exit_after_redirect', true ) ) {
			exit;
		}
	}
}

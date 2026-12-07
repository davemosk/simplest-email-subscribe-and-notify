<?php
/**
 * Renders and sends every email the plugin sends.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email rendering and sending.
 */
class Sesan_Mailer {

	/**
	 * Link colour for the small grey footer text.
	 */
	const FOOTER_LINK_STYLE = 'color:#666666;';

	/**
	 * Decode entities and strip tags from a title-like string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean( string $text ): string {
		return trim( wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * Split plain text into trimmed paragraphs. Blank lines separate
	 * paragraphs; single line breaks are kept inside one.
	 *
	 * @param string $text Plain text.
	 * @return string[]
	 */
	private static function paragraphs( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\n[ \t\x{00A0}]*\n/u', str_replace( array( "\r\n", "\r" ), "\n", $text ) ) as $chunk ) {
			$lines = array();
			foreach ( explode( "\n", $chunk ) as $line ) {
				$line = trim( preg_replace( '/[ \t\x{00A0}]+/u', ' ', $line ) );
				if ( '' !== $line ) {
					$lines[] = $line;
				}
			}
			if ( $lines ) {
				$out[] = implode( "\n", $lines );
			}
		}
		return $out;
	}

	/**
	 * Turn post content into plain paragraphs: block ends become paragraph
	 * breaks, <br> and list items become line breaks, everything else goes.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	private static function content_paragraphs( string $content ): array {
		$content = strip_shortcodes( $content );
		if ( ! has_blocks( $content ) ) {
			$content = wpautop( $content );
		}
		// Source whitespace means nothing in HTML; only tags make breaks.
		$content = preg_replace( '/\s+/u', ' ', $content );
		$content = preg_replace( '#<br\s*/?>|</li>|</tr>#i', "\n", $content );
		$content = preg_replace( '#</(p|h[1-6]|ul|ol|blockquote|div|figure|figcaption|pre|table|section|header|footer|details|summary)>|<hr[^>]*>#i', "\n\n", $content );
		$content = preg_replace( '#</t[dh]>#i', ' ', $content );
		$text    = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::paragraphs( $text );
	}

	/**
	 * The post body paragraphs for the "Post body" setting. Falls back to
	 * the excerpt when there is no More block or no text in the content.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $excerpt Plain-text excerpt.
	 * @return string[]
	 */
	public static function body_paragraphs( WP_Post $post, string $excerpt ): array {
		$mode    = (string) Sesan_Settings::get( 'post_body' );
		$content = (string) $post->post_content;
		$body    = array();
		if ( 'full' === $mode ) {
			$body = self::content_paragraphs( $content );
		} elseif ( 'more' === $mode && preg_match( '/<!--more(.*?)?-->/', $content ) ) {
			$body = self::content_paragraphs( get_extended( $content )['main'] );
		}
		return $body ? $body : self::paragraphs( $excerpt );
	}

	/**
	 * The site name and home URL, as placeholder values.
	 *
	 * @return array
	 */
	private static function site_vars(): array {
		return array(
			'site_name' => self::clean( (string) get_bloginfo( 'name' ) ),
			'site_url'  => home_url( '/' ),
		);
	}

	/**
	 * Raw placeholder values for a post and subscriber.
	 *
	 * @param WP_Post $post Post.
	 * @param object  $sub  Subscriber.
	 * @return array
	 */
	public static function placeholders( WP_Post $post, object $sub ): array {
		if ( '' !== trim( (string) $post->post_excerpt ) ) {
			$excerpt = self::clean( (string) $post->post_excerpt );
		} else {
			// Plain text from here on: the HTML part escapes it exactly once.
			$excerpt = html_entity_decode( wp_trim_words( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ), 55, '…' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$permalink = $post->ID ? get_permalink( $post ) : '';

		return array(
			'site_name'       => self::clean( (string) get_bloginfo( 'name' ) ),
			'site_url'        => home_url( '/' ),
			'first_name'      => (string) ( $sub->first_name ?? '' ),
			'post_title'      => self::clean( get_the_title( $post ) ),
			'post_url'        => $permalink ? $permalink : '#',
			'post_excerpt'    => $excerpt,
			'manage_url'      => Sesan_Links::url( 'manage', $sub ),
			'unsubscribe_url' => Sesan_Links::url( 'unsubscribe', $sub ),
		);
	}

	/**
	 * Build the greeting line as raw text. With no first name, {first_name}
	 * and any whitespace or commas just before it are dropped.
	 *
	 * @param string $template   Greeting template.
	 * @param string $first_name First name, or ''.
	 * @return string
	 */
	public static function render_greeting( string $template, string $first_name ): string {
		if ( '' === $first_name ) {
			$out = preg_replace( '/[\s,]*\{first_name\}/u', '', $template );
			return trim( (string) $out );
		}
		return trim( str_replace( '{first_name}', $first_name, $template ) );
	}

	/**
	 * Replace {tokens} in a template. Unknown tokens are left alone.
	 *
	 * In 'html', {site_name} links to site_url when both are set;
	 * 'html_nolink' is for text that is already inside a link.
	 *
	 * @param string $template   Template text.
	 * @param array  $vars       Raw values.
	 * @param string $context    'html', 'html_nolink' or 'text'.
	 * @param string $link_style Inline style for the site link, or ''.
	 * @return string
	 */
	public static function fill( string $template, array $vars, string $context, string $link_style = '' ): string {
		$html = 'text' !== $context;
		$link = 'html' === $context && '' !== (string) ( $vars['site_name'] ?? '' ) && '' !== (string) ( $vars['site_url'] ?? '' );
		if ( $html ) {
			$template = esc_html( $template );
		}
		$out = preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $m ) use ( $vars, $html, $link, $link_style ) {
				if ( ! array_key_exists( $m[1], $vars ) ) {
					return $m[0];
				}
				$value = (string) $vars[ $m[1] ];
				if ( ! $html ) {
					return $value;
				}
				if ( $link && 'site_name' === $m[1] ) {
					$style = '' !== $link_style ? ' style="' . esc_attr( $link_style ) . '"' : '';
					return '<a href="' . esc_url( (string) $vars['site_url'] ) . '"' . $style . '>' . esc_html( $value ) . '</a>';
				}
				return str_ends_with( $m[1], '_url' ) ? esc_url( $value ) : esc_html( $value );
			},
			$template
		);
		return $html ? nl2br( $out ) : $out;
	}

	/**
	 * Render the template file.
	 *
	 * @param array $args Template variables.
	 * @return string
	 */
	private static function template( array $args ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Template variables.
		extract( $args, EXTR_SKIP );
		ob_start();
		include SESAN_DIR . 'templates/email.php';
		return (string) ob_get_clean();
	}

	/**
	 * Build a one-line subject.
	 *
	 * @param string $template Subject template.
	 * @param array  $vars     Raw values.
	 * @return string
	 */
	private static function subject( string $template, array $vars ): string {
		return trim( preg_replace( '/\s*[\r\n]+\s*/', ' ', self::fill( $template, $vars, 'text' ) ) );
	}

	/**
	 * Render a notification from prepared placeholder values.
	 *
	 * @param array    $vars Placeholder values.
	 * @param string[] $body Post body paragraphs (plain text).
	 * @return array
	 */
	private static function render_vars( array $vars, array $body ): array {
		$intro   = (string) Sesan_Settings::get( 'intro' );
		$label   = (string) Sesan_Settings::get( 'button_label' );
		$signoff = (string) Sesan_Settings::get( 'signoff' );
		$footer  = (string) Sesan_Settings::get( 'footer' );
		$postal  = (string) Sesan_Settings::get( 'postal_address' );

		$greeting = self::render_greeting( (string) Sesan_Settings::get( 'greeting' ), $vars['first_name'] ?? '' );

		$body_html = '';
		foreach ( array_values( $body ) as $i => $para ) {
			$margin     = count( $body ) - 1 === $i ? '24px' : '16px';
			$body_html .= '<p style="margin:0 0 ' . $margin . ';">' . nl2br( esc_html( $para ) ) . "</p>\n";
		}

		$html = self::template(
			array(
				'greeting_html'       => esc_html( $greeting ),
				'intro_html'          => self::fill( $intro, $vars, 'html' ),
				'post_title_html'     => esc_html( $vars['post_title'] ),
				'body_html'           => $body_html,
				'button_url'          => $vars['post_url'],
				'button_label_html'   => self::fill( $label, $vars, 'html_nolink' ),
				'signoff_html'        => self::fill( trim( $signoff ), $vars, 'html' ),
				'footer_html'         => self::fill( $footer, $vars, 'html', self::FOOTER_LINK_STYLE ),
				'manage_url'          => $vars['manage_url'],
				'unsubscribe_url'     => $vars['unsubscribe_url'],
				'postal_address_html' => self::fill( $postal, $vars, 'html', self::FOOTER_LINK_STYLE ),
				'is_confirmation'     => false,
			)
		);

		$parts = array(
			$greeting,
			self::fill( $intro, $vars, 'text' ),
			$vars['post_title'],
			implode( "\n\n", $body ),
			self::fill( $label, $vars, 'text' ) . ': ' . $vars['post_url'],
			self::fill( trim( $signoff ), $vars, 'text' ),
			self::fill( $footer, $vars, 'text' ),
			__( 'Manage your subscription', 'simplest-email-subscribe-and-notify' ) . ': ' . $vars['manage_url'],
			__( 'Unsubscribe', 'simplest-email-subscribe-and-notify' ) . ': ' . $vars['unsubscribe_url'],
			self::fill( $postal, $vars, 'text' ),
		);
		$text  = implode( "\n\n", array_filter( $parts, static fn( $p ) => '' !== trim( $p ) ) );

		return array(
			'subject' => self::subject( (string) Sesan_Settings::get( 'subject' ), $vars ),
			'html'    => $html,
			'text'    => $text,
			'headers' => array(
				'Content-Type: text/html; charset=UTF-8',
				'List-Unsubscribe: <' . str_replace( array( "\r", "\n", '>' ), '', $vars['unsubscribe_url'] ) . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			),
		);
	}

	/**
	 * Render a notification email.
	 *
	 * @param WP_Post $post Post.
	 * @param object  $sub  Subscriber.
	 * @return array subject, html, text, headers.
	 */
	public static function render_notification( WP_Post $post, object $sub ): array {
		$vars = self::placeholders( $post, $sub );
		return self::render_vars( $vars, self::body_paragraphs( $post, $vars['post_excerpt'] ) );
	}

	/**
	 * The usable sendmail command for the given settings, or ''.
	 *
	 * @param string $path         The sendmail_path ini value.
	 * @param string $disabled     The disable_functions ini value.
	 * @param string $open_basedir The open_basedir ini value.
	 * @return string
	 */
	public static function detect_sendmail_path( string $path, string $disabled, string $open_basedir = '' ): string {
		$path = trim( $path );
		if ( '' === $path || ! function_exists( 'popen' ) ) {
			return '';
		}
		if ( in_array( 'popen', array_map( 'trim', explode( ',', $disabled ) ), true ) ) {
			return '';
		}
		$program = preg_split( '/\s+/', $path )[0];
		if ( '' !== trim( $open_basedir ) && ! self::inside_open_basedir( dirname( $program ), $open_basedir ) ) {
			// is_executable() would warn; the binary is out of reach anyway.
			return '';
		}
		return is_executable( $program ) ? $path : '';
	}

	/**
	 * Whether a directory is inside one of the open_basedir entries.
	 *
	 * @param string $dir          Absolute directory.
	 * @param string $open_basedir The open_basedir ini value.
	 * @return bool
	 */
	private static function inside_open_basedir( string $dir, string $open_basedir ): bool {
		$dir = rtrim( $dir, '/' ) . '/';
		foreach ( explode( PATH_SEPARATOR, $open_basedir ) as $base ) {
			$base = trim( $base );
			if ( '' !== $base && str_starts_with( $dir, rtrim( $base, '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send through sendmail_path instead of PHP mail(), which PHPMailer would
	 * otherwise RFC 2047-encode List-Unsubscribe for. Changes nothing when a
	 * plugin has already chosen SMTP or the environment can't do it.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer.
	 */
	public static function maybe_use_sendmail( PHPMailer\PHPMailer\PHPMailer $phpmailer ): void {
		if ( 'mail' !== $phpmailer->Mailer || ! apply_filters( 'sesan_use_sendmail', true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			return;
		}
		$path = (string) apply_filters(
			'sesan_sendmail_path',
			self::detect_sendmail_path( (string) ini_get( 'sendmail_path' ), (string) ini_get( 'disable_functions' ), (string) ini_get( 'open_basedir' ) )
		);
		if ( '' === $path ) {
			return;
		}
		$phpmailer->Mailer   = 'sendmail'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$phpmailer->Sendmail = $path; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
	}

	/**
	 * Send via wp_mail with a plain-text alternative.
	 *
	 * @param string $to      Recipient.
	 * @param array  $message subject, html, text, headers.
	 * @return true|string True, or the failure message.
	 */
	private static function deliver( string $to, array $message ) {
		$error   = '';
		$init    = static function ( $phpmailer ) use ( $message ) {
			$phpmailer->AltBody = $message['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			self::maybe_use_sendmail( $phpmailer );
		};
		$failed  = static function ( $wp_error ) use ( &$error ) {
			$error = $wp_error->get_error_message();
		};
		$headers = $message['headers'];
		// Re-checked here as well as on save: values written straight to the option bypass sanitize().
		$from_email = (string) Sesan_Settings::get( 'from_email' );
		$from_email = is_email( $from_email ) ? $from_email : '';
		$from_name  = trim( str_replace( array( "\r", "\n" ), ' ', (string) Sesan_Settings::get( 'from_name' ) ) );
		$reply_to   = (string) Sesan_Settings::get( 'reply_to' );
		$reply_to   = is_email( $reply_to ) ? $reply_to : '';
		if ( '' !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}
		// Applied only around this plugin's own wp_mail() call. Priority 20 so the
		// plugin's choice wins over plain defaults; an SMTP plugin that "forces"
		// its From hooks later still wins, which the settings page points out.
		$set_email = static function ( $email ) use ( $from_email ) {
			return '' !== $from_email ? $from_email : $email;
		};
		$set_name  = static function ( $name ) use ( $from_name ) {
			return '' !== $from_name ? $from_name : $name;
		};

		add_action( 'phpmailer_init', $init );
		add_action( 'wp_mail_failed', $failed );
		add_filter( 'wp_mail_from', $set_email, 20 );
		add_filter( 'wp_mail_from_name', $set_name, 20 );
		try {
			$ok = wp_mail( $to, $message['subject'], $message['html'], $headers );
		} finally {
			remove_action( 'phpmailer_init', $init );
			remove_action( 'wp_mail_failed', $failed );
			remove_filter( 'wp_mail_from', $set_email, 20 );
			remove_filter( 'wp_mail_from_name', $set_name, 20 );
		}
		if ( $ok ) {
			return true;
		}
		return '' !== $error ? $error : __( 'The email could not be sent.', 'simplest-email-subscribe-and-notify' );
	}

	/**
	 * Send a notification.
	 *
	 * @param WP_Post $post Post.
	 * @param object  $sub  Subscriber.
	 * @return true|string True, or an error message.
	 */
	public static function send_notification( WP_Post $post, object $sub ) {
		return self::deliver( $sub->email, self::render_notification( $post, $sub ) );
	}

	/**
	 * Send a confirmation-style email.
	 *
	 * @param string $to       Recipient.
	 * @param string $subject  Subject.
	 * @param string $intro    Intro text; {site_name} becomes the linked site name.
	 * @param string $label    Button label.
	 * @param string $link     Button link.
	 * @param string $first_name Subscriber first name, or ''.
	 * @return bool
	 */
	private static function send_confirmation_email( string $to, string $subject, string $intro, string $label, string $link, string $first_name = '' ): bool {
		$greeting = self::render_greeting( (string) Sesan_Settings::get( 'greeting' ), $first_name );
		$site     = self::site_vars();
		$html     = self::template(
			array(
				'greeting_html'       => esc_html( $greeting ),
				'intro_html'          => self::fill( $intro, $site, 'html' ),
				'post_title_html'     => '',
				'body_html'           => '',
				'button_url'          => $link,
				'button_label_html'   => esc_html( $label ),
				'footer_html'         => '',
				'manage_url'          => '',
				'unsubscribe_url'     => '',
				'postal_address_html' => self::fill( (string) Sesan_Settings::get( 'postal_address' ), array(), 'html' ),
				'is_confirmation'     => true,
			)
		);
		$text     = ( '' !== $greeting ? $greeting . "\n\n" : '' ) . self::fill( $intro, $site, 'text' ) . "\n\n" . $label . ': ' . $link . "\n\n"
			. __( "If you didn't request this, ignore this email — you won't be subscribed.", 'simplest-email-subscribe-and-notify' );

		return true === self::deliver(
			$to,
			array(
				'subject' => trim( preg_replace( '/\s*[\r\n]+\s*/', ' ', $subject ) ),
				'html'    => $html,
				'text'    => $text,
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			)
		);
	}

	/**
	 * Send the signup confirmation.
	 *
	 * @param object $sub Subscriber.
	 * @return bool
	 */
	public static function send_confirmation( object $sub ): bool {
		$site = self::clean( (string) get_bloginfo( 'name' ) );
		return self::send_confirmation_email(
			$sub->email,
			/* translators: %s: site name. */
			sprintf( __( 'Confirm your subscription to %s', 'simplest-email-subscribe-and-notify' ), $site ),
			/* translators: %s: site name. */
			sprintf( __( 'Please confirm your subscription to %s.', 'simplest-email-subscribe-and-notify' ), '{site_name}' ),
			__( 'Confirm subscription', 'simplest-email-subscribe-and-notify' ),
			Sesan_Links::url( 'confirm', $sub ),
			'' // A name typed at signup is unverified until the person confirms.
		);
	}

	/**
	 * Send the change-of-address confirmation to the new address.
	 *
	 * @param object $sub       Subscriber.
	 * @param string $new_email New address.
	 * @return bool
	 */
	public static function send_change_confirmation( object $sub, string $new_email ): bool {
		$site = self::clean( (string) get_bloginfo( 'name' ) );
		return self::send_confirmation_email(
			$new_email,
			/* translators: %s: site name. */
			sprintf( __( 'Confirm your new email address for %s', 'simplest-email-subscribe-and-notify' ), $site ),
			/* translators: %s: site name. */
			sprintf( __( 'Please confirm this as your new email address for %s.', 'simplest-email-subscribe-and-notify' ), '{site_name}' ),
			__( 'Confirm new address', 'simplest-email-subscribe-and-notify' ),
			Sesan_Links::url( 'change', $sub, $new_email ),
			(string) ( $sub->first_name ?? '' )
		);
	}

	/**
	 * Schedule the signup confirmation for the next cron run, so the request
	 * that triggers it takes the same time whatever the address's state.
	 *
	 * @param object $sub Subscriber.
	 * @return bool Whether the event was scheduled.
	 */
	public static function schedule_confirmation( object $sub ): bool {
		return true === wp_schedule_single_event( time(), 'sesan_send_confirmation', array( (int) $sub->id ) );
	}

	/**
	 * Schedule the "you're already subscribed" email for the next cron run.
	 *
	 * @param object $sub Subscriber.
	 * @return bool Whether the event was scheduled.
	 */
	public static function schedule_already_subscribed( object $sub ): bool {
		return true === wp_schedule_single_event( time(), 'sesan_send_already_subscribed', array( (int) $sub->id ) );
	}

	/**
	 * Cron handler: tell an active subscriber who signed up again that nothing changed.
	 *
	 * @param int $sub_id Subscriber ID.
	 * @return void
	 */
	public static function handle_already_subscribed_event( $sub_id ): void {
		$sub = Sesan_Subscribers::find( (int) $sub_id );
		if ( $sub && 'active' === $sub->status ) {
			self::send_already_subscribed( $sub );
		}
	}

	/**
	 * Send the "you're already subscribed" email, with the normal subscriber footer.
	 *
	 * @param object $sub Active subscriber.
	 * @return bool
	 */
	public static function send_already_subscribed( object $sub ): bool {
		$site     = self::clean( (string) get_bloginfo( 'name' ) );
		$manage   = Sesan_Links::url( 'manage', $sub );
		$unsub    = Sesan_Links::url( 'unsubscribe', $sub );
		$greeting = self::render_greeting( (string) Sesan_Settings::get( 'greeting' ), (string) ( $sub->first_name ?? '' ) );
		/* translators: %s: site name. */
		$intro = sprintf( __( "You're already subscribed to %s, so nothing has changed. If you didn't just try to subscribe, you can ignore this email.", 'simplest-email-subscribe-and-notify' ), '{site_name}' );
		$label = __( 'Manage your subscription', 'simplest-email-subscribe-and-notify' );
		$html  = self::template(
			array(
				'greeting_html'       => esc_html( $greeting ),
				'intro_html'          => self::fill( $intro, self::site_vars(), 'html' ),
				'post_title_html'     => '',
				'body_html'           => '',
				'button_url'          => $manage,
				'button_label_html'   => esc_html( $label ),
				'footer_html'         => '',
				'manage_url'          => $manage,
				'unsubscribe_url'     => $unsub,
				'postal_address_html' => self::fill( (string) Sesan_Settings::get( 'postal_address' ), array(), 'html' ),
				'is_confirmation'     => false,
			)
		);
		$text  = ( '' !== $greeting ? $greeting . "\n\n" : '' ) . self::fill( $intro, self::site_vars(), 'text' ) . "\n\n" . $label . ': ' . $manage . "\n\n"
			. __( 'Unsubscribe', 'simplest-email-subscribe-and-notify' ) . ': ' . $unsub;

		return true === self::deliver(
			$sub->email,
			array(
				/* translators: %s: site name. */
				'subject' => sprintf( __( "You're already subscribed to %s", 'simplest-email-subscribe-and-notify' ), $site ),
				'html'    => $html,
				'text'    => $text,
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			)
		);
	}

	/**
	 * Schedule the change-of-address confirmation for the next cron run.
	 *
	 * @param object $sub       Subscriber.
	 * @param string $new_email New address.
	 * @return bool Whether the event was scheduled.
	 */
	public static function schedule_change_confirmation( object $sub, string $new_email ): bool {
		return true === wp_schedule_single_event( time(), 'sesan_send_change_confirmation', array( (int) $sub->id, $new_email ) );
	}

	/**
	 * Change-of-address confirmations still waiting in the cron queue.
	 *
	 * @return array[] Each item: timestamp (int), sub_id (int), email (string).
	 */
	public static function pending_change_events(): array {
		$found = array();
		$crons = _get_cron_array();
		foreach ( is_array( $crons ) ? $crons : array() as $timestamp => $hooks ) {
			if ( empty( $hooks['sesan_send_change_confirmation'] ) ) {
				continue;
			}
			foreach ( $hooks['sesan_send_change_confirmation'] as $event ) {
				$args    = isset( $event['args'] ) ? array_values( (array) $event['args'] ) : array();
				$found[] = array(
					'timestamp' => (int) $timestamp,
					'sub_id'    => isset( $args[0] ) ? (int) $args[0] : 0,
					'email'     => isset( $args[1] ) ? (string) $args[1] : '',
				);
			}
		}
		return $found;
	}

	/**
	 * Drop a deleted subscriber's queued confirmation emails.
	 *
	 * @param int $sub_id Subscriber ID.
	 * @return void
	 */
	public static function unschedule_for_subscriber( $sub_id ): void {
		$sub_id = (int) $sub_id;
		wp_clear_scheduled_hook( 'sesan_send_confirmation', array( $sub_id ) );
		wp_clear_scheduled_hook( 'sesan_send_already_subscribed', array( $sub_id ) );
		foreach ( self::pending_change_events() as $event ) {
			if ( $event['sub_id'] === $sub_id ) {
				wp_unschedule_event( $event['timestamp'], 'sesan_send_change_confirmation', array( $event['sub_id'], $event['email'] ) );
			}
		}
	}

	/**
	 * Drop queued change-of-address confirmations addressed to an email.
	 *
	 * @param string $email Requested new address.
	 * @return int Number of events removed.
	 */
	public static function unschedule_changes_to( string $email ): int {
		$email   = Sesan_Subscribers::normalize_email( $email );
		$removed = 0;
		if ( '' === $email ) {
			return 0;
		}
		foreach ( self::pending_change_events() as $event ) {
			if ( Sesan_Subscribers::normalize_email( $event['email'] ) === $email
				&& wp_unschedule_event( $event['timestamp'], 'sesan_send_change_confirmation', array( $event['sub_id'], $event['email'] ) ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Cron handler: send the signup confirmation if the subscriber is still pending.
	 *
	 * @param int $sub_id Subscriber ID.
	 * @return void
	 */
	public static function handle_confirmation_event( $sub_id ): void {
		$sub = Sesan_Subscribers::find( (int) $sub_id );
		if ( $sub && 'pending' === $sub->status ) {
			self::send_confirmation( $sub );
		}
	}

	/**
	 * Cron handler: send the change confirmation if the new address is still free.
	 *
	 * @param int    $sub_id    Subscriber ID.
	 * @param string $new_email New address.
	 * @return void
	 */
	public static function handle_change_confirmation_event( $sub_id, $new_email ): void {
		$sub       = Sesan_Subscribers::find( (int) $sub_id );
		$new_email = Sesan_Subscribers::normalize_email( (string) $new_email );
		if ( ! $sub || '' === $new_email || $new_email === $sub->email || Sesan_Subscribers::find_by_email( $new_email ) ) {
			return;
		}
		self::send_change_confirmation( $sub, $new_email );
	}

	/**
	 * Send a plain admin email (no subscriber footer or unsubscribe headers),
	 * using the same From/Reply-To and transport as the plugin's other mail.
	 *
	 * @param string   $to      Recipient.
	 * @param string   $subject Subject (plain text; newlines removed).
	 * @param string[] $lines   Paragraphs (plain text; escaped for HTML here).
	 * @param array    $link    Optional last paragraph: 'label' text followed by 'url', linked.
	 * @return bool
	 */
	public static function send_admin( string $to, string $subject, array $lines, array $link = array() ): bool {
		$lines = array_map( 'strval', $lines );
		$html  = '<!doctype html><html><body style="font-family:sans-serif;font-size:15px;line-height:1.5;color:#222;">';
		foreach ( $lines as $line ) {
			$html .= '<p>' . esc_html( $line ) . '</p>';
		}
		if ( ! empty( $link['url'] ) ) {
			$label   = (string) ( $link['label'] ?? '' );
			$url     = (string) $link['url'];
			$html   .= '<p>' . esc_html( $label ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>';
			$lines[] = trim( $label . ' ' . $url );
		}
		$html .= '</body></html>';
		return true === self::deliver(
			$to,
			array(
				'subject' => trim( str_replace( array( "\r", "\n" ), ' ', $subject ) ),
				'html'    => $html,
				'text'    => implode( "\n\n", $lines ),
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			)
		);
	}

	/**
	 * Send a sample notification.
	 *
	 * @param string $to Recipient.
	 * @return bool
	 */
	public static function send_test( string $to ): bool {
		$posts = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'numberposts' => 1,
			)
		);
		$post  = $posts ? $posts[0] : new WP_Post(
			(object) array(
				'ID'           => 0,
				'post_title'   => __( 'Sample post title', 'simplest-email-subscribe-and-notify' ),
				'post_excerpt' => __( 'This is a sample excerpt for your test email.', 'simplest-email-subscribe-and-notify' ),
				'post_content' => '',
			)
		);
		$dummy = (object) array(
			'id'         => 0,
			'secret'     => '',
			'first_name' => 'Aroha',
		);
		$vars  = self::placeholders( $post, $dummy );

		// The read link is a real permalink (or the home page if there are no
		// posts yet). Manage/unsubscribe links are signed per subscriber, and
		// this sample has no subscriber, so they stay inert.
		if ( '#' === $vars['post_url'] ) {
			$vars['post_url'] = home_url( '/' );
		}
		$vars['manage_url']      = '#';
		$vars['unsubscribe_url'] = '#';

		return true === self::deliver( $to, self::render_vars( $vars, self::body_paragraphs( $post, $vars['post_excerpt'] ) ) );
	}
}

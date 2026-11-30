<?php
/**
 * Mailer tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Mailer.
 */
class Sesan_Test_Mailer extends WP_UnitTestCase {

	/**
	 * Reset mail capture and settings.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Sesan_Settings::OPTION );
		reset_phpmailer_instance();
		add_filter(
			'wp_mail_from',
			static function () {
				return 'site@example.com';
			}
		);
	}

	/**
	 * Create a post.
	 *
	 * @param array $args Overrides.
	 * @return WP_Post
	 */
	private function post( array $args = array() ): WP_Post {
		kses_remove_filters();
		$post = self::factory()->post->create_and_get(
			array_merge(
				array(
					'post_title'   => 'Tom &amp; Jerry’s <script>x</script>',
					'post_content' => 'Body text here.',
				),
				$args
			)
		);
		kses_init_filters();
		return $post;
	}

	/**
	 * Create a subscriber.
	 *
	 * @return object
	 */
	private function sub(): object {
		static $n = 0;
		return Sesan_Subscribers::create( 'bob' . ( ++$n ) . '@example.com', 'active' );
	}

	/**
	 * Send a notification and return the captured mailer.
	 *
	 * @param WP_Post $post Post.
	 * @param object  $sub  Subscriber.
	 * @return object
	 */
	private function sent( WP_Post $post, object $sub ) {
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_notification( $post, $sub ) );
		return tests_retrieve_phpmailer_instance();
	}

	/**
	 * Greeting cases.
	 *
	 * @return array
	 */
	public function greeting_cases(): array {
		return array(
			array( 'Kia ora {first_name}', 'Aroha', 'Kia ora Aroha' ),
			array( 'Kia ora {first_name}', '', 'Kia ora' ),
			array( 'Hi {first_name},', '', 'Hi,' ),
			array( 'Hello, {first_name}!', '', 'Hello!' ),
			array( 'Welcome', 'Aroha', 'Welcome' ),
			array( '', 'Aroha', '' ),
		);
	}

	/**
	 * @dataProvider greeting_cases
	 */
	public function test_render_greeting_rules( $template, $name, $expected ) {
		$this->assertSame( $expected, Sesan_Mailer::render_greeting( $template, $name ) );
	}

	public function test_notification_has_greeting_line_escaped() {
		global $wpdb;
		$sub = Sesan_Subscribers::create( 'greet@example.com', 'active', 'Aroha' );
		$wpdb->update( $wpdb->prefix . 'sesan_subscribers', array( 'first_name' => '<script>x</script> & Co' ), array( 'id' => $sub->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sub = Sesan_Subscribers::find( (int) $sub->id );
		$r   = Sesan_Mailer::render_notification( $this->post(), $sub );
		$this->assertStringNotContainsString( '<script>', $r['html'] );
		$this->assertStringContainsString( 'Hi &lt;script&gt;x&lt;/script&gt; &amp; Co,', $r['html'] );
		$this->assertStringNotContainsString( '&amp;amp;', $r['html'] );
		$this->assertStringStartsWith( "Hi <script>x</script> & Co,\n\n", $r['text'] );
	}

	public function test_empty_greeting_setting_no_line() {
		update_option( Sesan_Settings::OPTION, array( 'greeting' => '' ) );
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringStartsWith( 'A new post has been published', $r['text'] );
		$this->assertStringNotContainsString( 'Hi,', $r['html'] );
	}

	public function test_signup_confirmation_greeting_omits_unverified_name() {
		$sub = Sesan_Subscribers::create( 'conf@example.com', 'pending', 'win at example.biz' );
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_confirmation( $sub ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( 'Hi,', $mail->get_sent()->body );
		$this->assertStringNotContainsString( 'example.biz', $mail->get_sent()->body );
		$this->assertStringNotContainsString( 'example.biz', $mail->AltBody );
		$this->assertStringStartsWith( "Hi,\n\nPlease confirm", $mail->AltBody );
	}

	public function test_change_confirmation_greeting_keeps_name() {
		$sub = Sesan_Subscribers::create( 'chg@example.com', 'active', 'Aroha' );
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_change_confirmation( $sub, 'chg2@example.com' ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( 'Hi Aroha,', $mail->get_sent()->body );
		$this->assertStringStartsWith( "Hi Aroha,\n\nPlease confirm", $mail->AltBody );
	}

	public function test_first_name_placeholder_in_intro() {
		update_option( Sesan_Settings::OPTION, array( 'intro' => 'News for {first_name}.' ) );
		$sub = Sesan_Subscribers::create( 'ph@example.com', 'active', 'Aroha' );
		$r   = Sesan_Mailer::render_notification( $this->post(), $sub );
		$this->assertStringContainsString( 'News for Aroha.', $r['html'] );
	}

	public function test_subject_decodes_entities_and_strips_newlines() {
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertSame( 'New post on Test Blog: Tom & Jerry’s', $r['subject'] );

		update_option( Sesan_Settings::OPTION, array( 'subject' => "Line1\r\nLine2 {post_title}" ) );
		$r = Sesan_Mailer::render_notification( $this->post( array( 'post_title' => 'T' ) ), $this->sub() );
		$this->assertSame( 'Line1 Line2 T', $r['subject'] );
	}

	public function test_html_escapes_once() {
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringContainsString( 'Tom &amp; Jerry', $r['html'] );
		$this->assertStringNotContainsString( '&amp;amp;', $r['html'] );
		$this->assertStringNotContainsString( '<script>', $r['html'] );
	}

	public function test_admin_template_markup_is_escaped() {
		update_option( Sesan_Settings::OPTION, array( 'intro' => '<a href=x>hi</a>' ) );
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringContainsString( '&lt;a', $r['html'] );
		$this->assertStringNotContainsString( '<a href=x>', $r['html'] );
	}

	public function test_footer_links_present_even_if_footer_emptied() {
		update_option( Sesan_Settings::OPTION, array( 'footer' => '' ) );
		$sub = $this->sub();
		$r   = Sesan_Mailer::render_notification( $this->post(), $sub );
		$this->assertStringContainsString( esc_url( Sesan_Links::url( 'unsubscribe', $sub ) ), $r['html'] );
		$this->assertStringContainsString( esc_url( Sesan_Links::url( 'manage', $sub ) ), $r['html'] );
	}

	public function test_list_unsubscribe_headers() {
		$sub  = $this->sub();
		// PHPMailer only leaves custom headers unencoded when the value fits its
		// line limit, which in 'mail' mode is ~47 characters. Simulate an SMTP
		// plugin (smtp mode, 998-character limit) so the raw header is testable.
		$smtp = static function ( $phpmailer ) {
			$phpmailer->Mailer = 'smtp'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		};
		add_action( 'phpmailer_init', $smtp );
		$mail = $this->sent( $this->post(), $sub );
		remove_action( 'phpmailer_init', $smtp );
		$raw = $mail->get_sent()->header;
		$this->assertStringContainsString( 'List-Unsubscribe: <http', $raw );
		$this->assertSame( 1, preg_match( '/^List-Unsubscribe: .*$/m', $raw, $line ) );
		$this->assertStringNotContainsString( '=?', $line[0] );
		$this->assertStringContainsString( 'List-Unsubscribe: <' . Sesan_Links::url( 'unsubscribe', $sub ) . '>', $raw );
		$this->assertStringContainsString( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $raw );
	}

	public function test_multipart_alt_body_set() {
		$post   = $this->post();
		$before = count( $GLOBALS['wp_filter']['phpmailer_init']->callbacks[10] ?? array() );
		$mail   = $this->sent( $post, $this->sub() );
		$this->assertStringContainsString( get_permalink( $post ), $mail->AltBody );
		$this->assertStringContainsString( 'Tom & Jerry’s', $mail->AltBody );
		$this->assertSame( $before, count( $GLOBALS['wp_filter']['phpmailer_init']->callbacks[10] ?? array() ) );
	}

	public function test_postal_address_shown_only_when_set() {
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringNotContainsString( '1 Main St', $r['html'] );
		update_option( Sesan_Settings::OPTION, array( 'postal_address' => '1 Main St' ) );
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringContainsString( '1 Main St', $r['html'] );
	}

	public function test_signoff_shown_after_button_only_when_set() {
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringNotContainsString( 'Dave', $r['html'] );
		update_option( Sesan_Settings::OPTION, array( 'signoff' => "Ngā mihi\nDave & {site_name}" ) );
		$r = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$this->assertStringContainsString( "Ngā mihi<br />\nDave &amp; <a href=\"" . esc_url( home_url( '/' ) ) . "\">Test Blog</a>", $r['html'] );
		$this->assertGreaterThan( strpos( $r['html'], 'Read the post' ), strpos( $r['html'], 'Ngā mihi' ), 'Signoff comes after the button.' );
		$this->assertLessThan( strpos( $r['html'], '<hr' ), strpos( $r['html'], 'Ngā mihi' ), 'Signoff comes before the footer.' );
		$this->assertMatchesRegularExpression( '/Read the post: \S+\n\nNgā mihi\nDave & Test Blog\n\n/', $r['text'] );
	}

	public function test_signoff_not_in_confirmation_email() {
		update_option( Sesan_Settings::OPTION, array( 'signoff' => 'Ngā mihi' ) );
		$sub = Sesan_Subscribers::create( 'conf@example.com', 'pending' );
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_confirmation( $sub ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertStringNotContainsString( 'Ngā mihi', $mail->Body );
	}

	public function test_site_name_links_to_site_in_html_only() {
		update_option( 'blogname', 'Tom & Co' );
		update_option(
			Sesan_Settings::OPTION,
			array(
				'intro'        => 'News from {site_name}.',
				'button_label' => 'Read on {site_name}',
				'signoff'      => 'Cheers, {site_name}',
			)
		);
		$r    = Sesan_Mailer::render_notification( $this->post(), $this->sub() );
		$home = esc_url( home_url( '/' ) );
		$this->assertStringContainsString( 'News from <a href="' . $home . '">Tom &amp; Co</a>.', $r['html'] );
		$this->assertStringContainsString( 'Cheers, <a href="' . $home . '">Tom &amp; Co</a>', $r['html'] );
		$this->assertStringContainsString( 'subscribed to <a href="' . $home . '" style="color:#666666;">Tom &amp; Co</a>.', $r['html'] );
		$this->assertStringContainsString( '>Read on Tom &amp; Co</a>', $r['html'], 'No link inside the button.' );
		$this->assertStringNotContainsString( '<a', $r['text'] );
		$this->assertStringContainsString( 'News from Tom & Co.', $r['text'] );
		$this->assertSame( 'New post on Tom & Co: Tom & Jerry’s', $r['subject'] );
	}

	public function test_confirmation_and_already_subscribed_link_site_name() {
		$home = esc_url( home_url( '/' ) );
		$sub  = Sesan_Subscribers::create( 'link@example.com', 'pending' );
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_confirmation( $sub ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( 'Please confirm your subscription to <a href="' . $home . '">Test Blog</a>.', $mail->Body );
		$this->assertStringContainsString( 'Please confirm your subscription to Test Blog.', $mail->AltBody );

		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_already_subscribed( $this->sub() ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( 'already subscribed to <a href="' . $home . '">Test Blog</a>, so', $mail->Body );
		$this->assertStringContainsString( 'already subscribed to Test Blog, so', $mail->AltBody );
	}

	public function test_confirmation_has_ignore_line_and_no_unsubscribe() {
		$sub = Sesan_Subscribers::create( 'new@example.com', 'pending' );
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_confirmation( $sub ) );
		$mail = tests_retrieve_phpmailer_instance();
		$sent = $mail->get_sent();
		$this->assertSame( 'Confirm your subscription to Test Blog', $sent->subject );
		$this->assertStringContainsString( 'ignore this email', $sent->body );
		$this->assertStringNotContainsString( 'Unsubscribe', $sent->body );
		$this->assertStringNotContainsString( 'List-Unsubscribe', $sent->header );
		$this->assertStringContainsString( 'sesan_action=confirm', $mail->AltBody );
	}

	public function test_change_confirmation_goes_to_new_address() {
		$sub = $this->sub();
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_change_confirmation( $sub, 'new@example.com' ) );
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( 'new@example.com', $sent->to[0][0] );
		$this->assertSame( 'Confirm your new email address for Test Blog', $sent->subject );
		$this->assertStringContainsString( 'sesan_action=change', $sent->body );
	}

	public function test_send_notification_returns_error_on_failure() {
		$filter = static function () {
			do_action( 'wp_mail_failed', new WP_Error( 'x', 'boom' ) );
			return false;
		};
		$before = count( $GLOBALS['wp_filter']['wp_mail_failed']->callbacks[10] ?? array() );
		add_filter( 'pre_wp_mail', $filter );
		$result = Sesan_Mailer::send_notification( $this->post(), $this->sub() );
		remove_filter( 'pre_wp_mail', $filter );
		$this->assertSame( 'boom', $result );
		$this->assertSame( $before, count( $GLOBALS['wp_filter']['wp_mail_failed']->callbacks[10] ?? array() ) );
	}

	public function test_send_test_without_posts_uses_dummy() {
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_test( 'admin@example.com' ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'admin@example.com', $mail->get_sent()->to[0][0] );
		$this->assertStringStartsWith( 'Hi Aroha,', $mail->AltBody );
		$this->assertStringContainsString( ': ' . home_url( '/' ), $mail->AltBody, 'With no posts, the read link goes to the home page.' );
	}

	public function test_send_test_read_link_points_to_latest_post() {
		$id        = self::factory()->post->create( array( 'post_title' => 'Latest' ) );
		$permalink = get_permalink( $id );
		reset_phpmailer_instance();
		$this->assertTrue( Sesan_Mailer::send_test( 'admin@example.com' ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( ': ' . $permalink, $mail->AltBody );
		$this->assertStringContainsString( 'href="' . esc_url( $permalink ) . '"', $mail->Body );
	}

	/**
	 * Force the detected sendmail path.
	 *
	 * @param string $path Path to report.
	 */
	private function force_sendmail_path( string $path ): void {
		add_filter(
			'sesan_sendmail_path',
			static function () use ( $path ) {
				return $path;
			}
		);
	}

	public function test_switches_to_sendmail_when_mail_mode_and_path_usable() {
		$this->force_sendmail_path( '/usr/sbin/sendmail -t -i' );
		$mailer = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->Mailer = 'mail'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		Sesan_Mailer::maybe_use_sendmail( $mailer );
		$this->assertSame( 'sendmail', $mailer->Mailer );
		$this->assertSame( '/usr/sbin/sendmail -t -i', $mailer->Sendmail );
	}

	public function test_leaves_smtp_untouched() {
		$this->force_sendmail_path( '/usr/sbin/sendmail -t -i' );
		$mailer = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->Mailer = 'smtp'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$before = $mailer->Sendmail;
		Sesan_Mailer::maybe_use_sendmail( $mailer );
		$this->assertSame( 'smtp', $mailer->Mailer );
		$this->assertSame( $before, $mailer->Sendmail );
	}

	public function test_falls_back_when_no_sendmail_path() {
		$this->force_sendmail_path( '' );
		$mailer = new PHPMailer\PHPMailer\PHPMailer();
		Sesan_Mailer::maybe_use_sendmail( $mailer );
		$this->assertSame( 'mail', $mailer->Mailer );
	}

	public function test_filter_can_disable() {
		$this->force_sendmail_path( '/usr/sbin/sendmail -t -i' );
		add_filter( 'sesan_use_sendmail', '__return_false' );
		$mailer = new PHPMailer\PHPMailer\PHPMailer();
		Sesan_Mailer::maybe_use_sendmail( $mailer );
		$this->assertSame( 'mail', $mailer->Mailer );
	}

	public function test_detect_sendmail_path_checks_environment() {
		$this->assertSame( '/usr/sbin/sendmail -t -i', Sesan_Mailer::detect_sendmail_path( '/usr/sbin/sendmail -t -i', '' ) );
		$this->assertSame( '', Sesan_Mailer::detect_sendmail_path( '', '' ) );
		$this->assertSame( '', Sesan_Mailer::detect_sendmail_path( '/nonexistent/sendmail -t', '' ) );
		$this->assertSame( '', Sesan_Mailer::detect_sendmail_path( '/usr/sbin/sendmail -t -i', 'exec, popen ,system' ) );
		$this->assertSame( '/usr/sbin/sendmail -t -i', Sesan_Mailer::detect_sendmail_path( '/usr/sbin/sendmail -t -i', 'exec,popenx,system' ) );
	}

	public function test_detect_sendmail_path_respects_open_basedir() {
		$path = '/usr/sbin/sendmail -t -i';
		$this->assertSame( '', Sesan_Mailer::detect_sendmail_path( $path, '', '/var/www' . PATH_SEPARATOR . '/tmp' ) );
		$this->assertSame( '', Sesan_Mailer::detect_sendmail_path( $path, '', '/usr/sb' ) );
		$this->assertSame( $path, Sesan_Mailer::detect_sendmail_path( $path, '', '/var/www' . PATH_SEPARATOR . '/usr/sbin' ) );
		$this->assertSame( $path, Sesan_Mailer::detect_sendmail_path( $path, '', '/usr/' ) );
		$this->assertSame( $path, Sesan_Mailer::detect_sendmail_path( $path, '', '' ) );
	}

	public function test_auto_excerpt_text_has_no_raw_entities() {
		$words = str_repeat( 'word ', 60 );
		$post  = $this->post(
			array(
				'post_title'   => 'T',
				'post_excerpt' => '',
				'post_content' => 'Tom &amp; Jerry &quot;quoted&quot; ' . $words,
			)
		);
		$r     = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( 'Tom & Jerry "quoted"', $r['text'] );
		$this->assertStringContainsString( '…', $r['text'] );
		$this->assertStringNotContainsString( '&amp;', $r['text'] );
		$this->assertStringNotContainsString( '&hellip;', $r['text'] );
		$this->assertStringNotContainsString( '&quot;', $r['text'] );
		$this->assertStringContainsString( 'Tom &amp; Jerry', $r['html'] );
		$this->assertStringNotContainsString( '&amp;amp;', $r['html'] );
		$this->assertStringNotContainsString( '&amp;hellip;', $r['html'] );
	}

	/**
	 * Block-editor content with a More block in the middle.
	 *
	 * @return string
	 */
	private function block_content(): string {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Big &amp; bold</h2>\n<!-- /wp:heading -->\n\n"
			. "<!-- wp:paragraph -->\n<p>First <strong>para</strong> with a\n<a href=\"https://example.com\">link</a>.<br>\nSecond line.</p>\n<!-- /wp:paragraph -->\n\n"
			. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.com/a.jpg\" alt=\"pic\"/></figure>\n<!-- /wp:image -->\n\n"
			. "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>One</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Two</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->\n\n"
			. "<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->\n\n"
			. "<!-- wp:paragraph -->\n<p>After the fold.</p>\n<!-- /wp:paragraph -->\n\n"
			. "<!-- wp:html -->\n<style>.x{color:red}</style><script>alert(1)</script>\n<!-- /wp:html -->\n\n"
			. "<!-- wp:paragraph -->\n<p>[gallery ids=\"1\"]The end&nbsp;&nbsp;here.</p>\n<!-- /wp:paragraph -->";
	}

	public function test_post_body_defaults_to_up_to_more() {
		$this->assertSame( 'more', Sesan_Settings::get( 'post_body' ) );
		$post = $this->post(
			array(
				'post_excerpt' => 'Hand-written excerpt.',
				'post_content' => $this->block_content(),
			)
		);
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( '>Big &amp; bold</p>', $r['html'] );
		$this->assertStringNotContainsString( 'After the fold', $r['html'] );
	}

	public function test_post_body_excerpt_ignores_content() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'excerpt' ) );
		$post = $this->post(
			array(
				'post_excerpt' => 'Hand-written excerpt.',
				'post_content' => $this->block_content(),
			)
		);
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( 'Hand-written excerpt.', $r['html'] );
		$this->assertStringNotContainsString( 'Big &amp; bold', $r['html'] );
	}

	public function test_post_body_up_to_more_as_plain_paragraphs() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'more' ) );
		$post = $this->post(
			array(
				'post_excerpt' => 'Hand-written excerpt.',
				'post_content' => $this->block_content(),
			)
		);
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringNotContainsString( 'Hand-written excerpt.', $r['html'] );
		$this->assertStringContainsString( '>Big &amp; bold</p>', $r['html'] );
		$this->assertStringContainsString( '>First para with a link.<br />' . "\n" . 'Second line.</p>', $r['html'] );
		$this->assertStringContainsString( ">One<br />\nTwo</p>", $r['html'] );
		$this->assertStringNotContainsString( '<strong>', $r['html'] );
		$this->assertStringNotContainsString( 'example.com', $r['html'] );
		$this->assertStringNotContainsString( 'After the fold', $r['html'] );
		$this->assertStringContainsString( "Big & bold\n\nFirst para with a link.\nSecond line.\n\nOne\nTwo\n\nRead the post: ", $r['text'] );
	}

	public function test_post_body_up_to_more_falls_back_to_excerpt() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'more' ) );
		$post = $this->post(
			array(
				'post_excerpt' => 'Hand-written excerpt.',
				'post_content' => '<!-- wp:paragraph --><p>No fold here.</p><!-- /wp:paragraph -->',
			)
		);
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( 'Hand-written excerpt.', $r['html'] );
		$this->assertStringNotContainsString( 'No fold here.', $r['html'] );
	}

	public function test_post_body_entire_post() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'full' ) );
		$post = $this->post( array( 'post_content' => $this->block_content() ) );
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( '>Big &amp; bold</p>', $r['html'] );
		$this->assertStringContainsString( '>After the fold.</p>', $r['html'] );
		$this->assertStringContainsString( '>The end here.</p>', $r['html'] );
		$this->assertStringNotContainsString( 'gallery', $r['html'] );
		$this->assertStringNotContainsString( 'alert(1)', $r['html'] );
		$this->assertStringNotContainsString( 'color:red', $r['html'] );
		$this->assertStringNotContainsString( 'alert(1)', $r['text'] );
		$this->assertStringContainsString( "After the fold.\n\nThe end here.\n\nRead the post: ", $r['text'] );
	}

	public function test_post_body_classic_editor_paragraphs() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'full' ) );
		$post = $this->post( array( 'post_content' => "Para one\nline two.\n\nPara two.\n<!--more-->\nPara three." ) );
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( ">Para one<br />\nline two.</p>", $r['html'] );
		$this->assertStringContainsString( '>Para two.</p>', $r['html'] );
		$this->assertStringContainsString( '>Para three.</p>', $r['html'] );

		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'more' ) );
		$r = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( '>Para two.</p>', $r['html'] );
		$this->assertStringNotContainsString( 'Para three', $r['html'] );
	}

	public function test_post_body_empty_content_falls_back_to_excerpt() {
		update_option( Sesan_Settings::OPTION, array( 'post_body' => 'full' ) );
		$post = $this->post(
			array(
				'post_excerpt' => 'Only an excerpt.',
				'post_content' => '<!-- wp:image --><figure><img src="a.jpg" alt=""/></figure><!-- /wp:image -->',
			)
		);
		$r    = Sesan_Mailer::render_notification( $post, $this->sub() );
		$this->assertStringContainsString( 'Only an excerpt.', $r['html'] );
	}

	public function test_list_unsubscribe_unencoded_in_default_mail_mode() {
		$this->force_sendmail_path( '/usr/sbin/sendmail -t -i' );
		$sub  = $this->sub();
		$mail = $this->sent( $this->post(), $sub );
		$raw  = $mail->get_sent()->header;
		$this->assertStringContainsString( 'List-Unsubscribe: <http', $raw );
		$this->assertSame( 1, preg_match( '/^List-Unsubscribe: .*$/m', $raw, $line ) );
		$this->assertStringNotContainsString( '=?', $line[0] );
	}

	public function test_sendmail_switch_does_not_leak_to_other_mail() {
		$this->force_sendmail_path( '/usr/sbin/sendmail -t -i' );
		$this->sent( $this->post(), $this->sub() );
		reset_phpmailer_instance();
		wp_mail( 'x@example.com', 'Plain', 'Body' );
		$this->assertSame( 'mail', tests_retrieve_phpmailer_instance()->Mailer );
	}

	public function test_from_and_reply_to_apply_to_plugin_mail_only() {
		update_option(
			Sesan_Settings::OPTION,
			array(
				'from_name'  => 'Reshape Updates',
				'from_email' => 'news@example.org',
				'reply_to'   => 'editor@example.org',
			)
		);
		$sub = Sesan_Subscribers::create( 'r@example.com', 'active', 'Ann' );
		$this->assertTrue( Sesan_Mailer::send_notification( $this->post(), $sub ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'news@example.org', $mail->From );
		$this->assertSame( 'Reshape Updates', $mail->FromName );
		$this->assertStringContainsString( "\nReply-To: editor@example.org\n", str_replace( "\r", '', $mail->get_sent()->header ) );

		reset_phpmailer_instance();
		wp_mail( 'other@example.com', 'Other', 'Body' );
		$other = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'site@example.com', $other->From, 'Other site mail keeps its own From.' );
		$this->assertNotSame( 'Reshape Updates', $other->FromName );
		$this->assertStringNotContainsString( 'Reply-To:', $other->get_sent()->header );
	}

	public function test_confirmation_mail_uses_from_settings() {
		update_option( Sesan_Settings::OPTION, array( 'from_name' => 'Reshape Updates', 'from_email' => 'news@example.org' ) );
		$sub = Sesan_Subscribers::create( 'p@example.com', 'pending' );
		Sesan_Mailer::send_confirmation( $sub );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'news@example.org', $mail->From );
		$this->assertSame( 'Reshape Updates', $mail->FromName );
	}

	public function test_empty_from_settings_leave_from_alone() {
		$sub = Sesan_Subscribers::create( 'e@example.com', 'active' );
		$this->assertTrue( Sesan_Mailer::send_notification( $this->post(), $sub ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'site@example.com', $mail->From );
		$this->assertStringNotContainsString( 'Reply-To:', $mail->get_sent()->header );
	}

	public function test_unsanitised_stored_sender_values_are_rechecked_at_send_time() {
		// Values written straight to the option (e.g. an import) bypass sanitize().
		add_filter(
			'pre_option_' . Sesan_Settings::OPTION,
			static function () {
				return array(
					'from_name'  => "Evil\r\nBcc: x@evil.test",
					'from_email' => 'not-an-email',
					'reply_to'   => "a@example.org\r\nBcc: x@evil.test",
				);
			}
		);
		$sub = Sesan_Subscribers::create( 'chk@example.com', 'active' );
		$this->assertTrue( Sesan_Mailer::send_notification( $this->post(), $sub ) );
		$header = str_replace( "\r", '', tests_retrieve_phpmailer_instance()->get_sent()->header );
		$this->assertDoesNotMatchRegularExpression( '/^Bcc:/mi', $header, 'No injected Bcc header line.' );
		$this->assertStringNotContainsString( 'Reply-To:', $header, 'An invalid Reply-To is dropped.' );
		$this->assertSame( 'site@example.com', tests_retrieve_phpmailer_instance()->From, 'An invalid From email is ignored.' );
	}

	public function test_sender_filters_removed_after_failed_send() {
		update_option( Sesan_Settings::OPTION, array( 'from_name' => 'Reshape', 'from_email' => 'news@example.org' ) );
		$fail = static function () {
			return false;
		};
		add_filter( 'pre_wp_mail', $fail );
		$sub = Sesan_Subscribers::create( 'f@example.com', 'active' );
		Sesan_Mailer::send_notification( $this->post(), $sub );
		remove_filter( 'pre_wp_mail', $fail );
		$this->assertNotSame( 'news@example.org', apply_filters( 'wp_mail_from', 'other@example.com' ), 'The From email filter is gone after a failed send.' );
		$this->assertSame( 'WordPress', apply_filters( 'wp_mail_from_name', 'WordPress' ), 'The From name filter is gone after a failed send.' );
	}

	public function test_already_subscribed_email_content() {
		$sub = Sesan_Subscribers::create( 'again@example.com', 'active', 'Aroha' );
		Sesan_Mailer::handle_already_subscribed_event( (int) $sub->id );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'again@example.com', $mail->get_sent()->to[0][0] );
		$this->assertSame( "You're already subscribed to Test Blog", $mail->get_sent()->subject );
		$this->assertStringStartsWith( 'Hi Aroha,', $mail->AltBody );
		$this->assertStringContainsString( "You're already subscribed to Test Blog, so nothing has changed.", $mail->AltBody );
		$this->assertStringContainsString( 'sesan_action=manage', $mail->AltBody );
		$this->assertStringContainsString( 'sesan_action=unsubscribe', $mail->Body, 'Normal subscriber footer with an unsubscribe link.' );
		$this->assertStringNotContainsString( "you won't be subscribed", $mail->Body );
	}

	public function test_already_subscribed_handler_skips_deleted_or_pending() {
		$sub = Sesan_Subscribers::create( 'gone2@example.com', 'active' );
		Sesan_Subscribers::delete( (int) $sub->id );
		Sesan_Mailer::handle_already_subscribed_event( (int) $sub->id );
		$pending = Sesan_Subscribers::create( 'pend2@example.com', 'pending' );
		Sesan_Mailer::handle_already_subscribed_event( (int) $pending->id );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	public function test_deleting_subscriber_unschedules_already_subscribed_email() {
		$sub = Sesan_Subscribers::create( 'unsch@example.com', 'active' );
		Sesan_Mailer::schedule_already_subscribed( $sub );
		Sesan_Mailer::unschedule_for_subscriber( (int) $sub->id );
		$this->assertFalse( wp_next_scheduled( 'sesan_send_already_subscribed', array( (int) $sub->id ) ) );
	}
}

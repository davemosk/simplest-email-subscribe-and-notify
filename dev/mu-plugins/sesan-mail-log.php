<?php
/**
 * DEV ONLY: log outgoing wp_mail() as raw MIME to a file instead of sending.
 *
 * Mapped into wp-content/mu-plugins by .wp-env.json. Never ships with the plugin.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

add_action(
	'phpmailer_init',
	function ( $phpmailer ) {
		$phpmailer->preSend();
		$raw = $phpmailer->getSentMIMEMessage();
		file_put_contents( WP_CONTENT_DIR . '/uploads/sesan-mail.log', "=====MAIL=====\n" . $raw . "\n", FILE_APPEND ); // phpcs:ignore
		$phpmailer->Mailer   = 'sendmail';
		$phpmailer->Sendmail = '/bin/true';
	},
	99999
);

// The wp-env host is "localhost", which PHPMailer rejects as a From domain.
add_filter(
	'wp_mail_from',
	function () {
		return 'wordpress@example.test';
	}
);

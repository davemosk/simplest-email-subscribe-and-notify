<?php
/**
 * HTML email layout.
 *
 * Variables ending in _html are escaped by the mailer; URLs are escaped here.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @var string $greeting_html
 * @var string $intro_html
 * @var string $post_title_html
 * @var string $excerpt_html
 * @var string $button_url
 * @var string $button_label_html
 * @var string $signoff_html
 * @var string $footer_html
 * @var string $manage_url
 * @var string $unsubscribe_url
 * @var string $postal_address_html
 * @var bool   $is_confirmation
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin:0;padding:0;background:#f4f4f4;">
<table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;margin:0 auto;background:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#222222;">
<tr><td style="padding:24px;">
<?php if ( '' !== $greeting_html ) : ?>
<p style="margin:0 0 16px;"><?php echo $greeting_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></p>
<?php endif; ?>
<p style="margin:0 0 16px;"><?php echo $intro_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></p>
<?php if ( '' !== $post_title_html ) : ?>
<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;"><?php echo $post_title_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></h1>
<?php endif; ?>
<?php if ( '' !== $excerpt_html ) : ?>
<p style="margin:0 0 24px;"><?php echo $excerpt_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></p>
<?php endif; ?>
<p style="margin:0 0 24px;"><a href="<?php echo esc_url( $button_url ); ?>" style="display:inline-block;padding:12px 24px;background:#1d4ed8;color:#ffffff;text-decoration:none;border-radius:4px;"><?php echo $button_label_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></a></p>
<?php if ( isset( $signoff_html ) && '' !== $signoff_html ) : ?>
<p style="margin:0 0 24px;"><?php echo $signoff_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></p>
<?php endif; ?>
<hr style="border:0;border-top:1px solid #dddddd;margin:0 0 16px;">
<?php if ( '' !== $footer_html ) : ?>
<p style="margin:0 0 8px;font-size:13px;color:#666666;"><?php echo $footer_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></p>
<?php endif; ?>
<?php if ( $is_confirmation ) : ?>
<p style="margin:0 0 8px;font-size:13px;color:#666666;"><?php esc_html_e( "If you didn't request this, ignore this email — you won't be subscribed.", 'simplest-email-subscribe-and-notify' ); ?></p>
<?php else : ?>
<p style="margin:0 0 8px;font-size:13px;color:#666666;"><a href="<?php echo esc_url( $manage_url ); ?>" style="color:#666666;"><?php esc_html_e( 'Manage your subscription', 'simplest-email-subscribe-and-notify' ); ?></a> | <a href="<?php echo esc_url( $unsubscribe_url ); ?>" style="color:#666666;"><?php esc_html_e( 'Unsubscribe', 'simplest-email-subscribe-and-notify' ); ?></a></p>
<?php endif; ?>
<?php if ( '' !== $postal_address_html ) : ?>
<p style="margin:0;font-size:13px;color:#666666;"><?php echo $postal_address_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the mailer. ?></p>
<?php endif; ?>
</td></tr>
</table>
</body>
</html>

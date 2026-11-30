<?php
/**
 * Minimal standalone front-end page.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @var string $title Plain-text page title (escaped here).
 * @var string $body       Already-escaped HTML body built by Sesan_Pages::dispatch().
 * @var bool   $autosubmit Whether to load the script that submits the confirm form.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title . ' – ' . get_bloginfo( 'name' ) ); ?></title>
<style>
body{margin:0;padding:2rem 1rem;background:#f6f7f7;color:#1d2327;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:30rem;margin:0 auto;padding:1.5rem;background:#fff;border:1px solid #dcdcde;border-radius:4px}
h1{margin:0 0 1rem;font-size:1.4rem}
input[type=email]{box-sizing:border-box;width:100%;padding:.5rem;margin:.25rem 0 .75rem;font:inherit}
button{padding:.5rem 1rem;font:inherit;cursor:pointer}
form{margin:0 0 1.5rem}
a{color:#2271b1}
</style>
</head>
<body>
<main>
<h1><?php echo esc_html( $title ); ?></h1>
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in Sesan_Pages::dispatch(). ?>
</main>
<?php
if ( ! empty( $autosubmit ) ) {
	wp_print_scripts( 'sesan-confirm' );
}
?>
</body>
</html>

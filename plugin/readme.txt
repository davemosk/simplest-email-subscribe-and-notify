=== Simplest Email Subscribe and Notify ===
Contributors: davemoskovitz
Tags: subscribe, email, notification, newsletter, new post
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Let visitors subscribe by email and get a message when you publish a new post. Nothing else.

== Description ==

Simplest Email Subscribe and Notify does one thing: visitors enter their email address, confirm it, and from then on receive an email with the title, excerpt and link whenever you publish a new post.

It is deliberately small. There are no campaigns, segments, automations, analytics or tracking of any kind.

**What you get**

* A subscribe form as a shortcode, `[sesan_subscribe]`, or as a block ("Email Subscribe" in the block inserter).
* Double opt-in: subscribers confirm by email before they receive anything.
* One-click unsubscribe, a manage page to change email address, and `List-Unsubscribe` / `List-Unsubscribe-Post` headers (RFC 8058) on every notification.
* A visible Unsubscribe and Manage link in every notification email. They cannot be edited away.
* Notifications go out once per post, in batches, through a queue processed by WP-Cron. Publishing never waits on mail.
* Per-post "Don't notify subscribers" checkbox, with sent / failed counts and a "Retry failed" button after publishing.
* Spam protection that is always on: honeypot, minimum time on form, and a per-IP rate limit. Optional Cloudflare Turnstile.
* The signup response is identical whether or not an address is already subscribed, so addresses cannot be enumerated.
* A subscribers screen to search, add and delete subscribers.
* Privacy policy text, personal data exporter and eraser.
* Works on multisite. Every site has its own subscribers, settings and template.

**What it never notifies about**

Posts first published before the plugin was activated, imports, password-protected posts, pages and custom post types.

**Email delivery**

Emails are sent with `wp_mail()`. An SMTP plugin such as WP Mail SMTP, FluentSMTP, Post SMTP or Easy WP SMTP is strongly recommended for deliverability. The settings page shows a warning if none is detected.

If no SMTP plugin is active, the plugin hands its own emails to the server's `sendmail_path` program (when usable) so that the one-click `List-Unsubscribe` header is not garbled by PHP `mail()`. Use the `sesan_use_sendmail` filter (return false) to turn this off.

Confirmation emails are not sent during the request that triggers them, so response time does not reveal whether an address is already subscribed. They go out via WP-Cron, typically within a minute, or immediately when WP-Cron runs on page load.

**External service: Cloudflare Turnstile (optional)**

Turnstile is off by default. If you enter both a site key and a secret key in Settings, the subscribe form loads the Turnstile script from `https://challenges.cloudflare.com/turnstile/v0/api.js`, and on submission the server sends the Turnstile response token and the visitor's IP address to `https://challenges.cloudflare.com/turnstile/v0/siteverify` to verify it. Nothing is sent to Cloudflare if the keys are not set.

* [Cloudflare website terms](https://www.cloudflare.com/website-terms/)
* [Cloudflare privacy policy](https://www.cloudflare.com/privacypolicy/)

No other external service is contacted.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate it. On multisite you can activate it per site or network-wide.
3. Install and configure an SMTP plugin if you have not already.
4. Go to Settings > Subscribe and Notify to review the email template.
5. Add `[sesan_subscribe]` to a page or widget area, or insert the "Email Subscribe" block.
6. Subscribers are listed under the Subscribers menu.

For reliable timing, disable WP-Cron's page-load trigger (`define( 'DISABLE_WP_CRON', true );`) and run `wp cron event run --due-now` from the server's crontab every minute. See the README on GitHub for details, including multisite.

== Frequently Asked Questions ==

= Which SMTP plugin should I use? =

Any plugin that hooks `wp_mail()` works: WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP. Pick one that sends through a reputable provider (your host's relay, Amazon SES, Postmark, Mailgun and so on). Without one, mail from shared hosting often lands in spam.

= My site is behind Cloudflare. Does it matter? =

The per-IP rate limit needs the visitor's real IP. In Settings, "Visitor IP source" can be Direct (default), Cloudflare (`CF-Connecting-IP`) or Other proxy (first address in `X-Forwarded-For`). The settings page shows the IP each option sees for you, so a wrong choice is obvious. Leave it on Direct if your server already restores the real IP (for example Apache mod_remoteip or nginx real_ip). If you use a header option, make sure your origin server only accepts traffic from the proxy, otherwise bots can forge the header.

= Why no open tracking? =

Tracking pixels and rewritten links need extra data about your readers, are unreliable, and are unnecessary for a "new post" notice. The plugin stores only the email address, status, dates and the secret used to sign links.

= Why did my post not send a notification? =

Notifications are sent once, the first time a standard post is published. They are skipped for posts first published before the plugin was activated, imports, password-protected posts, pages and custom post types, and when "Don't notify subscribers" is ticked.

= Can subscribers unsubscribe with one click? =

Yes. Mail clients that support RFC 8058 unsubscribe immediately through the `List-Unsubscribe-Post` header. The visible link in the email opens a page with a single Unsubscribe button, so link scanners cannot unsubscribe people by accident. Unsubscribing deletes the subscriber's row.

= The form does nothing, or shows an error page, when I submit it. =

The signup form posts to `wp-admin/admin-post.php`, which must be reachable by logged-out visitors. Some security plugins and server rules that harden wp-admin block it; allow `admin-post.php` through.

= Is any data sent to third parties? =

Only if you enable Cloudflare Turnstile. See "External service" above.

== Changelog ==

= 0.1.0 =
* First release.

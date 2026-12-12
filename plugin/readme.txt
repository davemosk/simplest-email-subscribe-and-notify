=== Simplest Email Subscribe and Notify ===
Contributors: davemosk
Tags: subscribe, email, notification, newsletter, new post
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.11.1
License: MIT
License URI: https://opensource.org/licenses/MIT

Let visitors subscribe by email and get a message when you publish a new post. Nothing else.

== Description ==

Simplest Email Subscribe and Notify does one thing: visitors enter their email address, confirm it, and from then on receive an email with the title, the start of the post and a link whenever you publish a new post.

It is deliberately small. There are no campaigns, segments, automations, analytics or tracking of any kind.

**What you get**

* A subscribe form as a shortcode, `[sesan_subscribe]`, or as a block ("Email Subscribe" in the block inserter).
* Double opt-in: subscribers confirm by email before they receive anything.
* One-click unsubscribe, a manage page to change email address, and `List-Unsubscribe` / `List-Unsubscribe-Post` headers (RFC 8058) on every notification.
* A visible Unsubscribe and Manage link in every notification email. They cannot be edited away.
* Notifications go out once per post, in batches, through a queue processed by WP-Cron. Publishing never waits on mail. Each run sends one batch (default 20 emails) and runs come about a minute apart, so sending is gently paced; lower "Emails per batch" for a slower trickle.
* Per-post "Don't notify subscribers" checkbox, with sent / failed counts and a "Retry failed" button after publishing.
* Spam protection that is always on: honeypot, minimum time on form, and rate limits (5 signups per hour per IP, 3 emails per day per address). Optional Cloudflare Turnstile, recommended if bots are signing up addresses.
* The signup response is identical whether or not an address is already subscribed, so addresses cannot be enumerated.
* Optional first and last name on the signup form (both on by default), and a configurable greeting at the top of each email (for example `Kia ora {first_name}`).
* A subscribers screen to search, add, edit and delete subscribers, with CSV import and export.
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

If your site uses a page cache, clear it after turning Turnstile on or off, so visitors get the form with (or without) the widget. The plugin does this automatically for Hummingbird, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, Cache Enabler, Breeze and SiteGround Optimizer.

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

= Can I get an email when someone subscribes or unsubscribes? =

Yes, and it's on by default. Under Settings > Subscribe and Notify > Sender, "Subscriber alerts" sends you an email when someone confirms a subscription or unsubscribes, with their name, address, your new subscriber count and a link to the Subscribers screen. The subject starts with your site name, so alerts from several sites are easy to tell apart. Alerts go to the address you enter there, or if it's empty your Reply-To, else your From email, else the site's administration email. Your own imports, additions and deletions don't send alerts. Untick the box to stop them.

= Can I change who the emails come from? =

Yes. Under Settings > Subscribe and Notify > Sender, set a From name, From email and Reply-To. They apply only to this plugin's emails, and empty fields keep your defaults. Use a From email on a domain your SMTP service is allowed to send for (the settings page warns if it isn't on your site's domain), or emails may go to spam. If WP Mail SMTP has "Force From Email" or "Force From Name" ticked, it overrides these fields; the settings page tells you. Other SMTP plugins, and mailers that send as a connected account (such as Gmail or Outlook sign-in), may also replace the From address.

= Which SMTP plugin should I use? =

Any plugin that hooks `wp_mail()` works: WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP. Pick one that sends through a reputable provider (your host's relay, Amazon SES, Postmark, Mailgun and so on). Without one, mail from shared hosting often lands in spam.

= My site is behind Cloudflare. Does it matter? =

The per-IP rate limit needs the visitor's real IP. In Settings, "Visitor IP source" defaults to Automatic, which only uses signals a visitor can't forge: `CF-Connecting-IP` when the connection really comes from Cloudflare's published ranges, otherwise the connection address. Behind a local proxy or load balancer it shows a warning: if your proxy appends the visitor's address to `X-Forwarded-For`, choose "Behind another proxy or load balancer". The settings page shows what Automatic detected and the IP each option sees for you. With a manual Cloudflare or proxy option, make sure your origin server only accepts traffic from that proxy, otherwise bots can forge the header.

= Why no open tracking? =

Tracking pixels and rewritten links need extra data about your readers, are unreliable, and are unnecessary for a "new post" notice. The plugin stores only the email address, first and last name (if given), status, dates and the secret used to sign links.

= Why did my post not send a notification? =

Notifications are sent once, the first time a standard post is published. They are skipped for posts first published before the plugin was activated, imports, password-protected posts, pages and custom post types, and when "Don't notify subscribers" is ticked.

= Can subscribers unsubscribe with one click? =

Yes. Mail clients that support RFC 8058 unsubscribe immediately through the `List-Unsubscribe-Post` header. The visible link in the email opens a page with a single Unsubscribe button, so link scanners cannot unsubscribe people by accident. Unsubscribing deletes the subscriber's row.

= The form does nothing, or shows an error page, when I submit it. =

The signup form posts to `wp-admin/admin-post.php`, which must be reachable by logged-out visitors. Some security plugins and server rules that harden wp-admin block it; allow `admin-post.php` through.

= How do I move subscribers from another plugin? =

1. In the old plugin, export your subscribers as a CSV file. Save it as UTF-8 (files saved by Excel in Windows-1252 are converted automatically; other encodings should be saved as UTF-8 first).
2. Go to Subscribers and use "Import subscribers" to upload the file (2 MB maximum). Commas, semicolons and tabs are detected.
3. The first row must be a header. Recognised column names (case, spaces, `_` and `-` are ignored): email (`email`, `e-mail`, `emailaddress`, `mail`, `subscriberemail`), first name (`firstname`, `first`, `givenname`, `fname`), last name (`lastname`, `last`, `surname`, `familyname`, `lname`) and full name (`name`, `fullname`, `subscribername`). A full-name column is split at the first space, and only when there are no separate first and last name columns. A full-name column next to a last-name column (and no first-name column) is used as the first name, unsplit. Status column names: `status`, `subscriberstatus`, `state`.
4. Imported people are active immediately and no email is sent, because consent is assumed. Only import people who agreed to hear from you.
5. If the file has a status column, only rows marked active, subscribed or confirmed are imported; unsubscribed, bounced and unconfirmed rows are skipped. If an address appears more than once and any of its rows is marked not active, the address is skipped.
6. Existing subscribers are not changed, apart from filling in a missing first or last name. Invalid and duplicate rows are skipped, and a summary is shown.

If the import page says 'The link you followed has expired', the file was larger than your server's upload limit.

Use "Export CSV" on the same screen to get your list back out (email, first_name, last_name, status, subscribed, confirmed).

= Can I personalise the greeting? =

Yes. Under Settings > Subscribe and Notify, edit "Greeting". The default is `Hi {first_name},`. Try `Kia ora {first_name}`. If a subscriber has no first name, `{first_name}` and any spaces or commas before it are removed, so "Kia ora {first_name}" becomes "Kia ora". Leave the field empty for no greeting line. `{first_name}` also works in the intro and footer. To stop asking for a first name, untick "Ask for first name on the signup form". Subscribers can change their first name on the manage page. A last name is also asked for (it isn't used in emails); untick "Ask for last name on the signup form" to stop. Confirmation emails for new signups use the greeting without a name. `{first_name}` placed first in a sentence (`{first_name}, welcome`) leaves `, welcome` when there is no name, so use it only in the greeting.

= Is any data sent to third parties? =

Only if you enable Cloudflare Turnstile. See "External service" above.

== Changelog ==

= 0.11.1 =
* Security: Turnstile verification now also checks that the token was solved on your own site (the hostname Cloudflare reports, ignoring "www.") and on this plugin's signup form (the widget's action, `sesan-subscribe`). A token taken from another site or another form using the same site key is refused. Cloudflare's dummy test keys skip these two checks, so local testing still works.

= 0.11.0 =
* Change: subscriber alert subjects now start with the site name in brackets, e.g. "[My Site] New subscriber: someone@example.com", and alerts end with a link to the Subscribers screen.

= 0.10.3 =
* Fix: with a page cache (Hummingbird, WP Rocket, LiteSpeed and others), turning Turnstile on left visitors seeing the old cached form without the Turnstile widget. Their first signup failed silently, though the form said "Check your inbox". Changing Turnstile keys or the name-field settings now clears the page cache of the common cache plugins.
* Fix: with Turnstile on, Subscribe stays disabled until the Turnstile check is complete, and a failed check now says "Please complete the verification check and try again" instead of claiming an email was sent. The message is the same whatever address is entered.

= 0.10.2 =
* Security: hardening from a security review. Failed Turnstile checks now count toward the per-IP signup limit, so they can't be used to make unlimited verification requests. IPv6 visitors are rate-limited per /64 network rather than per address. If a post is made password-protected while its notification is still sending, the remaining emails are cancelled. Resubmitting a pending address no longer overwrites a name already given (empty names are still filled in). The first confirmation email now counts toward the limit of three per address per day. Subscriber link pages send no-referrer, no-framing and nosniff headers. A privacy erasure also removes queued new/unsubscribed alerts about that address. The editor's "don't send" flag now checks permission for the specific post.

= 0.10.1 =
* Fix: the Subscribe button text was small. The button now uses your theme's button style where the theme has one (block themes), and otherwise at least matches the surrounding text size.

= 0.10.0 =
* New: Edit on the Subscribers screen (or click an address) to change a subscriber's email, first name and last name. Saved changes apply at once, with no confirmation email and no alert. Changing the address stops links in earlier emails from working.

= 0.9.0 =
* New: in HTML emails, the site name links to your site wherever it appears: {site_name} in the intro, signoff, footer and postal address, and in the confirmation and "already subscribed" emails. The subject, the button and plain-text emails are unchanged.

= 0.8.1 =
* Change: "Post body" now defaults to everything up to the "More" block (or the excerpt if the post has none). Sites that already saved their settings keep their choice.

= 0.8.0 =
* New: choose how much of the post goes in notification emails (Settings > Subscribe and Notify > Email > Post body): the excerpt (default, as before), everything up to the "More" block, or the entire post. Longer text is sent as plain paragraphs, without formatting, links or images. A post with no "More" block sends its excerpt.
* Change: on the settings page, Subject now comes before Greeting.

= 0.7.0 =
* New: optional signoff (Settings > Subscribe and Notify > Email > Signoff), shown below the button in post notification emails, for example "Ngā mihi" with your name on the next line. Empty by default.

= 0.6.2 =
* Change: a confirmation link opened by someone already subscribed now says "You're already subscribed".
* New: when someone already subscribed signs up again, the form still answers as usual (so it never reveals who is subscribed), and they're emailed "You're already subscribed" with a link to manage their subscription. Limited to 3 a day per address.
* Change: the confirmation link now confirms without an extra click in a normal browser. Opening the link still never confirms by itself (so email security scanners can't subscribe people); a small script presses the button for you, and the button remains if JavaScript is off.

= 0.6.1 =
* Change: the default "Emails per batch" is now 20 (was 50), for gentler sending. Sites that saved the settings page keep their saved value.

= 0.6.0 =
* New: subscriber alerts. You get an email when someone confirms a subscription or unsubscribes (on by default; Settings > Subscribe and Notify > Sender > Subscriber alerts). Alerts go to the address you set there, else your Reply-To, else From email, else the site's administration email. Your own imports, additions and deletions don't send alerts.
* Change: "Ask for last name on the signup form" is now on by default.
* Uninstall now also removes confirmation and alert emails still waiting to be sent.
* Upgrade note: every site starts sending subscriber alerts after updating, to the address shown under Settings > Subscribe and Notify > Sender. Sites that haven't saved the settings page since 0.4.0 also start showing the last-name field. Untick either there if you don't want them.

= 0.5.0 =
* New: optional From name, From email and Reply-To for this plugin's emails (Settings > Subscribe and Notify > Sender). Empty fields leave your site's or SMTP plugin's defaults alone. The settings page warns when the From email isn't on your site's domain, and when WP Mail SMTP is forcing its own From.

= 0.4.0 =
* New: optional last name on the signup form (setting "Ask for last name on the signup form", off by default). It is stored with the subscriber, shown in the admin list and CSV export, editable on the manage page, and not used in emails.

= 0.3.1 =
* Security: Automatic no longer reads X-Forwarded-For behind a local proxy, because a proxy that doesn't append to it passes the client's value through. It shows a warning there instead; choose "Behind another proxy or load balancer" if your proxy appends to X-Forwarded-For.
* "Behind another proxy or load balancer": when the hop your proxy recorded is a Cloudflare edge (Cloudflare in front of a load balancer), the visitor IP comes from Cloudflare's CF-Connecting-IP. Addresses further left in X-Forwarded-For are never used.
* IPv4-mapped IPv6 connection addresses (::ffff:a.b.c.d) are recognised. Malformed custom Cloudflare ranges never match.
* Upgrade note: if you chose "Behind another proxy or load balancer" before 0.3.0, check the settings page and confirm the IP shown for it is yours. Sites that ever saved the settings page under 0.1 or 0.2 stay on Direct; switch to Automatic if you never chose deliberately.

= 0.3.0 =
* New: "Automatic" visitor IP source, now the default. It trusts Cloudflare's header only when the connection really comes from Cloudflare, and reads X-Forwarded-For only behind a local proxy. The settings page shows what it detected.
* Security: the "Other proxy" option now uses the rightmost public X-Forwarded-For address instead of the first, which visitors could forge to evade the signup rate limit.
* Upgrade note: sites that never saved the IP source setting switch to Automatic; sites that chose an option keep it.

= 0.2.0 =
* New: optional first name on the signup form, stored with the subscriber and editable on the manage page.
* New: configurable greeting with `{first_name}`, also available in the intro and footer.
* New: CSV import and export of subscribers on the Subscribers screen.
* Upgrade note: existing sites will start each email with the default greeting "Hi {first_name}," (or "Hi," when there is no name). Change or clear it under Settings > Subscribe and Notify.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 0.6.0 =
Subscriber alerts are on after updating: the site owner is emailed when someone subscribes or unsubscribes. Turn them off, or change the address, under Settings > Subscribe and Notify > Sender.

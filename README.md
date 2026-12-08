# Simplest Email Subscribe and Notify

A WordPress plugin that does one thing: visitors subscribe by email, and get a message with a link when you publish a new post. Multisite compatible. MIT licensed.

Simplicity is the governing value. When in doubt, it is left out.

## What it does

- Subscribe form via `[sesan_subscribe]` or the `sesan/subscribe` block ("Email Subscribe" in the inserter). The form posts to `wp-admin/admin-post.php`, which must be reachable by logged-out visitors; some wp-admin hardening blocks it.
- Double opt-in by email; signed links, no accounts. Opening a link never changes anything by itself (email security scanners open links); actions need a POST. On the confirm page a small script submits the form for real browsers, so people don't need an extra click, with the button as a no-JavaScript fallback. Scanners that run JavaScript could still confirm; this is the trade-off for one less click. Confirm and change-of-address links expire after 48 hours; Manage and Unsubscribe links don't expire.
- One notification per post, queued and sent in batches by WP-Cron through `wp_mail()`. Each run sends one batch ("Emails per batch", default 20) and runs are about a minute apart, so 1,000 subscribers take about 50 minutes. Lower the batch size for a slower trickle. A failed email is tried up to 3 times. If the post is unpublished or given a password while sending, the remaining emails are cancelled.
- Every notification has visible Unsubscribe and Manage links plus `List-Unsubscribe` and `List-Unsubscribe-Post` (RFC 8058) headers.
- Unsubscribing deletes the subscriber row. Unconfirmed signups are purged after 7 days.
- Always-on anti-abuse: honeypot, minimum form time, and rate limits of 5 signups per hour per IP (IPv6 counted per /64 network) and 3 emails per day per address. Optional Cloudflare Turnstile.
- Identical signup response for new, pending and active addresses (no enumeration).
- Admin: Settings > Subscribe and Notify (with a "Send test email" button that emails you), and a top-level Subscribers menu. On Subscribers, search and filter by status; add a subscriber (they get a confirmation email, unless you tick "Already consented — skip confirmation"); edit a subscriber's email and names (same fields as their manage page) or delete them. Admin edits apply when saved, with no confirmation email or alert. Per-post "Don't notify subscribers" toggle with send status and a "Retry failed" button.
- Subscriber alerts (default on): an email when someone confirms or unsubscribes, with the site name in the subject, their name, address, the new subscriber count and a link to the Subscribers screen. Sent to the alert address, else Reply-To, else From email, else the site's administration email. Admin imports, additions and deletions don't alert.
- Optional sender details (Settings > Subscribe and Notify > Sender): From name, From email and Reply-To, applied only to this plugin's emails. The page warns if the From email isn't on the site's domain (a deliverability risk) or if WP Mail SMTP is forcing its own From. Other SMTP plugins and connected-account mailers (Gmail, Outlook) may also replace the From address.
- Optional first name on the signup form (setting "Ask for first name on the signup form", default on) and optional last name ("Ask for last name on the signup form", default on). Subscribers can change them on the manage page. The last name is for knowing who your subscribers are; it isn't used in emails.
- Configurable greeting (setting "Greeting", default `Hi {first_name},`) at the top of each email. Empty means no greeting line. Without a first name, `{first_name}` and the spaces and commas before it are removed, so `Kia ora {first_name}` becomes `Kia ora`. Confirmation emails for new signups use the greeting without a name. `{first_name}` placed first in a sentence (`{first_name}, welcome`) leaves `, welcome` when there is no name, so use it only in the greeting.
- Post body (setting "Post body", default up to the More block): the excerpt, everything up to the More block (or the excerpt if there is none), or the entire post. Sent as plain paragraphs: headings, paragraphs, line breaks and list items keep their breaks; formatting, links, images, shortcodes, scripts and styles are dropped. Embeds show as their URL.
- In HTML emails `{site_name}` links to the site's home page (grey in the footer), as does the site name in confirmation and "already subscribed" emails. Not in the subject or the button label, and not in the plain-text part.
- Optional signoff (setting "Signoff", default empty): one or more lines shown below the button in post notification emails, such as `Ngā mihi` and a name. Placeholders like `{site_name}` work. Not used in confirmation emails.
- CSV import and export on the Subscribers screen (see below).
- Privacy policy text, data exporter and eraser. Uninstall removes all data on every site.

## What it does not do

No open or click tracking, no categories or digests, no multiple lists, no network-wide settings, no SMTP of its own, no raw HTML templates, no newsletters unrelated to a post. It never notifies for posts first published before activation, imports, password-protected posts, pages or custom post types.

## Email delivery

Mail goes through `wp_mail()`. Use an SMTP plugin (WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP); the settings page warns if none is detected. Without one, the plugin passes its own emails to the server's `sendmail_path` program (when usable) so the one-click `List-Unsubscribe` header is not garbled by PHP `mail()`. See "Filters" below to turn that off.

If an already-subscribed address signs up again, the form gives the same answer as for anyone else and the person is emailed "You're already subscribed" with their manage link. This shares the limit of 3 emails per address per day with signup confirmations, including the first one. Confirmation emails (signup, admin invite, change of address, already subscribed) are not sent during the request that triggers them, so response time does not reveal whether an address is already subscribed. They go out via WP-Cron, typically within a minute, or immediately when WP-Cron runs on page load.

## Filters and placeholders

- `sesan_use_sendmail` (bool, default `true`): return `false` to leave PHP `mail()` alone instead of switching the plugin's own emails to `sendmail_path`.
- `sesan_sendmail_path` (string): the sendmail command to use. Defaults to `sendmail_path` when it is set, `popen()` is available, the binary is inside `open_basedir` (if set) and executable; otherwise `''`, which means no switch.
- `sesan_purge_page_cache` (action): fires when settings that change the signup form are saved. Hook it to clear a page cache the plugin doesn't know about.
- `sesan_turnstile_hostnames` (string[]): hostnames a Turnstile token may be solved on. Defaults to the hosts of the site and WordPress addresses; add one if the form is served on another domain.
- `sesan_smtp_plugin_active` (bool): whether a mail plugin is handling delivery. Detected for the four plugins named above; return `true` to hide the settings page's "no SMTP plugin" warning when you use a different one.

Placeholders in the subject, intro, button label, footer and postal address: `{site_name}`, `{post_title}`, `{post_url}`, `{post_excerpt}`, `{manage_url}`, `{unsubscribe_url}`. Unknown placeholders are left as typed. `{first_name}` is also available in the greeting, intro and footer.

## CSV import and export

Subscribers > "Import subscribers" takes a CSV of up to 2 MB (comma, semicolon or tab separated). Save it as UTF-8; files saved by Excel in Windows-1252 are converted automatically; other encodings should be saved as UTF-8 first. The first row must be a header; matching ignores case, spaces, `_` and `-`:

- email: `email`, `e-mail`, `emailaddress`, `mail`, `subscriberemail`
- first name: `firstname`, `first`, `givenname`, `fname`
- last name: `lastname`, `last`, `surname`, `familyname`, `lname`
- full name: `name`, `fullname`, `subscribername` (split at the first space, only when there are no separate first/last columns)
- status: `status`, `subscriberstatus`, `state`

A full-name column next to a last-name column (and no first-name column) is used as the first name, unsplit. If the file has a status column, only rows marked active, subscribed or confirmed are imported; unsubscribed, bounced and unconfirmed rows are skipped. If an address appears more than once and any of its rows is marked not active, the address is skipped.

Imported people are active immediately and receive no email: consent is assumed, so import only people who agreed. Existing subscribers keep their status and only have missing names filled in. Invalid and duplicate rows are skipped, and a summary notice is shown. If the import page says 'The link you followed has expired', the file was larger than your server's upload limit.

"Export CSV" downloads `email,first_name,last_name,status,subscribed,confirmed` as UTF-8 with a BOM. Cells that start with `=`, `+`, `-`, `@`, tab, CR or LF are prefixed with `'` to defuse spreadsheet formulas.

## Server cron

WP-Cron triggered by page loads is unreliable for timed batches. Disable it and use the server's cron.

In `wp-config.php`:

```php
define( 'DISABLE_WP_CRON', true );
```

Warning: with `DISABLE_WP_CRON` set and no server crontab, nothing is ever sent, not even confirmation emails.

Single site crontab:

```
* * * * * wp --path=/path cron event run --due-now
```

Multisite (each site has its own queue, so loop the sites):

```
* * * * * for u in $(wp --path=/path site list --field=url); do wp --path=/path --url="$u" cron event run --due-now; done
```

## Visitor IP source

The rate limit needs the visitor's real IP. Setting "Visitor IP source" defaults to **Automatic**, which only uses signals a visitor can't forge:

- If the connection comes from one of Cloudflare's published edge ranges, the plugin uses `CF-Connecting-IP`. A `CF-Connecting-IP` header from anywhere else is ignored.
- Otherwise it uses the connection address (`REMOTE_ADDR`).
- If the connection comes from a private or loopback address and an `X-Forwarded-For` header is present (a local reverse proxy or load balancer), Automatic still uses the connection address and the settings page shows a warning. It can't tell whether your proxy appends the real visitor address to `X-Forwarded-For` or passes the client's value through, so it doesn't guess. If yours appends (nginx `$proxy_add_x_forwarded_for`, and the Apache and HAProxy defaults do), choose **Behind another proxy or load balancer**.

The settings page shows what Automatic detected and the IP each option sees for you. Manual options:

- **Directly from the connection:** `REMOTE_ADDR`.
- **Behind Cloudflare:** `CF-Connecting-IP`, trusted from any peer. Lock your origin to Cloudflare's IPs, or a client can forge it.
- **Behind another proxy or load balancer:** the rightmost public `X-Forwarded-For` address (the one your proxy appended); if that hop is a Cloudflare edge, `CF-Connecting-IP` instead. Only choose it if your proxy appends to `X-Forwarded-For`, or a client can forge it.

If your server already restores the real IP (Apache `mod_remoteip`, nginx `real_ip`), Automatic sees a direct connection and does the right thing. Cloudflare's ranges are bundled with the plugin and updated in releases. Override them with the `sesan_cloudflare_ranges` filter if needed.

## Cloudflare Turnstile (optional)

Off by default. The always-on checks stop simple bots, and double opt-in means a bot can never actually subscribe anyone, but a determined bot can still make your site send confirmation emails to addresses it doesn't own. The minimum-form-time check needs JavaScript, so it is skipped for visitors (and bots) without it. If you see signups you didn't expect, turn Turnstile on.

With a site key and secret key set, the form loads `https://challenges.cloudflare.com/turnstile/v0/api.js` and the server verifies tokens at `https://challenges.cloudflare.com/turnstile/v0/siteverify`. Verification sends Cloudflare the Turnstile response token and the visitor's IP address. Nothing is sent to Cloudflare if the keys are not set.

The server accepts a token only if siteverify answers `success: true`, the `hostname` is the site's own (home or WordPress address, ignoring case and a leading `www.`), and the `action` is `sesan-subscribe` (set on the widget with `data-action`). Cloudflare's dummy test secrets (`1x…AA`, `2x…AA`, `3x…AA`) skip the hostname and action checks, because their answers carry fixed values; use them for local testing only.

With Turnstile on, the Subscribe button stays disabled until the widget has a token. A failed check redirects with `?sesan_subscribed=verify` and asks the visitor to try again. Unlike the honeypot and timing checks, this isn't silent, but the answer doesn't depend on the address, so it reveals nothing about who is subscribed.

Changing the Turnstile keys or the "Ask for first/last name" settings changes the form's HTML, so the plugin clears page caches: Hummingbird, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, Cache Enabler, Breeze and SiteGround Optimizer. Other caches can hook `sesan_purge_page_cache`. Otherwise, a cached page without the widget makes every first signup fail.

- [Cloudflare website terms](https://www.cloudflare.com/website-terms/)
- [Cloudflare privacy policy](https://www.cloudflare.com/privacypolicy/)

## Known limitations

- On multisite, deleting a site where the plugin was activated only on that site (not network-wide) leaves its two `sesan_` tables behind, because the plugin is not loaded when the network admin deletes the site. Drop them by hand if needed.

## Development

The shipped plugin is in `plugin/`. Everything else is dev tooling. Docker is required; PHP runs inside wp-env.

```
npm install
npm run env:start          # start wp-env and install composer dev dependencies
npm run test:php           # PHPUnit, single site
npm run test:php:multisite # PHPUnit, multisite
npm run lint:php           # PHPCS with WordPress Coding Standards
npm run plugin-check       # WordPress Plugin Check
npm run env:stop
```

### Local email

The development site (http://localhost:8888) never sends real email. `.wp-env.json` maps `dev/mu-plugins/` into its `wp-content/mu-plugins/`, where `sesan-mail-log.php` appends every outgoing email, as raw MIME, to `wp-content/uploads/sesan-mail.log` and then discards it. It also sets the From address to `wordpress@example.test`, because PHPMailer rejects `localhost` as a sender domain. Only the development site loads it: the tests site captures mail through the WordPress test suite, and `bin/deploy.sh` ships only `plugin/`.

To read the log, or to empty it:

```
npx wp-env run cli cat wp-content/uploads/sesan-mail.log
npx wp-env run cli rm wp-content/uploads/sesan-mail.log
```

Confirmation emails and alerts are sent by WP-Cron, so they arrive in the log after the next cron run (any page load, or `npx wp-env run cli wp cron event run --due-now`).

### Icon

The plugin icon is in `logos/export/`: `logo.svg` plus PNGs from 16 to 2048px. `logos/export/wordpress-org/` holds `icon.svg`, `icon-128x128.png` and `icon-256x256.png` for the wordpress.org SVN `assets/` folder; they are not part of `plugin/`.

To regenerate the translation template:

```
npx wp-env run cli wp i18n make-pot wp-content/plugins/simplest-email-subscribe-and-notify wp-content/plugins/simplest-email-subscribe-and-notify/languages/simplest-email-subscribe-and-notify.pot
```

## License

MIT. See `LICENSE` (identical to `plugin/LICENSE`).

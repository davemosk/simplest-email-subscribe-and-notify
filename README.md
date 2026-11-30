# Simplest Email Subscribe and Notify

A WordPress plugin that does one thing: visitors subscribe by email, and get a message with a link when you publish a new post. Multisite compatible. MIT licensed.

Simplicity is the governing value. When in doubt, it is left out.

## What it does

- Subscribe form via `[sesan_subscribe]` or the `sesan/subscribe` block.
- Double opt-in by email; signed links, no accounts.
- One notification per post, queued and sent in batches by WP-Cron through `wp_mail()`.
- Every notification has visible Unsubscribe and Manage links plus `List-Unsubscribe` and `List-Unsubscribe-Post` (RFC 8058) headers.
- Unsubscribing deletes the subscriber row. Unconfirmed signups are purged after 7 days.
- Always-on anti-abuse: honeypot, minimum form time, per-IP rate limit. Optional Cloudflare Turnstile.
- Identical signup response for new, pending and active addresses (no enumeration).
- Admin: Settings > Subscribe and Notify, and a top-level Subscribers menu. Per-post "Don't notify subscribers" toggle with send status and retry.
- Privacy policy text, data exporter and eraser. Uninstall removes all data on every site.

## What it does not do

No open or click tracking, no categories or digests, no multiple lists, no network-wide settings, no SMTP of its own, no raw HTML templates, no CSV import/export, no newsletters unrelated to a post. It never notifies for posts first published before activation, imports, password-protected posts, pages or custom post types.

## Email delivery

Mail goes through `wp_mail()`. Use an SMTP plugin (WP Mail SMTP, FluentSMTP, Post SMTP, Easy WP SMTP); the settings page warns if none is detected. Without one, the plugin passes its own emails to the server's `sendmail_path` program (when usable) so the one-click `List-Unsubscribe` header is not garbled by PHP `mail()`. The `sesan_use_sendmail` filter disables that.

Confirmation emails (signup, admin invite, change of address) are not sent during the request that triggers them, so response time does not reveal whether an address is already subscribed. They go out via WP-Cron, typically within a minute, or immediately when WP-Cron runs on page load.

## Server cron

WP-Cron triggered by page loads is unreliable for timed batches. Disable it and use the server's cron.

In `wp-config.php`:

```php
define( 'DISABLE_WP_CRON', true );
```

Single site crontab:

```
* * * * * wp --path=/path cron event run --due-now
```

Multisite (each site has its own queue, so loop the sites):

```
* * * * * for u in $(wp --path=/path site list --field=url); do wp --path=/path --url="$u" cron event run --due-now; done
```

## Visitor IP source

The rate limit needs the visitor's real IP. Setting "Visitor IP source" has three options: Direct (`REMOTE_ADDR`, the default), Cloudflare (`CF-Connecting-IP`) and Other proxy (first address in `X-Forwarded-For`). The settings page shows the IP each option sees for you.

- If your server already restores the real IP (Apache `mod_remoteip`, nginx `real_ip`), leave it on Direct.
- When you use a header option, lock the origin server to accept traffic only from the proxy. Otherwise anyone can forge the header and evade the rate limit.

## Cloudflare Turnstile (optional)

Off by default. With a site key and secret key set, the form loads `https://challenges.cloudflare.com/turnstile/v0/api.js` and the server verifies tokens at `https://challenges.cloudflare.com/turnstile/v0/siteverify`.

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

To regenerate the translation template:

```
npx wp-env run cli wp i18n make-pot wp-content/plugins/simplest-email-subscribe-and-notify wp-content/plugins/simplest-email-subscribe-and-notify/languages/simplest-email-subscribe-and-notify.pot
```

## License

MIT. See `plugin/LICENSE`.

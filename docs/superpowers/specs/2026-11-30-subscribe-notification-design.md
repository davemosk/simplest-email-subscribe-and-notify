# Simplest Email Subscribe and Notify — Design

Date: 2026-11-30
Source: `spec.md` plus design conversation.

## Name

- Display name: **Simplest Email Subscribe and Notify**
- Slug / text domain: `simplest-email-subscribe-and-notify`
- Code prefix (functions, options, tables, meta, hooks): `sesan_`

## Intent

A WordPress plugin (multisite-compatible) that does exactly one thing: lets
people subscribe by email to a site, and emails them a link when a new post is
published. Existing tools (Icegram Express etc.) are expensive and
over-engineered marketing suites; this is the opposite. It will be open-sourced,
so it must be easy to install, audit, and contribute to.

**Simplicity is the governing value.** When in doubt, leave it out.

## Goals

- Visitors subscribe with an email address; double opt-in by email.
- On first publication of a standard post, every active subscriber gets an
  email with the post title, excerpt and link.
- Subscribers can unsubscribe (one click) or change their email address.
- Site admins configure a handful of settings, add subscribers manually, and
  remove subscribers.
- Robust against XSS, CSRF, SQL injection, header injection, signup abuse and
  email enumeration.

## Non-goals (may come later, not now)

- Open/click tracking of any kind (data model should not preclude adding
  per-post aggregate counts later).
- Category or tag selection, digests, multiple lists.
- Network-wide (multisite) settings or shared subscriber lists.
- Our own SMTP configuration.
- Custom/raw HTML templates.
- CSV import/export, newsletters/campaigns not tied to a post.

## Anti-goals (failure even if it works)

- Turning into a marketing suite: segments, automations, analytics dashboards.
- An admin needing to configure more than a few fields to get it working.
- Revealing whether a given email address is subscribed.
- Admin-editable content able to inject markup or script into emails or pages.

## Constraints

- Each site in a multisite network is fully independent: own subscribers,
  own settings, own template. No network-level settings screen. Must work on
  single-site installs too.
- No third-party PHP dependencies, no Composer, no JS build step.
- Expected scale: under 1,000 subscribers per site. Server cron is available.
- **Open-source ready from day one.** Code must pass the WordPress Coding
  Standards (PHPCS + WPCS, including the security sniffs) and the official
  Plugin Check tool with no errors; ship a WordPress.org-format `readme.txt`,
  a `LICENSE` file, license headers, and full translation readiness. The
  license is **MIT** (permissive and GPL-compatible, as WordPress.org
  requires).
- Email transport is whatever `wp_mail()` is configured to use. On the target
  server that is WP Mail SMTP Lite (already working, keep using it).

## Approaches considered

1. **WordPress-native, zero dependencies (chosen).** Custom tables for
   subscribers and send queue, WP-Cron batch sending, `wp_mail()` for delivery.
   Smallest, most auditable, no packaging issues.
2. Same, but Action Scheduler for the queue. Built-in retries and job UI, but a
   heavy dependency with version-conflict risk for a sub-1,000 queue.
3. Composer + Symfony Mailer. Nicer mail code, but needs a build step, risks
   dependency conflicts with other plugins, raises contributor friction.

**SMTP decision:** originally the spec called for configurable SMTP server and
credentials in this plugin. Decided instead to send via `wp_mail()` and rely on
an SMTP plugin (WP Mail SMTP, FluentSMTP, Post SMTP…). This removes the
plugin's most sensitive stored secret and avoids double configuration. The
spec's requirement is met via the SMTP plugin. Trade-off accepted: notification
mail shares sender reputation with the site's transactional mail.

## Decided design

### Subscribers

- Subscribers are email addresses only — **not** WordPress user accounts.
- Statuses: `pending` (awaiting confirmation) and `active`.
- **Unsubscribing deletes the row** (data minimisation; re-subscribing is just a
  new signup). Pending rows unconfirmed after 7 days are purged by cron.
- Every action a subscriber takes is authorised by a signed link sent by email.

### Signed links

- HMAC-SHA256 over `action | subscriber_id | payload | expiry`, keyed with a
  WordPress salt combined with a random per-subscriber secret stored on the
  row. Regenerating the secret invalidates all of that subscriber's links.
  Compare with `hash_equals()`.
- Confirm-signup and confirm-email-change links expire (48 hours).
- Unsubscribe and manage links in notification emails do not expire (they
  must keep working in old emails). They die when the row is deleted.

### Signup

- Form available as shortcode `[sesan_subscribe]` and as a simple block
  (block registered without a build step, server-rendered). Email field +
  button.
- Anti-bot, always on: hidden honeypot field; minimum time between form load
  and submit; per-IP rate limit (default 5 signups/hour, stored as transients
  keyed by a hash of the IP).
- **Visitor IP source** (per-site setting, since some sites are behind
  Cloudflare and some aren't): "Direct" (default, uses `REMOTE_ADDR`),
  "Cloudflare" (`CF-Connecting-IP`), or "Other proxy" (first address in
  `X-Forwarded-For`). Default is Direct because trusting a header on a site
  not behind a proxy lets bots forge it. The settings page shows the IP it
  currently sees for the admin, so a wrong choice is obvious. README notes:
  if the server already restores the real IP (e.g. Apache `mod_remoteip`,
  nginx `real_ip`), leave it on Direct; when using a header option, the origin
  server should only accept traffic from the proxy.
- *(Builder-check call)* Timing token and page caching: a signed timestamp in
  cached HTML would be the cache-build time, defeating the check. So a few
  lines of plain JS (no build step) fetch a fresh signed timestamp from a small
  endpoint when the form loads. Without JS the form still submits; the timing
  check is simply skipped and the honeypot and rate limits still apply.
- Optional Cloudflare Turnstile: if admin enters site key + secret key, the
  widget is shown and verified server-side via `wp_remote_post`. Off by default.
- The response is **always identical** ("Check your inbox to confirm") whether
  the address is new, pending or already active — no enumeration.
  - New → create pending row, send confirmation email.
  - Pending → resend confirmation (per-address limit: 3 per 24h).
  - Active → send nothing.
- Because the form appears on cached public pages, it does not rely on
  WordPress nonces (they break under page caching). CSRF on signup is low-impact
  since it can only trigger a confirmation email; the anti-bot checks and rate
  limits are the defence.

### Manage subscription page

- Reached via the signed "Manage subscription" link in every notification.
- Offers: **Unsubscribe**, and **Change email address**.
- Changing email sends a confirmation link to the *new* address; the change
  takes effect only when that link is clicked. Must not allow changing to an
  address already subscribed (respond generically, no enumeration).
- Actions on this page are POSTs (so mail-scanner link prefetching can't
  trigger them).

### Unsubscribe

- Every notification includes a visible unsubscribe link and the headers
  `List-Unsubscribe: <https://…>` and
  `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (Gmail/Yahoo bulk-sender
  requirement).
- A **POST** to the one-click URL unsubscribes immediately (RFC 8058).
- A **GET** of the visible link shows a page with a single "Unsubscribe"
  button, so link scanners following URLs don't unsubscribe people.

### Notification trigger

- Fires on `transition_post_status` when a post of type `post` moves to
  `publish` from any non-publish status (covers scheduled posts going live).
- Only once per post ever: guarded by post meta `_sesan_notified`.
  Updates, re-publishing, pages and custom post types never trigger.
- Password-protected posts do not trigger.
- *(Builder-check call)* Posts whose original publish date is before the
  plugin was activated never trigger (covers old posts moved to draft and
  re-published), and nothing triggers while an import is running
  (`WP_IMPORTING`). This protects against emailing the whole list by mistake.
- Per-post "Don't notify subscribers" checkbox (classic meta box, which also
  appears in the block editor; stored as post meta `_sesan_skip`).
- On trigger: insert one queue row per active subscriber (unique on
  post + subscriber to prevent duplicates). Publishing never waits on mail.

### Sending

- Queue processed by WP-Cron on a one-minute custom interval. A lock
  (transient) prevents overlapping runs.
- Batch size configurable, default 50 per run (~20 minutes for 1,000).
- Each email sent individually via `wp_mail()` (personal unsubscribe links).
- Failures retried up to 3 times on later runs, then marked failed with the
  last error recorded (captured from the `wp_mail_failed` action).
- If a subscriber unsubscribes while a send is in progress, their pending
  queue rows are dropped.
- README recommends disabling WP-Cron page-load triggering and running
  `wp cron event run --due-now` (or hitting `wp-cron.php`) from server cron
  every minute. On multisite this must run per site (document a loop over
  `wp site list`).

### Email template

- One fixed, mobile-friendly HTML layout shipped with the plugin, plus an
  auto-generated plain-text alternative (multipart).
- Admin-editable fields: subject, intro text, button label, footer text. These
  are **plain text** (tags stripped; line breaks preserved).
- **Mandatory unsubscribe footer.** Every email sent to a subscriber carries a
  footer with an unsubscribe link and a manage-subscription link (legally
  required in many countries, e.g. CAN-SPAM, GDPR/ePrivacy, CASL). The footer
  *text* is configurable, but the links are rendered by the fixed layout and
  cannot be removed or broken by editing it. Default footer text: "You're
  receiving this because you subscribed to {site_name}."
- Optional "Sender postal address" setting, shown in the footer when filled in
  (CAN-SPAM requires one for commercial email; blog notifications are arguably
  not commercial, so optional, off by default).
- Confirmation emails go to people who are not yet subscribed, so instead of an
  unsubscribe link they say "If you didn't request this, ignore this email —
  you won't be subscribed."
- Placeholders: `{site_name}`, `{post_title}`, `{post_url}`, `{post_excerpt}`,
  `{manage_url}`, `{unsubscribe_url}`.
- All substituted values are escaped for their context (HTML-escaped in the
  HTML part, URLs via `esc_url`). Subject has newlines stripped (header
  injection).
- Confirmation emails (signup, email change) use the same layout with fixed,
  translatable wording.
- From name/address: whatever `wp_mail()` / the SMTP plugin is configured with;
  the plugin does not set its own.

### Admin (capability `manage_options`, per site)

- **Settings page:** batch size, Turnstile site/secret keys, visitor IP
  source, template fields, sender postal address (optional),
  a "Send test email" button (sends a sample notification to the current
  admin), and a warning if no known SMTP plugin is active.
- **Subscribers page:** list table with search, status, date subscribed;
  delete (unsubscribe) single and bulk; "Add subscriber" form. Admin-added
  subscribers get a confirmation email by default; an "Already consented —
  skip confirmation" checkbox makes them active immediately.
- **Per-post send status** in the post's meta box after publishing:
  "Sent X of Y, Z failed", with a "Retry failed" button.
- All admin forms use nonces and capability checks; all queries via
  `$wpdb->prepare`; all output escaped.

### Multisite

- Tables are per site (`{$wpdb->prefix}sesan_subscribers`,
  `{$wpdb->prefix}sesan_queue`).
- On network activation, create tables for every site; create them for new
  sites via `wp_initialize_site`; drop them on `wp_uninitialize_site`.
- Uninstall (`uninstall.php`) removes tables, options and post meta for every
  site.

### Privacy

- Register suggested privacy-policy text (`wp_add_privacy_policy_content`).
- Register personal-data exporter and eraser for subscriber email addresses.

## Left to the builder

- Minimum PHP/WP versions (suggest PHP 8.0, WP 6.2).
- Exact table columns and indexes, within the model above.
- Whether front-end endpoints use `admin-post.php`, REST routes, or a query
  var; and how the manage/unsubscribe pages render (a minimal standalone page
  showing the site name is fine).
- Excerpt generation (use the post's excerpt, else a trimmed version of the
  content).
- Exact HTML layout, within "simple, clean, works in major mail clients".
- Test setup (PHPUnit with the WordPress test suite is expected; queue,
  signed links, trigger rules and escaping must be covered).
- Translation readiness (text domain, `__()` throughout).

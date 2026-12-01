# Security Review: Simplest Email Subscribe and Notify (`0.10.1`)

**Review date:** 2026-12-01  
**Target:** `plugin/` (`simplest-email-subscribe-and-notify.php` and included modules, templates, blocks, and assets)  
**Method:** Static source-code review. Automated checks (`phpunit`, `phpcs`, `plugin-check`) were not run because shell command execution was unavailable in this environment (`permission denied`).

---

## Executive Summary

The plugin has a compact codebase and strong baseline security engineering:

- **SQL injection:** Queries in `Sesan_Subscribers`, `Sesan_Queue`, `Sesan_Install`, and `Sesan_Admin_Subscribers` consistently use `$wpdb->prepare()`, `$wpdb->insert()`/`update()`/`delete()`, `$wpdb->esc_like()`, and strict whitelists for `orderby`, `order`, and `status`.
- **Signed subscriber links:** `Sesan_Links` signs URLs using HMAC-SHA256 (`wp_salt('auth') . $sub->secret` with 32-byte `random_bytes` per subscriber), compares signatures with `hash_equals()`, uses unambiguous `|`-delimited fields with whitelisted actions and integer IDs/expiries, expires `confirm` and `change` links after 48 hours, and rotates `secret` on email change.
- **POST-only mutations & anti-enumeration:** `Sesan_Pages::dispatch()` restricts all state changes to `POST` and validates scalar types on query/post inputs. `Sesan_Signup` returns uniform responses (`sesan_subscribed=1`) and dispatches confirmation/already-subscribed emails asynchronously via WP-Cron to prevent address enumeration, and validates `redirect_to` via `wp_validate_redirect()` and `wp_safe_redirect()`.
- **XSS & email header injection:** Output across HTML emails, standalone pages, and admin screens consistently uses `esc_html()`, `esc_attr()`, `esc_url()`, and `esc_textarea()`. Post content in emails is stripped to plain text (`wp_strip_all_tags()`) before HTML escaping. Subjects, `from_name`, and `List-Unsubscribe` strip CR/LF (`>` as well for `List-Unsubscribe`), and `from_email`/`reply_to` are validated with `is_email()`.
- **Authorization & nonces:** Admin handlers in `Sesan_Admin_Settings`, `Sesan_Admin_Subscribers`, and `Sesan_Trigger` enforce `manage_options` or `edit_post` capabilities and verify nonces (`check_admin_referer()`, `wp_verify_nonce()`). The Turnstile secret key is never echoed in settings HTML.
- **CSV & IP source handling:** CSV imports enforce a 2 MB size cap, check `is_uploaded_file()`, and use RFC 4180 parsing; CSV exports prefix spreadsheet formula triggers (`=`, `+`, `-`, `@`, `\t`, `\r`) with `'`. In `Automatic` IP mode, `Sesan_Guard` trusts `CF-Connecting-IP` only when `REMOTE_ADDR` matches Cloudflare's CIDR ranges.

---

## Findings

### Medium

#### 1. Timing token (`sesan_t`) can be bypassed by omitting it, and issued tokens are stateless/replayable

- **Locations:**
  - `plugin/includes/class-sesan-signup.php` (`Sesan_Signup::process()`, line 197)
  - `plugin/includes/class-sesan-guard.php` (`Sesan_Guard::issue_time_token()`, lines 283–286; `Sesan_Guard::check_time_token()`, lines 294–308)
  - `plugin/assets/signup.js`
- **Details:**
  1. `Sesan_Guard::check_time_token('')` returns `null`, and `Sesan_Signup::process()` only blocks when `false === Sesan_Guard::check_time_token($get('sesan_t'))`. Any automated client that omits `sesan_t` or sends an empty string bypasses the 3-second minimum form-time check completely. (Allowing `null` accommodates no-JS visitors, since `sesan_t` is populated asynchronously by `assets/signup.js`.)
  2. `issue_time_token()` generates a global timestamp HMAC (`$ts . '.' . hash_hmac('sha256', "time|$ts", wp_salt('nonce'))`) valid from `3` seconds to `DAY_IN_SECONDS` (`86400`s) with no client binding or single-use tracking. A bot can fetch `/wp-json/sesan/v1/form-token` once, wait 3 seconds, and replay that single token for 24 hours across arbitrary IPs and emails.
- **Remediation:**
  - Evaluate whether submissions without `sesan_t` should be allowed when Turnstile is not enabled; if JS is required or an initial server-rendered token is feasible (depending on page caching), reject missing tokens.
  - Bind the timing token HMAC to a coarse client attribute (such as IP or IP prefix) and/or enforce single-use via a short-lived transient if stronger replay resistance is desired.

---

### Low

#### 2. Turnstile verification runs before IP rate limiting (worker/resource exhaustion risk)

- **Location:** `plugin/includes/class-sesan-signup.php` (`Sesan_Signup::process()`, lines 200–205)
- **Details:** `Sesan_Guard::verify_turnstile()` (line 200) is evaluated before `Sesan_Guard::allow('signup', $ip, 5, HOUR_IN_SECONDS)` (line 203). Requests containing any non-empty `cf-turnstile-response` value fail Turnstile and return `'blocked'` before `allow()` is reached, so the per-IP rate limit is never incremented. Each such request triggers a synchronous outbound HTTPS `wp_remote_post()` call to `https://challenges.cloudflare.com/turnstile/v0/siteverify` with a 10-second timeout, allowing unthrottled requests from a single IP to tie up PHP workers.
- **Remediation:** Enforce a per-IP rate limit (either moving `allow('signup', ...)` ahead of Turnstile or applying a dedicated pre-Turnstile IP attempt limit) before making outbound verification requests.

#### 3. Posts made password-protected after publishing are still delivered by queue workers

- **Locations:**
  - `plugin/includes/class-sesan-trigger.php` (`Sesan_Trigger::should_notify()`, line 101)
  - `plugin/includes/class-sesan-queue.php` (`Sesan_Queue::process_row()`, lines 95–106)
- **Details:** `Sesan_Trigger::should_notify()` skips password-protected posts (`'' !== $post->post_password`) when the post transitions to `publish`. However, `Sesan_Queue::process_row()` only checks `! $post || 'publish' !== $post->post_status`. Because notification batches are processed over subsequent minutes, adding a password to an already-published post while rows remain pending in the queue will still leak the post's title, excerpt, or full body to remaining subscribers.
- **Remediation:** Check `'' !== $post->post_password` in `Sesan_Queue::process_row()` and delete pending queue rows for that post just as for unpublished posts.

#### 4. Unauthenticated overwrite of pending subscriber names

- **Location:** `plugin/includes/class-sesan-signup.php` (`Sesan_Signup::process()`, lines 218–226)
- **Details:** When an address already exists with `status === 'pending'`, resubmitting the signup form with that email and a `first_name` or `last_name` overwrites the stored names via `Sesan_Subscribers::set_names()`. While `send_confirmation()` omits `first_name`, if the real address owner confirms using their original confirmation email, the attacker-supplied name persists in admin alerts and subsequent post notifications. (By contrast, `Sesan_Admin_Subscribers::add()` only fills empty name fields.)
- **Remediation:** For existing `pending` subscribers in `Sesan_Signup::process()`, either avoid updating names on unauthenticated resend or only populate fields that are currently empty.

#### 5. Non-atomic rate limiting and IPv6 `/128` granularity

- **Location:** `plugin/includes/class-sesan-guard.php` (`Sesan_Guard::allow()`, lines 261–276)
- **Details:**
  - `allow()` performs a read-modify-write cycle (`get_transient()` then `set_transient()`), so concurrent requests can race and exceed the 5/hour IP or 3/day email cap.
  - Rate limiting hashes the exact IP (`$ip`). Clients on IPv6 connections typically have a `/64` prefix and can rotate `/128` addresses per request to evade the per-IP limit (allowing creation of pending subscriber rows and queued `sesan_send_confirmation` WP-Cron events).
- **Remediation:** Normalize IPv6 addresses to `/64` when building rate-limit keys, and consider atomic counters where a persistent object cache or DB counter is available.

---

### Informational / Defense-in-Depth

#### 6. Missing security headers on standalone signed-link pages

- **Location:** `plugin/includes/class-sesan-pages.php` (`Sesan_Pages::maybe_handle()`, lines 66–70)
- **Details:** Standalone subscriber pages (`confirm`, `unsubscribe`, `manage`, `change`) carry `sesan_sig` in the query string. They send `nocache_headers()` and `X-Robots-Tag: noindex`, but do not send `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, or `X-Frame-Options: DENY` (or `SAMEORIGIN`) to guard against framing/clickjacking or accidental referrer leakage.
- **Remediation:** Add `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, and `X-Frame-Options: DENY` in `Sesan_Pages::maybe_handle()`.

#### 7. Pending alert cron events are not cleared on privacy erasure

- **Locations:**
  - `plugin/includes/class-sesan-mailer.php` (`Sesan_Mailer::unschedule_for_subscriber()`, lines 628–637)
  - `plugin/includes/class-sesan-privacy.php` (`Sesan_Privacy::erase()`, lines 172–186)
- **Details:** `Sesan_Alerts::schedule()` queues `sesan_send_alert` with the subscriber's email, first name, and last name in WP-Cron arguments. `Sesan_Install::uninstall_site()` unschedules `sesan_send_alert`, whereas `Sesan_Mailer::unschedule_for_subscriber()` only removes `sesan_send_confirmation`, `sesan_send_already_subscribed`, and `sesan_send_change_confirmation`. If WP-Cron is delayed when a privacy erasure runs, a pending alert event still holds the subscriber's details until it fires.
- **Remediation:** Unschedule pending `sesan_send_alert` events matching the deleted/erased email address in `unschedule_for_subscriber()` or `Sesan_Privacy::erase()`.

#### 8. REST post-meta `auth_callback` checks `edit_posts` instead of `edit_post`

- **Location:** `plugin/includes/class-sesan-trigger.php` (`Sesan_Trigger::register_meta()`, lines 47–58)
- **Details:** `_sesan_skip` defines `'auth_callback' => static function () { return current_user_can( 'edit_posts' ); }` instead of checking `current_user_can( 'edit_post', $object_id )`. WordPress's REST posts controller checks `edit_post` on the parent post request, mitigating unauthorized updates in practice, but checking `edit_post` on `$object_id` keeps `register_meta()` consistent with `save_meta_box()` and `handle_retry()`.

#### 9. Minor hardening opportunities

- **Initial confirmation email count (`plugin/includes/class-sesan-signup.php`, lines 210–226):** `Sesan_Guard::allow('confirm', $email, 3, DAY_IN_SECONDS)` is checked for `pending`/`active` resends but not on initial creation, allowing up to 4 confirmation emails on day 1 (1 create + 3 resends) before hitting the cap.
- **Turnstile `hostname` verification (`plugin/includes/class-sesan-guard.php`, lines 349–350):** `verify_turnstile()` checks only `true === ( $data['success'] ?? null )`. Verifying `$data['hostname']` matches the site host protects against cross-site token reuse if a Turnstile key pair is shared across domains.
- **CSV LF character (`plugin/includes/class-sesan-csv.php`, lines 166–171):** `cell()` prefixes `=+-@\t\r`; adding `\n` is harmless defense-in-depth (though `normalize_name()` already strips newlines via `sanitize_text_field()`).

---

## Response (v0.10.2)

Each finding was checked against the code; all were accurate.

| # | Finding | Outcome |
|---|---------|---------|
| 1 | Missing timing token accepted | **Kept as designed.** Allowing a missing token is deliberate (see the subscribe-notification design spec: cached pages and no-JS visitors). The honeypot, rate limits and double opt-in are the real defences; README now recommends Turnstile for sites seeing bot signups. Token binding/single-use not added: the per-IP limit already bounds replay. |
| 2 | Turnstile before rate limit | **Fixed.** The per-IP limit is counted before Turnstile verification. |
| 3 | Password added after queueing | **Fixed.** `process_row()` cancels remaining rows for password-protected posts. |
| 4 | Pending names overwritten | **Fixed.** A resubmission only fills empty names. |
| 5 | Rate-limit race / IPv6 | **IPv6 fixed** (`Sesan_Guard::rate_key()` keys IPv6 by /64; IPv4-mapped by the IPv4 address). Race not fixed: worst case is a few extra hits in a burst. |
| 6 | Security headers | **Fixed.** `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`. |
| 7 | Alerts survive erasure | **Fixed** in `Sesan_Privacy::erase()` only. Not on every delete: unsubscribing deletes the row and queues its own alert. |
| 8 | `edit_posts` vs `edit_post` | **Fixed.** |
| 9 | Minor | **Day-1 cap fixed** (first confirmation counts). **`\n` CSV prefix added.** Turnstile hostname check not added (only matters if keys are shared across sites). |

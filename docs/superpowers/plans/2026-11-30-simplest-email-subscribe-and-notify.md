# Simplest Email Subscribe and Notify Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A dependency-free WordPress plugin that lets visitors subscribe by email (double opt-in) and emails each active subscriber a link when a new post is first published.

**Architecture:** Plain PHP classes with static methods under `plugin/includes/`, one responsibility per file. Two custom tables per site (subscribers, send queue). Publishing enqueues one row per subscriber; a one-minute WP-Cron job sends batches through `wp_mail()`. Every subscriber action is authorised by an HMAC-signed URL handled on `template_redirect`.

**Tech Stack:** PHP 8.0+, WordPress 6.2+, WP-Cron, `wp_mail()`. Dev only (never shipped): `@wordpress/env` (Docker), PHPUnit 9 + `yoast/phpunit-polyfills` with the WordPress test suite, PHPCS + WPCS, Plugin Check.

**Spec:** `docs/superpowers/specs/2026-11-30-subscribe-notification-design.md`. Read it before starting any task.

## Global Constraints

- Display name `Simplest Email Subscribe and Notify`; slug and text domain `simplest-email-subscribe-and-notify`; every function, class, option, table, meta key, hook, transient, query var and shortcode is prefixed `sesan_` / `Sesan_` / `_sesan_`.
- Shipped plugin (`plugin/`) has **no** third-party PHP or JS dependencies and no build step. Editor JS is plain ES5/ES2017 using `wp.*` globals and `wp.element.createElement`. Composer and npm are dev-only, at the repo root.
- Requires PHP 8.0 and WordPress 6.2 (`Requires PHP: 8.0`, `Requires at least: 6.2` headers).
- License MIT: `LICENSE` file, `License: MIT` and `License URI: https://opensource.org/licenses/MIT` in the plugin header and `readme.txt`, and a short MIT header comment in every PHP file.
- Each site is independent. There are no network settings. All data lives in `{$wpdb->prefix}` tables and per-site options.
- Admin screens require `manage_options`. Every admin form uses a nonce. Every query with input uses `$wpdb->prepare`. All output is escaped at the point of output. All user-facing strings use `__()`/`esc_html__()` with the text domain.
- Email is sent only via `wp_mail()`. The plugin never sets From or SMTP settings.
- Must pass `npm run lint:php` (WPCS) and `npm run plugin-check` with zero errors, and both `npm run test:php` and `npm run test:php:multisite`.
- Fixed values from the spec: batch size default **50**; confirm and change links expire after **48 h**; manage and unsubscribe links never expire; pending signups purged after **7 days**; per-IP signup limit **5 per hour**; per-address confirmation resend limit **3 per 24 h**; send retries **3** attempts max; cron interval **60 s**.
- Default footer text: `You're receiving this because you subscribed to {site_name}.` Confirmation emails say: `If you didn't request this, ignore this email — you won't be subscribed.`

## Review Focus

1. **A post unpublished, trashed or deleted while its emails are still queued.** No more emails go out for it: remaining pending rows are cancelled when a batch finds the post is no longer `publish`. → test in Task 8.
2. **Email addresses differing only in case or surrounding whitespace** (`" Bob@Example.COM "`). These are one subscriber: normalise with `trim()` + `strtolower()` everywhere an address enters (signup, admin add, change email, privacy lookup). → tests in Task 3.
3. **Post titles and excerpts with `&`, quotes, `<script>`, HTML entities, emoji.** The subject shows decoded plain text (`Tom & Jerry`, never `&amp;` or `&#8217;`), the HTML body shows them escaped exactly once, and no markup is injected. → test in Task 5.
4. **A subscriber who unsubscribes or changes address mid-send, or a change link clicked after the new address has been taken by someone else.** Rows are dropped or retargeted correctly, and the stale change is refused generically. → tests in Tasks 7 and 8.
5. **A cron run that dies mid-batch.** The lock expires (5-minute transient) so sending resumes, and a row already marked `sent` is never resent. → test in Task 8.

---

## File Structure

```
package.json                 dev: @wordpress/env + npm scripts (the stable command interface)
.wp-env.json                 maps ./plugin → wp-content/plugins/simplest-email-subscribe-and-notify, repo → wp-content/sesan-dev; installs plugin-check
composer.json                dev: phpunit 9, yoast/phpunit-polyfills, wp-coding-standards/wpcs
phpunit.xml.dist, phpcs.xml.dist
tests/bootstrap.php, tests/test-*.php
plugin/
  simplest-email-subscribe-and-notify.php   header, constants, require_once includes, hook wiring (Sesan_Plugin::boot)
  uninstall.php
  readme.txt, LICENSE
  includes/
    class-sesan-plugin.php           boot(): registers every hook in one place
    class-sesan-install.php          tables, activation, multisite site hooks, cron scheduling
    class-sesan-settings.php         option defaults, get, sanitize
    class-sesan-subscribers.php      subscriber table repository
    class-sesan-links.php            signed URLs
    class-sesan-guard.php            client IP, rate limits, timing token, Turnstile
    class-sesan-mailer.php           template rendering + all outgoing email
    class-sesan-signup.php           shortcode/block form, form-token REST route, admin-post handler
    class-sesan-pages.php            front-end confirm/manage/change/unsubscribe endpoints
    class-sesan-queue.php            queue table, cron batch processing
    class-sesan-trigger.php          publish detection, editor skip control, post status meta box
    class-sesan-admin-settings.php   settings page, test email, SMTP warning
    class-sesan-admin-subscribers.php  subscribers page + Sesan_Subscribers_List_Table
    class-sesan-privacy.php          policy text, exporter, eraser
  templates/email.php                fixed HTML email layout
  templates/page.php                 minimal standalone front-end page
  blocks/subscribe/block.json, blocks/subscribe/render.php, blocks/subscribe/editor.js
  assets/signup.js                   fetches fresh timing token into the form
  assets/editor-panel.js             block-editor "Don't notify subscribers" toggle
  languages/                         .pot generated in Task 13
```

Test files follow `tests/test-<class-suffix>.php` (for example `tests/test-links.php`), each with a `WP_UnitTestCase` subclass.

---

### Task 1: Dev environment and plugin skeleton

**Files:**
- Create: `package.json`, `.wp-env.json`, `composer.json`, `phpunit.xml.dist`, `phpcs.xml.dist`, `.gitignore` (node_modules, vendor), `tests/bootstrap.php`, `tests/test-plugin.php`
- Create: `plugin/simplest-email-subscribe-and-notify.php`, `plugin/includes/class-sesan-plugin.php`, `plugin/LICENSE`

**Interfaces:**
- Produces: npm scripts `env:start`, `test:php`, `test:php:multisite`, `lint:php`, `plugin-check`. Constants `SESAN_VERSION` (`'0.1.0'`), `SESAN_FILE`, `SESAN_DIR`, `SESAN_URL`. `Sesan_Plugin::boot(): void`, called on `plugins_loaded`. Later tasks add their hook registrations inside `boot()`.

- [ ] **Step 1: Write the dev tooling.** `.wp-env.json` uses the mappings in File Structure, plus `"plugins": ["./plugin", "https://downloads.wordpress.org/plugin/plugin-check.zip"]`, with the plugin dir mapped under its slug name. `tests/bootstrap.php` loads `/wordpress-phpunit` (wp-env's `WP_TESTS_DIR`) and the polyfills, then requires the plugin main file on `muplugins_loaded` and calls `Sesan_Install::activate(false)` once Task 2 exists. Guard this with `class_exists` for now. `phpcs.xml.dist` uses `WordPress` + `WordPress-Extra`, sets text_domain `simplest-email-subscribe-and-notify` and prefixes `sesan`, minimum WP 6.2, and scans `plugin/`. Scripts run through `wp-env run tests-cli`/`tests-wordpress` with `--env-cwd=wp-content/sesan-dev`. The multisite script sets `WP_MULTISITE=1`. If a wp-env command differs from expectations, fix it in `package.json`. The scripts are the interface later tasks rely on.

- [ ] **Step 2: Write the failing test** `tests/test-plugin.php`:

```php
public function test_plugin_constants_defined() {
    $this->assertSame( '0.1.0', SESAN_VERSION );
    $this->assertTrue( class_exists( 'Sesan_Plugin' ) );
}
```

- [ ] **Step 3: Run it to confirm it fails.** Run `npm install && npm run env:start && npm run test:php`. Expected: FAIL, because `SESAN_VERSION` is undefined.

- [ ] **Step 4: Write the plugin main file** with the full WordPress.org header (Plugin Name, Description, Version 0.1.0, Requires at least 6.2, Requires PHP 8.0, License MIT, License URI, Text Domain), constants, `require_once` of `includes/class-sesan-plugin.php`, and `add_action( 'plugins_loaded', array( 'Sesan_Plugin', 'boot' ) )`. Add the MIT `LICENSE` with copyright `2026 Dave Moskovitz and contributors`.

- [ ] **Step 5: Run the tests.** Run `npm run test:php && npm run test:php:multisite && npm run lint:php`. Expected: all pass, and the multisite run's output reports multisite.

- [ ] **Step 6: Commit.** `git add -A && git commit -m "chore: dev environment and plugin skeleton"`

---

### Task 2: Install, multisite and settings

**Files:**
- Create: `plugin/includes/class-sesan-install.php`, `plugin/includes/class-sesan-settings.php`
- Test: `tests/test-install.php`, `tests/test-settings.php`

**Interfaces:**
- Produces:
  - `Sesan_Install::subscribers_table(): string` and `Sesan_Install::queue_table(): string`, returning `$wpdb->prefix . 'sesan_subscribers'` and `$wpdb->prefix . 'sesan_queue'`.
  - `Sesan_Install::activate( bool $network_wide ): void`, `Sesan_Install::install_site(): void`, `Sesan_Install::uninstall_site(): void`.
  - Option `sesan_activated_at` (int unix time, set once, never overwritten) and option `sesan_db_version`.
  - Cron hooks `sesan_process_queue` on custom schedule `sesan_every_minute` (60 s) and `sesan_daily_cleanup` (daily).
  - `Sesan_Settings::OPTION = 'sesan_settings'`, `Sesan_Settings::defaults(): array`, `Sesan_Settings::get( string $key ): mixed`, `Sesan_Settings::sanitize( array $input ): array`.
- Schema (dbDelta):
  - Subscribers table: `id BIGINT UNSIGNED AUTO_INCREMENT PK`, `email VARCHAR(254) NOT NULL UNIQUE`, `status VARCHAR(10) NOT NULL` (`pending`|`active`), `secret CHAR(64) NOT NULL`, `created_at DATETIME NOT NULL`, `confirmed_at DATETIME NULL`.
  - Queue table: `id BIGINT UNSIGNED AUTO_INCREMENT PK`, `post_id BIGINT UNSIGNED`, `subscriber_id BIGINT UNSIGNED`, `status VARCHAR(10)` (`pending`|`sent`|`failed`), `attempts TINYINT UNSIGNED DEFAULT 0`, `last_error TEXT NULL`, `created_at DATETIME`, `sent_at DATETIME NULL`, `UNIQUE KEY post_sub (post_id, subscriber_id)`, `KEY status (status)`.
- Settings keys and defaults: `batch_size` 50 (int 1–500); `turnstile_site_key` ''; `turnstile_secret_key` ''; `ip_source` `'direct'` (one of `direct|cloudflare|proxy`); `subject` `'New post on {site_name}: {post_title}'`; `intro` `'A new post has been published on {site_name}.'`; `button_label` `'Read the post'`; `footer` `"You're receiving this because you subscribed to {site_name}."`; `postal_address` ''. Text fields go through `sanitize_textarea_field` (tags stripped, line breaks kept). `subject` and `button_label` also have newlines removed.

- [ ] **Step 1: Write the failing tests.**
  - `test_activate_creates_tables`: both table names appear in `SHOW TABLES LIKE`.
  - `test_activated_at_not_overwritten`: set the option to 123, call `install_site()`, and it is still 123.
  - `test_cron_events_scheduled`: `wp_next_scheduled('sesan_process_queue')` and `wp_next_scheduled('sesan_daily_cleanup')` are truthy.
  - `test_new_site_gets_tables` (skip unless `is_multisite()`): `self::factory()->blog->create()`, `switch_to_blog`, and the tables exist.
  - `test_deleted_site_tables_dropped` (multisite): `wp_delete_site( $id )`, and the tables are gone.
  - Settings tests:
    - `test_defaults_returned_when_unset`: `get('batch_size') === 50`.
    - `test_sanitize_strips_tags_and_clamps`: input `subject => "Hi <b>x</b>\nInjected: y"` gives `'Hi x Injected: y'`. `batch_size => 9999` gives 500. `ip_source => 'evil'` gives `'direct'`.
- [ ] **Step 2: Run the tests to confirm they fail.** Run `npm run test:php -- --filter 'Install|Settings'` and `npm run test:php:multisite -- --filter Install`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement both classes.** Hook `wp_initialize_site` (priority 200, `switch_to_blog` → `install_site`) and `wp_uninitialize_site` (`uninstall_site`) in `Sesan_Plugin::boot()`. Call `register_activation_hook( SESAN_FILE, ... )` in the main file. Network activation loops `get_sites( array( 'fields' => 'ids', 'number' => 0 ) )`. Add the `cron_schedules` filter for `sesan_every_minute`. Remove the `class_exists` guard in `tests/bootstrap.php`.
- [ ] **Step 4: Run the tests to confirm they pass.** Run both test scripts and lint. Expected: PASS.
- [ ] **Step 5: Commit.** `feat: tables, activation, multisite hooks, settings`

---

### Task 3: Subscribers repository and signed links

**Files:**
- Create: `plugin/includes/class-sesan-subscribers.php`, `plugin/includes/class-sesan-links.php`
- Test: `tests/test-subscribers.php`, `tests/test-links.php`

**Interfaces:**
- Consumes: `Sesan_Install::subscribers_table()`.
- Produces: subscriber rows as `stdClass` with `id` (int), `email`, `status`, `secret`, `created_at`, `confirmed_at`.
  - `Sesan_Subscribers::normalize_email( string $email ): string` returns `strtolower( trim( $email ) )`, or `''` if `! is_email()`.
  - `Sesan_Subscribers::find( int $id ): ?object` and `Sesan_Subscribers::find_by_email( string $email ): ?object`.
  - `Sesan_Subscribers::create( string $email, string $status ): ?object` returns null if the address is invalid or already exists. The secret is `bin2hex( random_bytes( 32 ) )`, and `confirmed_at` is set when the status is `active`.
  - `Sesan_Subscribers::activate( int $id ): bool`.
  - `Sesan_Subscribers::change_email( int $id, string $new_email ): bool` returns false if the address is invalid or taken. It regenerates the secret.
  - `Sesan_Subscribers::delete( int $id ): void` also calls `do_action( 'sesan_subscriber_deleted', $id )`. Task 8 hooks queue cleanup to this action.
  - `Sesan_Subscribers::purge_stale_pending( int $max_age = 7 * DAY_IN_SECONDS ): int`.
  - `Sesan_Subscribers::active_ids(): int[]`.
  - `Sesan_Subscribers::query( array $args ): array` takes `search`, `status`, `per_page`, `paged`, `orderby` (`email|created_at`), `order`, and returns `array( 'items' => object[], 'total' => int )`.
  - `Sesan_Links::url( string $action, object $sub, string $payload = '' ): string`, where `$action` is one of `confirm|change|manage|unsubscribe`. `confirm` and `change` get `exp = time() + 48 * HOUR_IN_SECONDS`; the others get `exp = 0` (never expires). The result is `home_url( '/' )` plus query args `sesan_action`, `sid`, `p` (payload, raw), `exp`, `sig`.
  - `Sesan_Links::verify( array $args ): ?object` reads the same keys from an associative array and returns the subscriber, or null.
  - The signature is `hash_hmac( 'sha256', "$action|$sid|$payload|$exp", wp_salt( 'auth' ) . $sub->secret )`, checked with `hash_equals`. An expired link, unknown sid or bad signature returns null.

- [ ] **Step 1: Write the failing tests.**
  - `test_normalize_email_case_and_whitespace`: `' Bob@Example.COM '` gives `'bob@example.com'`, and `'not-an-email'` gives `''`.
  - `test_create_rejects_duplicate_differing_in_case`: create `bob@example.com`, then `create('BOB@example.com ', 'pending')` returns null.
  - `test_find_by_email_normalizes`.
  - `test_change_email_regenerates_secret_and_refuses_taken`: the secret differs after the change, and changing to an existing subscriber's address returns false.
  - `test_purge_stale_pending_only_old_pending`: create pending rows dated 8 days ago and 1 day ago, plus an active row dated 30 days ago; the purge returns 1.
  - `test_delete_fires_action`: use `did_action`.
  - Links tests:
    - `test_url_round_trip`: parse the query from `url('manage', $sub)`; `verify()` returns the subscriber.
    - `test_tampered_payload_rejected`: `change` URL with payload `new@example.com`, then set `p` to `evil@example.com`, and `verify` returns null.
    - `test_expired_link_rejected`: call `url('confirm', ...)`, then rewrite `exp` to `time() - 1` with a re-signed `sig` computed in the test. `verify` returns null, which shows expiry is enforced after the signature check.
    - `test_action_swap_rejected`: an `unsubscribe` signature with `sesan_action=manage` is null.
    - `test_secret_regeneration_invalidates_links`.
    - `test_manage_link_never_expires`: `exp === '0'` is accepted.
- [ ] **Step 2: Run the tests to confirm they fail.** Run `npm run test:php -- --filter 'Subscribers|Links'`. Expected: FAIL.
- [ ] **Step 3: Implement both classes.** Use `current_time( 'mysql', true )` (GMT) for every timestamp.
- [ ] **Step 4: Run the tests to confirm they pass.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat: subscriber repository and signed links`

---

### Task 4: Guard (IP, rate limits, timing token, Turnstile)

**Files:**
- Create: `plugin/includes/class-sesan-guard.php`
- Test: `tests/test-guard.php`

**Interfaces:**
- Consumes: `Sesan_Settings::get()`.
- Produces:
  - `Sesan_Guard::client_ip(): string`. With `direct` it uses `$_SERVER['REMOTE_ADDR']`. With `cloudflare` it uses `HTTP_CF_CONNECTING_IP`. With `proxy` it uses the first comma-separated entry of `HTTP_X_FORWARDED_FOR`, trimmed. Each candidate must pass `FILTER_VALIDATE_IP`, otherwise it falls back to `REMOTE_ADDR`, and then to `''`.
  - `Sesan_Guard::allow( string $bucket, string $key, int $limit, int $window ): bool` counts a hit and returns false once the limit is exceeded. It uses the transient `sesan_rl_` . `md5( "$bucket|$key" )`, which expires after the window from the first hit.
  - `Sesan_Guard::issue_time_token(): string` returns `"$ts." . hash_hmac( 'sha256', "time|$ts", wp_salt( 'nonce' ) )`.
  - `Sesan_Guard::check_time_token( string $token ): ?bool` returns null when the token is empty (no JS), true when it is valid and at least 3 s and at most 24 h old, and false otherwise.
  - `Sesan_Guard::turnstile_enabled(): bool` returns true only when both keys are set.
  - `Sesan_Guard::verify_turnstile( string $response, string $ip ): bool` POSTs `secret`, `response`, `remoteip` to `https://challenges.cloudflare.com/turnstile/v0/siteverify` with a 10 s timeout, and returns true only on a decoded `success === true`. A network error returns false.

- [ ] **Step 1: Write the failing tests.**
  - `test_direct_ignores_forwarded_headers`: set `REMOTE_ADDR=203.0.113.5` and `HTTP_CF_CONNECTING_IP=1.2.3.4`; the result is `203.0.113.5`.
  - `test_cloudflare_uses_header`.
  - `test_cloudflare_missing_header_falls_back`.
  - `test_proxy_takes_first_forwarded`: `'198.51.100.7, 10.0.0.1'` gives `198.51.100.7`.
  - `test_invalid_header_ip_falls_back`: header `'not-an-ip'`.
  - `test_allow_limits`: five `allow('signup','ip',5,HOUR_IN_SECONDS)` calls return true, and the sixth returns false.
  - `test_time_token_too_fast`: a fresh token gives false.
  - `test_time_token_ok`: build the token from `time() - 10` with the same HMAC; the result is true.
  - `test_time_token_forged`: a bad sig gives false.
  - `test_time_token_absent`: `''` gives null.
  - `test_turnstile_success_and_failure`: use the `pre_http_request` filter to return `{"success":true}` and then `{"success":false}`, and assert the request body contains the secret.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the class.** Unslash and sanitize every `$_SERVER` read for WPCS.
- [ ] **Step 4: Run the tests to confirm they pass.**
- [ ] **Step 5: Commit.** `feat: IP detection, rate limiting, timing token, Turnstile`

---

### Task 5: Mailer and email template

**Files:**
- Create: `plugin/includes/class-sesan-mailer.php`, `plugin/templates/email.php`
- Test: `tests/test-mailer.php`

**Interfaces:**
- Consumes: `Sesan_Settings::get()`, `Sesan_Links::url()`.
- Produces:
  - `Sesan_Mailer::placeholders( WP_Post $post, object $sub ): array` returns the keys `site_name`, `post_title`, `post_url`, `post_excerpt`, `manage_url` and `unsubscribe_url`. The values are raw and unescaped. Titles and site names are decoded with `wp_specialchars_decode( html_entity_decode(...) )`. The excerpt is the post excerpt, or else `wp_trim_words( wp_strip_all_tags( strip_shortcodes( content ) ), 55 )`.
  - `Sesan_Mailer::fill( string $template, array $vars, string $context ): string`, where `$context` is `'html'` or `'text'`. In `html` context each value goes through `esc_html` (`esc_url` for `*_url` keys) and the template text itself through `esc_html` first, then `nl2br`. Unknown `{tokens}` are left as they are.
  - `Sesan_Mailer::render_notification( WP_Post $post, object $sub ): array` returns `subject`, `html`, `text`, `headers`. The subject is filled in text context with all newlines stripped.
  - `Sesan_Mailer::send_notification( WP_Post $post, object $sub ): true|string` returns true, or the error message captured from `wp_mail_failed`.
  - `Sesan_Mailer::send_confirmation( object $sub ): bool` sends the confirm link.
  - `Sesan_Mailer::send_change_confirmation( object $sub, string $new_email ): bool` sends to `$new_email`, with a `change` link whose payload is `$new_email`.
  - `Sesan_Mailer::send_test( string $to ): bool` sends a sample notification using the most recent published post, or a dummy `WP_Post` if there is none. Its links point to `#`.
- Headers on notifications are `Content-Type: text/html; charset=UTF-8`, `List-Unsubscribe: <{unsubscribe_url}>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`. Confirmation emails have no List-Unsubscribe headers.
- The plain-text part is set by a one-shot `phpmailer_init` closure that assigns `$phpmailer->AltBody` and removes itself after the `wp_mail` call. That makes the message multipart.
- `templates/email.php` receives `$intro_html`, `$post_title_html`, `$excerpt_html`, `$button_url`, `$button_label_html`, `$footer_html`, `$manage_url`, `$unsubscribe_url`, `$postal_address_html` (may be empty) and `$is_confirmation` (bool). The template renders the manage and unsubscribe links itself, outside `$footer_html`, unless `$is_confirmation` is true, in which case it prints the fixed "If you didn't request this…" line. The layout is a single 600px centred table with inline CSS and no images.

- [ ] **Step 1: Write the failing tests.** Capture mail with `tests_retrieve_phpmailer_instance()` / `reset_phpmailer_instance()`.
  - `test_subject_decodes_entities_and_strips_newlines`: post title `Tom &amp; Jerry’s <script>x</script>` gives subject `New post on Test Blog: Tom & Jerry’s` (the decoded title goes through `wp_strip_all_tags`, which drops `<script>` and its contents, then `trim`).
  - `test_html_escapes_once`: the HTML part contains `Tom &amp; Jerry` and contains neither `&amp;amp;` nor `<script>`.
  - `test_admin_template_markup_is_escaped`: setting `intro` to `<a href=x>hi</a>` (bypassing sanitize via `update_option`) makes the HTML contain `&lt;a`.
  - `test_footer_links_present_even_if_footer_emptied`: `footer = ''`, and the HTML still contains the unsubscribe and manage URLs.
  - `test_list_unsubscribe_headers`.
  - `test_multipart_alt_body_set`: the mock PHPMailer `AltBody` contains the post URL.
  - `test_postal_address_shown_only_when_set`.
  - `test_confirmation_has_ignore_line_and_no_unsubscribe`.
  - `test_change_confirmation_goes_to_new_address`.
  - `test_send_notification_returns_error_on_failure`: use the `pre_wp_mail` filter to fire `wp_mail_failed` and return false, and assert a string is returned.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the mailer and the template.**
- [ ] **Step 4: Run the tests to confirm they pass.**
- [ ] **Step 5: Commit.** `feat: email rendering and sending`

---

### Task 6: Signup form, block and submission

**Files:**
- Create: `plugin/includes/class-sesan-signup.php`, `plugin/assets/signup.js`, `plugin/blocks/subscribe/block.json`, `plugin/blocks/subscribe/render.php`, `plugin/blocks/subscribe/editor.js`
- Test: `tests/test-signup.php`

**Interfaces:**
- Consumes: `Sesan_Guard::*`, `Sesan_Subscribers::*`, `Sesan_Mailer::send_confirmation()`.
- Produces:
  - `Sesan_Signup::render_form( array $atts = array() ): string`, used by both the shortcode `[sesan_subscribe]` and the block's `render.php`. The form POSTs to `admin_url( 'admin-post.php' )` with `action=sesan_subscribe`. Its fields are `email`, the honeypot `website` (wrapped in a visually hidden container with `aria-hidden="true"`, `tabindex="-1"` and `autocomplete="off"`), `sesan_t` (empty, filled by JS), `redirect_to` (current URL), and the Turnstile widget plus script when enabled. Under the form it shows a `role="status"` message when `?sesan_subscribed=1` (`Check your inbox to confirm your subscription.`) or `?sesan_subscribed=invalid` (`Please enter a valid email address.`).
  - REST route `GET sesan/v1/form-token` (public, `permission_callback => '__return_true'`) returns `{ "token": Sesan_Guard::issue_time_token() }` with `Cache-Control: no-store`. `signup.js` fetches it on load and fills every `sesan_t` input.
  - `Sesan_Signup::process( array $fields, string $ip ): string` is the core, testable logic. It returns an internal outcome: `invalid`, `blocked`, `limited`, `created`, `resent`, `noop` or `capped`. It does not read superglobals. The order:
    1. Return `invalid` if the normalised email is empty.
    2. Return `blocked` if the honeypot is filled or `check_time_token` is false.
    3. Return `blocked` if Turnstile is enabled and fails.
    4. Return `limited` if `allow('signup', $ip, 5, HOUR)` fails.
    5. Otherwise check the existing subscriber: none means create pending and send (`created`); pending means `allow('confirm', email, 3, DAY)`, then resend (`resent`) or `capped`; active means `noop`.
  - `Sesan_Signup::handle_post(): void` is the `admin_post_sesan_subscribe` / `admin_post_nopriv_sesan_subscribe` callback. It calls `process()` with the unslashed `$_POST` and `Sesan_Guard::client_ip()`, then calls `wp_safe_redirect( add_query_arg( 'sesan_subscribed', $outcome === 'invalid' ? 'invalid' : '1', $redirect ) )`. Every outcome except `invalid` redirects identically. `$redirect` is validated by `wp_validate_redirect( ..., home_url() )`.
  - The block `sesan/subscribe` is registered from `block.json` via `register_block_type( SESAN_DIR . 'blocks/subscribe' )`. `editor.js` uses `wp.serverSideRender` with no build step.

- [ ] **Step 1: Write the failing tests.**
  - `test_new_address_created_pending_and_mailed`.
  - `test_invalid_email`.
  - `test_honeypot_blocks`.
  - `test_fast_token_blocks`.
  - `test_missing_token_allowed`: the no-JS path gives `created`.
  - `test_ip_rate_limit_sixth_limited`.
  - `test_pending_resend_capped_after_three`: send 4 resends from different IPs; the 4th gives `capped`.
  - `test_active_address_noop_sends_nothing`.
  - `test_turnstile_failure_blocks`: use `pre_http_request`.
  - `test_redirect_identical_for_noop_and_created`: call `handle_post` twice, catching the redirect via the `wp_redirect` filter + `WPDieException`/exit guard, and assert the same `sesan_subscribed=1`.
  - `test_redirect_to_offsite_rejected`.
  - `test_form_escapes_and_contains_honeypot`.
  - `test_form_token_route_no_store`: `rest_do_request`.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the class, block and JS.** Make `handle_post` testable with an `exit` behind `apply_filters( 'sesan_exit_after_redirect', true )`. Tests return false.
- [ ] **Step 4: Run the tests to confirm they pass.**
- [ ] **Step 5: Commit.** `feat: signup form, block, and submission handling`

---

### Task 7: Front-end subscriber pages

**Files:**
- Create: `plugin/includes/class-sesan-pages.php`, `plugin/templates/page.php`
- Test: `tests/test-pages.php`

**Interfaces:**
- Consumes: `Sesan_Links::verify()`, `Sesan_Links::url()`, `Sesan_Subscribers::*`, `Sesan_Mailer::send_change_confirmation()`, `Sesan_Guard::allow()`.
- Produces:
  - `Sesan_Pages::dispatch( string $method, array $query, array $post ): array` returns `array( 'title' => string, 'body' => string, 'status' => int )`. The body is safe HTML, built with escaping inside `dispatch`. It is pure apart from DB and mail access, and no exit.
  - `Sesan_Pages::maybe_handle(): void` runs on `template_redirect`. It acts when the query var `sesan_action` is present, calls `dispatch()`, sends `nocache_headers()` and `X-Robots-Tag: noindex`, renders `templates/page.php`, then exits unless filter `sesan_exit_after_page` returns false (tests return false). Every form on these pages POSTs back to the same signed URL. The signature is the authorisation, so there is no nonce.
- Behaviour by `sesan_action`. In every case an invalid or expired link gives status 400 with `This link is invalid or has expired.` and a link to the home page.
  - `confirm`: GET shows `Confirm subscription` button. POST activates and shows `You're subscribed to {site}.`
  - `unsubscribe`: GET shows `Unsubscribe` button. POST deletes and shows `You've been unsubscribed.` A POST whose body has `List-Unsubscribe=One-Click` unsubscribes and returns status 200 with a minimal body (RFC 8058).
  - `manage`: GET shows the current address, an `Unsubscribe` button (`op=unsubscribe`) and a `Change email` form (`op=change`, `new_email`). POST `op=change` with a valid address that differs and isn't taken sends the change confirmation. Every valid-format address gets the same `Check your new inbox to confirm the change.` response, including taken ones (no enumeration). An invalid format gets `Please enter a valid email address.` Each sid is rate-limited to 3 change requests per day.
  - `change`: GET shows `Confirm new address {new}`. POST calls `change_email`. If the address was taken in the meantime it returns the generic `This link is invalid or has expired.`

- [ ] **Step 1: Write the failing tests.**
  - `test_get_never_mutates`: GETs on confirm, unsubscribe and change leave the DB unchanged.
  - `test_confirm_post_activates`.
  - `test_expired_confirm_400`.
  - `test_unsubscribe_post_deletes`.
  - `test_one_click_post`.
  - `test_manage_change_sends_to_new_address_only`.
  - `test_manage_change_to_taken_address_same_message_no_mail`.
  - `test_change_link_after_address_taken_refused`.
  - `test_old_links_dead_after_change`: the old manage URL gives 400 because the secret was regenerated.
  - `test_output_escapes_email`: a subscriber email containing `<` is impossible after validation, so instead assert a site name `A<b>` set via `blogname` renders escaped.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the class and template.** Register query vars `sesan_action`, `sid`, `p`, `exp`, `sig` via the `query_vars` filter.
- [ ] **Step 4: Run the tests to confirm they pass.**
- [ ] **Step 5: Commit.** `feat: confirm, manage, change-email and unsubscribe pages`

---

### Task 8: Send queue and cron

**Files:**
- Create: `plugin/includes/class-sesan-queue.php`
- Test: `tests/test-queue.php`

**Interfaces:**
- Consumes: `Sesan_Install::queue_table()`, `Sesan_Subscribers::active_ids()` / `find()`, `Sesan_Mailer::send_notification()`, `Sesan_Settings::get('batch_size')`.
- Produces:
  - `Sesan_Queue::MAX_ATTEMPTS = 3`.
  - `Sesan_Queue::enqueue_post( int $post_id ): int` inserts with `INSERT IGNORE` for idempotency and returns the number inserted.
  - `Sesan_Queue::process_batch( ?int $limit = null ): int` returns the number of rows attempted. It hooks to `sesan_process_queue`.
  - `Sesan_Queue::drop_for_subscriber( int $subscriber_id ): void` deletes the subscriber's `pending`/`failed` rows. It hooks to `sesan_subscriber_deleted`.
  - `Sesan_Queue::status_for_post( int $post_id ): array` returns `array( 'total', 'sent', 'failed', 'pending' )` as ints.
  - `Sesan_Queue::retry_failed( int $post_id ): int` resets `failed` rows to `pending` with attempts 0.
- `process_batch` algorithm:
  1. If the transient `sesan_queue_lock` exists, return 0. Otherwise set it with a 300 s TTL.
  2. Select up to `$limit` `pending` rows ordered by id.
  3. For each row:
     - If the post's status is not `publish`, delete all of that post's pending rows and continue.
     - If the subscriber is missing or not active, delete the row.
     - Otherwise send. On success set `sent` and `sent_at`. On failure increment `attempts` and store `last_error`, and set `failed` when attempts ≥ 3 (otherwise leave it `pending`).
  4. Delete the lock in `finally`.

- [ ] **Step 1: Write the failing tests.** Count mails with the mock PHPMailer, and force failures with `pre_wp_mail`.
  - `test_enqueue_one_row_per_active_subscriber_only`: 2 active and 1 pending give 2.
  - `test_enqueue_idempotent`.
  - `test_batch_respects_limit`: 3 rows with limit 2 gives 2 sent and 1 pending.
  - `test_failure_retried_then_failed`: three runs reach `failed`, `attempts=3`, and `last_error` is not empty.
  - `test_sent_rows_never_resent`.
  - `test_lock_prevents_overlap`: with the lock set, the result is 0.
  - `test_stale_lock_expires`: delete the transient to simulate expiry, and sending resumes.
  - `test_unpublished_post_cancels_remaining`: trash the post after enqueueing; `process_batch` sends 0 and no pending rows remain.
  - `test_unsubscribed_mid_send_row_dropped`.
  - `test_status_and_retry_failed`.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the class.**
- [ ] **Step 4: Run the tests to confirm they pass.**
- [ ] **Step 5: Commit.** `feat: send queue with batching, retries and lock`

---

### Task 9: Publish trigger and editor controls

**Files:**
- Create: `plugin/includes/class-sesan-trigger.php`, `plugin/assets/editor-panel.js`
- Test: `tests/test-trigger.php`

**Interfaces:**
- Consumes: `Sesan_Queue::enqueue_post()`, `status_for_post()`, `retry_failed()`.
- Produces: post meta `_sesan_skip` and `_sesan_notified`, both `'1'` when set.
  - `_sesan_skip` is registered with `register_post_meta( 'post', ..., array( 'type' => 'boolean', 'single' => true, 'show_in_rest' => true, 'auth_callback' => fn() => current_user_can( 'edit_posts' ) ) )`.
  - `Sesan_Trigger::on_transition( string $new, string $old, WP_Post $post ): void` hooks `transition_post_status`.
  - `Sesan_Trigger::on_after_insert( int $post_id, WP_Post $post ): void` hooks `wp_after_insert_post` (priority 20).
  - `Sesan_Trigger::should_notify( WP_Post $post ): bool`.
- Why the decision is split across two hooks: `transition_post_status` fires *before* post meta is saved, in both classic `save_post` and block-editor REST. So `on_transition` only records the post ID in a static `$pending` array when `$new === 'publish' && $old !== 'publish'`. `on_after_insert` runs after meta is saved, so it checks `should_notify` there. If that passes, it sets `_sesan_notified` *before* calling `enqueue_post`.
- `should_notify` returns true only if all of these hold:
  - type `post`
  - status `publish`
  - `post_password === ''`
  - `_sesan_notified` and `_sesan_skip` both unset
  - `! defined( 'WP_IMPORTING' ) || ! WP_IMPORTING`
  - `strtotime( $post->post_date_gmt . ' UTC' ) >= (int) get_option( 'sesan_activated_at' )`
- Editor UI:
  - Block editor: `editor-panel.js` adds a `PluginPostStatusInfo` `CheckboxControl` labelled `Don't notify subscribers`, bound to `_sesan_skip` through `useEntityProp`. It is enqueued on `enqueue_block_editor_assets` for post type `post` only, with dependencies `wp-plugins, wp-edit-post, wp-components, wp-data, wp-core-data, wp-element, wp-i18n`.
  - Classic editor and everywhere else: a side meta box titled `Subscriber notifications`. It shows the same checkbox (only when `! use_block_editor_for_post`), saved on `save_post` with a nonce and an `edit_post` capability check. Once the post is notified it shows `Sent X of Y, Z failed`, plus a `Retry failed` button when Z > 0. The button POSTs to admin-post `sesan_retry` with a nonce and an `edit_post` check, then redirects back.

- [ ] **Step 1: Write the failing tests.** Create posts via `wp_insert_post` / `wp_update_post` so the real hooks run.
  - `test_publish_enqueues_once`.
  - `test_update_published_post_no_new_enqueue`.
  - `test_republish_after_draft_no_second_send`.
  - `test_future_to_publish_enqueues`: insert as `future`, then `wp_publish_post`.
  - `test_skip_meta_in_same_insert_respected`: `wp_insert_post` with `meta_input => array( '_sesan_skip' => '1' )`.
  - `test_skip_via_rest_respected`: a REST `POST /wp/v2/posts` with `status=publish` and `meta[_sesan_skip]=true` as an editor user.
  - `test_password_post_skipped`.
  - `test_page_and_cpt_skipped`.
  - `test_post_dated_before_activation_skipped`.
  - `test_importing_skipped`: run in a separate process with `@runInSeparateProcess` and `define WP_IMPORTING`.
  - `test_retry_requires_capability`.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the trigger, the meta box and the panel JS.**
- [ ] **Step 4: Run the tests to confirm they pass.** Then check by hand in `npm run env:start` (http://localhost:8888, admin/password): the toggle appears in the block editor, and publishing with it ticked sends nothing.
- [ ] **Step 5: Commit.** `feat: publish trigger, skip control, send status`

---

### Task 10: Settings page

**Files:**
- Create: `plugin/includes/class-sesan-admin-settings.php`
- Test: `tests/test-admin-settings.php`

**Interfaces:**
- Consumes: `Sesan_Settings`, `Sesan_Guard::client_ip()`, `Sesan_Mailer::send_test()`.
- Produces:
  - A page under **Settings → Subscribe and Notify** (slug `sesan-settings`), registered with the Settings API (`register_setting( 'sesan_settings', Sesan_Settings::OPTION, array( 'sanitize_callback' => array( 'Sesan_Settings', 'sanitize' ) ) )`).
  - Sections:
    - **Sending**: batch size.
    - **Email**: subject, intro, button label, footer, postal address, plus a help line listing the placeholders.
    - **Spam protection**: IP source radio, with the line `Your IP as seen with this setting: {ip}`, and the Turnstile keys.
  - The secret key field is a password input. When left empty on save it keeps the stored value.
  - `Sesan_Admin_Settings::smtp_plugin_active(): bool` returns true if `is_plugin_active()` holds for any of `wp-mail-smtp/wp_mail_smtp.php`, `wp-mail-smtp-pro/wp_mail_smtp.php`, `fluent-smtp/fluent-smtp.php`, `post-smtp/postman-smtp.php`, `easy-wp-smtp/easy-wp-smtp.php`, then passes the result through filter `sesan_smtp_plugin_active`. When false, the page shows a warning notice: `No SMTP plugin detected. Emails will be sent with your server's default mail, which often lands in spam. Install an SMTP plugin such as WP Mail SMTP.`
  - The `Send test email` button POSTs to admin-post `sesan_test_email` (nonce plus `manage_options`), sends to the current user's email, and redirects back with a success or failure notice.

- [ ] **Step 1: Write the failing tests.**
  - `test_test_email_requires_capability_and_nonce`: as a subscriber role it dies; as an admin with a nonce, one mail goes to the admin.
  - `test_smtp_warning_filterable`.
  - `test_empty_secret_keeps_existing`: put the keep-on-empty logic in `Sesan_Settings::sanitize`, comparing against the stored option.
  - `test_settings_page_escapes_values`: store a subject containing `"><script>` directly; the rendered page output contains `&quot;&gt;&lt;script&gt;`.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the class.**
- [ ] **Step 4: Run the tests to confirm they pass**, and check the page by hand in wp-env.
- [ ] **Step 5: Commit.** `feat: settings page, test email, SMTP warning`

---

### Task 11: Subscribers admin page

**Files:**
- Create: `plugin/includes/class-sesan-admin-subscribers.php`
- Test: `tests/test-admin-subscribers.php`

**Interfaces:**
- Consumes: `Sesan_Subscribers::query()`, `create()`, `delete()`, `normalize_email()`; `Sesan_Mailer::send_confirmation()`.
- Produces:
  - A top-level menu **Subscribers** (dashicon `dashicons-email`, slug `sesan-subscribers`), visible only to `manage_options`.
  - `Sesan_Subscribers_List_Table extends WP_List_Table` with columns email, status, subscribed (created_at shown in the site timezone), search box, a status filter view (All / Active / Pending), 20 per page, row action `Delete`, and bulk action `Delete`.
  - An `Add subscriber` form with the fields email and `Already consented — skip confirmation` checkbox, which POSTs to admin-post `sesan_add_subscriber`.
  - `Sesan_Admin_Subscribers::add( string $email, bool $skip_confirm ): string` returns `added`, `invited`, `exists` or `invalid`.
  - `Sesan_Admin_Subscribers::delete_ids( int[] $ids ): int`.
  - Every action checks `manage_options` and a nonce, then redirects with a notice.

- [ ] **Step 1: Write the failing tests.**
  - `test_add_with_skip_is_active_no_mail`.
  - `test_add_without_skip_pending_and_mailed`.
  - `test_add_existing_reports_exists`.
  - `test_add_invalid`.
  - `test_delete_ids_removes_and_drops_queue`.
  - `test_non_admin_cannot_add`.
  - `test_list_table_search_and_escaping`: rows render with `esc_html`, and search finds a partial match using `$wpdb->esc_like`.
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the class.**
- [ ] **Step 4: Run the tests to confirm they pass**, and check the page by hand.
- [ ] **Step 5: Commit.** `feat: subscribers admin page`

---

### Task 12: Privacy, cleanup cron and uninstall

**Files:**
- Create: `plugin/includes/class-sesan-privacy.php`, `plugin/uninstall.php`
- Test: `tests/test-privacy.php`, `tests/test-uninstall.php`

**Interfaces:**
- Consumes: `Sesan_Subscribers::find_by_email()`, `delete()`, `purge_stale_pending()`; `Sesan_Install::uninstall_site()`.
- Produces:
  - Privacy-policy text registered on `admin_init` via `wp_add_privacy_policy_content`. It says that email address, status, signup and confirmation times are stored; that no tracking is done; that data is deleted on unsubscribe; and that unconfirmed signups are deleted after 7 days.
  - Exporter and eraser registered under the key `simplest-email-subscribe-and-notify` via the `wp_privacy_personal_data_exporters` / `wp_privacy_personal_data_erasers` filters. Both use the normalised email.
  - `sesan_daily_cleanup` calls `purge_stale_pending()`.
  - `uninstall.php` checks `WP_UNINSTALL_PLUGIN`. It then runs `Sesan_Install::uninstall_site()` for each site (looping `get_sites` on multisite). That drops both tables, deletes the `sesan_settings`, `sesan_activated_at` and `sesan_db_version` options, deletes post meta `_sesan_skip` and `_sesan_notified`, clears both cron hooks, and deletes `sesan_` transients.

- [ ] **Step 1: Write the failing tests.**
  - `test_exporter_returns_subscriber_data`.
  - `test_eraser_deletes_and_reports`.
  - `test_exporter_case_insensitive`.
  - `test_daily_cleanup_purges`: `do_action('sesan_daily_cleanup')`.
  - `test_uninstall_site_removes_everything`.
  - `test_uninstall_all_sites` (multisite).
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement the privacy class and the uninstall script.**
- [ ] **Step 4: Run the tests to confirm they pass.**
- [ ] **Step 5: Commit.** `feat: privacy tools, cleanup cron, uninstall`

---

### Task 13: Release readiness

**Files:**
- Create: `plugin/readme.txt`, `README.md` (repo root, for GitHub), `plugin/languages/simplest-email-subscribe-and-notify.pot`
- Modify: any file flagged by lint or Plugin Check

**Interfaces:**
- Consumes: everything.

- [ ] **Step 1: Write `plugin/readme.txt`** in WordPress.org format. Include: stable tag 0.1.0; tested up to the current WP version; `License: MIT`; a short description stressing simplicity; installation; FAQ covering "Which SMTP plugin?", "Behind Cloudflare?" and "Why no open tracking?"; and a changelog.
- [ ] **Step 2: Write the root `README.md`.** Cover:
  - What the plugin does and doesn't do.
  - Dev setup (`npm install`, `npm run env:start`, the test and lint scripts).
  - **Server cron setup.** Set `define( 'DISABLE_WP_CRON', true );`. On single site the crontab is `* * * * * wp --path=/path cron event run --due-now`. On multisite loop the sites: `* * * * * for u in $(wp --path=/path site list --field=url); do wp --path=/path --url="$u" cron event run --due-now; done`.
  - The IP-source guidance from the spec: leave it on Direct if the server already restores the real IP, and lock the origin to the proxy when using a header option.
- [ ] **Step 3: Generate the `.pot` file.** Run `npx wp-env run cli wp i18n make-pot wp-content/plugins/simplest-email-subscribe-and-notify wp-content/plugins/simplest-email-subscribe-and-notify/languages/simplest-email-subscribe-and-notify.pot`. Expected: the file is written, and no warning reports a missing text domain.
- [ ] **Step 4: Lint.** Run `npm run lint:php`. Expected: 0 errors and 0 warnings. Fix anything it reports.
- [ ] **Step 5: Run Plugin Check.** Run `npm run plugin-check`. Expected: no errors. Fix every error. Warnings are fixed or explained in the commit message.
- [ ] **Step 6: Run the full suites.** Run `npm run test:php && npm run test:php:multisite`. Expected: all pass.
- [ ] **Step 7: Run an end-to-end check by hand in wp-env.**
  1. Add the `[sesan_subscribe]` shortcode to a page and subscribe.
  2. Use `npx wp-env run cli wp eval` to print the last mail, or install a mail catcher.
  3. Confirm the subscription.
  4. Publish a post and run `npx wp-env run cli wp cron event run sesan_process_queue`. The notification arrives with working manage and unsubscribe links.
  5. Unsubscribe.
  6. Repeat steps 1–5 on a multisite subsite.
- [ ] **Step 8: Commit.** `docs: readme, pot, lint and plugin-check clean`

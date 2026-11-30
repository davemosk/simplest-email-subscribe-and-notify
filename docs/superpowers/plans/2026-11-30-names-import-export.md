# Names, Greeting, CSV Import/Export Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Store optional first/last names, greet subscribers with a configurable greeting, and import/export subscribers as CSV.

**Architecture:** Two nullable columns on the existing subscribers table (DB_VERSION 3, self-healed). A small pure `Sesan_Csv` class parses and builds CSV; admin handlers on the Subscribers page call it. Greeting rendering lives in `Sesan_Mailer`.

**Tech Stack:** As before: PHP 8.0+, WP 6.2+, PHPUnit via wp-env, PHPCS/WPCS, Plugin Check. No new dependencies.

**Spec:** `docs/superpowers/specs/2026-11-30-names-import-export-design.md`, plus the base design `docs/superpowers/specs/2026-11-30-subscribe-notification-design.md`.

## Global Constraints

- All the base plan's Global Constraints still apply: prefix `sesan_`, MIT headers, no deps or build step, nonces and `manage_options` on admin actions, `$wpdb->prepare`, escape at output, translatable strings, lint 0/0, Plugin Check with no errors, and both suites green.
- Names are capped at 100 characters, cleaned with `sanitize_text_field`, with whitespace collapsed and trimmed. They are stored as `''` when empty.
- Imported subscribers are active immediately, with `confirmed_at` = now and no email.
- On import, existing subscribers keep their status. Empty name fields are filled from the file, and non-empty names are never overwritten.
- The greeting default is `Hi {first_name},`. With an empty first name, `{first_name}` is removed along with any preceding whitespace or commas, then the result is trimmed. An empty greeting setting means no greeting line.
- The export header is exactly `email,first_name,last_name,status,subscribed,confirmed`. The file is UTF-8 with a BOM, and cells starting with `=` `+` `-` `@` TAB or CR are prefixed with `'`.
- The import limit is 2 MB. Accepted delimiters are `,` `;` and TAB, detected from the header line, and a BOM is stripped.

## Review Focus

1. **Signup with a name for an already-active address:** the name must not change and the response must be identical. Test in Task 3.
2. **CSV quirks:** an Excel semicolon file with a BOM and CRLF line endings, quoted fields containing delimiters, non-ASCII names, a blank trailing line, and duplicate rows. Tests in Task 4.
3. **Hostile name values:** `<script>`, `=CMD()`, and over-long names must be escaped in emails and admin pages, defused in the export, and truncated in storage. Tests in Tasks 1, 2 and 4.
4. **Greeting edge cases:** `Kia ora {first_name}` with an empty name gives `Kia ora`; `Hi {first_name},` gives `Hi,`; a greeting with no placeholder is shown as written. Test in Task 2.
5. **Upgrade from DB_VERSION 2:** the columns are added and existing rows are readable with empty names. Test in Task 1.

---

### Task 1: Name storage, upgrade, privacy

**Files:** Modify `plugin/includes/class-sesan-install.php`, `class-sesan-subscribers.php`, `class-sesan-privacy.php`. Test: `tests/test-subscribers.php`, `tests/test-install.php`, `tests/test-privacy.php`.

**Interfaces:**
- Produces:
  - `Sesan_Install::DB_VERSION = '3'`, and the schema gains `first_name varchar(100) NOT NULL DEFAULT ''` and `last_name varchar(100) NOT NULL DEFAULT ''` (lowercase types, so dbDelta won't issue spurious ALTERs).
  - `Sesan_Subscribers::normalize_name( string $name ): string`.
  - `Sesan_Subscribers::create( string $email, string $status, string $first_name = '', string $last_name = '' ): ?object`.
  - `Sesan_Subscribers::set_names( int $id, ?string $first_name, ?string $last_name ): bool`. A `null` argument leaves that field unchanged.
  - Rows include `first_name` and `last_name`.
  - `Sesan_Subscribers::query()` search also matches first and last name.
  - The privacy exporter adds "First name" and "Last name". The policy text gains: "If you give your name, we store it with your subscription and use it to greet you in emails."

- [ ] **Step 1: Write the failing tests.** Add `test_normalize_name_cleans_and_caps`: `"  Aroha \t <b>Te</b>  Whare "` gives `'Aroha Te Whare'`, and a 150-character string becomes length 100 (use `mb_strlen`). The other tests:
  - `test_create_stores_names`
  - `test_set_names_null_leaves_field`
  - `test_query_search_matches_first_name`
  - `test_upgrade_from_v2_adds_name_columns`: drop both columns and set the version to `'2'`, run `maybe_upgrade()`, then assert both columns exist and an existing row has `first_name === ''`. Follow the existing heal-test commit pattern in `tests/test-install.php`.
  - `test_install_on_current_schema_issues_no_alter`: the existing test, which must stay green.
  - `test_exporter_includes_names`
  - `test_policy_text_mentions_name`
- [ ] **Step 2: Run the tests.** Run `npm run test:php -- --filter 'Subscribers|Install|Privacy'`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests again,** then both full suites and lint. Expected: PASS.
- [ ] **Step 5: Commit.** `feat: store optional subscriber names (DB v3)`

### Task 2: Greeting and {first_name} in emails

**Files:** Modify `class-sesan-settings.php`, `class-sesan-mailer.php`, `templates/email.php`, `class-sesan-admin-settings.php`. Test: `tests/test-mailer.php`, `tests/test-settings.php`, `tests/test-admin-settings.php`.

**Interfaces:**
- Consumes: subscriber rows with `first_name` (Task 1).
- Produces:
  - New settings keys:
    - `greeting`, default `__( 'Hi {first_name},', … )` with a translators comment. It is plain text, tags are stripped, newlines are stripped, and the empty string is allowed.
    - `ask_first_name`, a boolean defaulting to `true`. It is a checkbox, and an unchecked box saves `false`.
  - `Sesan_Mailer::render_greeting( string $template, string $first_name ): string` returns raw text. It applies the empty-name rule from the Global Constraints, and `{first_name}` is replaced with the name.
  - `{first_name}` is added to `Sesan_Mailer::placeholders()`, so it works in intro and footer.
  - The template receives `$greeting_html`. It is escaped, and `''` means no line. It appears above the intro in notification and confirmation emails, and the plain-text part gets the greeting line too.
  - The settings page gets a "Greeting" field in the Email section, with help text "Use {first_name}. If a subscriber has no first name, it is left out: "Kia ora {first_name}" becomes "Kia ora"." It also gets an "Ask for first name on the signup form" checkbox. The placeholder help list adds `{first_name}`.

- [ ] **Step 1: Write the failing tests.**
  - `test_render_greeting_rules`, with data-provider cases:
    - `('Kia ora {first_name}','Aroha')` gives `'Kia ora Aroha'`
    - `('Kia ora {first_name}','')` gives `'Kia ora'`
    - `('Hi {first_name},','')` gives `'Hi,'`
    - `('Hello, {first_name}!','')` gives `'Hello!'`
    - `('Welcome','Aroha')` gives `'Welcome'`
    - `('', 'Aroha')` gives `''`
  - `test_notification_has_greeting_line_escaped`: first name `<script>x</script>` is stored via `$wpdb` to bypass normalisation. The HTML must contain neither `<script>` nor double escaping, and the text part must contain the greeting.
  - `test_empty_greeting_setting_no_line`
  - `test_confirmation_email_has_greeting`
  - `test_first_name_placeholder_in_intro`
  - `test_settings_sanitize_greeting_and_ask_first_name`
  - `test_settings_page_renders_greeting_field_and_checkbox`
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests to confirm they pass,** then both full suites and lint.
- [ ] **Step 5: Commit.** `feat: configurable greeting with {first_name}`

### Task 3: First name in signup, manage page and admin add/list

**Files:** Modify `class-sesan-signup.php`, `class-sesan-pages.php`, `class-sesan-admin-subscribers.php`, `class-sesan-subscribers-list-table.php`. Test: `tests/test-signup.php`, `tests/test-pages.php`, `tests/test-admin-subscribers.php`.

**Interfaces:**
- Consumes: Task 1's `create(..., $first, $last)`, `set_names()` and `normalize_name()`, and Task 2's `ask_first_name` setting.
- Produces:
  - **Signup form:** an optional `first_name` input, labelled "First name (optional)", with `autocomplete="given-name"`, shown only when `ask_first_name` is on. `process()` reads `first_name`:
    - created: store the name
    - resent (pending): `set_names( id, $first ?: null, null )`, so an empty value keeps the existing name
    - noop (active): never touch the name
    - The returned outcomes are unchanged.
  - **Manage page:** a "Your first name" form (`op=name`, field `first_name`). The POST calls `set_names( id, normalize, null )`; an empty value clears the name. The response is "Your name has been updated." It applies only to `manage`-signed URLs.
  - **Admin:**
    - `Sesan_Admin_Subscribers::add( string $email, bool $skip_confirm, string $first_name = '', string $last_name = '' ): string`, with the same outcomes. For `exists` it fills empty names only.
    - The "Add subscriber" form gets first and last name inputs.
    - The list table gets a "Name" column (first + last, escaped), and search covers names through `query()`.

- [ ] **Step 1: Write the failing tests.**
  - `test_signup_stores_first_name`
  - `test_signup_field_hidden_when_setting_off`
  - `test_signup_active_address_name_unchanged_and_same_redirect`
  - `test_pending_resend_updates_name_only_when_given`
  - `test_manage_name_post_updates`
  - `test_manage_name_get_never_mutates`
  - `test_unsubscribe_signed_url_cannot_change_name`
  - `test_admin_add_with_names`
  - `test_admin_add_existing_fills_empty_names_only`
  - `test_list_table_name_column_escaped`
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests to confirm they pass,** then both full suites and lint.
- [ ] **Step 5: Commit.** `feat: first name on signup, manage page and admin`

### Task 4: CSV import and export

**Files:** Create `plugin/includes/class-sesan-csv.php`. Modify `class-sesan-admin-subscribers.php` and the main file (require). Test: `tests/test-csv.php`, `tests/test-admin-subscribers.php`.

**Interfaces:**
- Consumes: Task 1's `Sesan_Subscribers::create`, `find_by_email`, `set_names`, `normalize_email` and `normalize_name`, and `query()` for export.
- Produces:
  - `Sesan_Csv::parse( string $contents ): array`, a pure function. It returns either `array( 'rows' => array<array{email:string,first_name:string,last_name:string}>, 'error' => '' )` or `array( 'rows' => array(), 'error' => '<message>' )`. The steps:
    1. Strip the BOM.
    2. Detect the delimiter by counting `,`, `;` and TAB in the header line; the most frequent wins, with `,` as the default.
    3. Parse with `str_getcsv` per record, handling quoted newlines by reading the content through `php://temp` + `fgetcsv`.
    4. Match headers with the spec's alias lists after `strtolower` and removing spaces, `_` and `-`.
    5. Split a full-name column at the first space, but only when there are no first/last columns.
    6. Skip blank lines.
    - When there is no email column, the error is "No email column found. Add a header row with a column named "email"."
  - `Sesan_Csv::cell( string $value ): string`, the defusing rule.
  - `Sesan_Csv::build( array $subscribers ): string` builds the full file: BOM, header line, rows, with each cell put through `cell()` and RFC 4180 quoting (`fputcsv` to `php://temp`).
  - `Sesan_Admin_Subscribers::import_rows( array $rows ): array{added:int,updated:int,existing:int,invalid:int}`:
    - New addresses are created `active` with names.
    - Existing addresses get their empty names filled. That counts as `updated` if anything changed, otherwise `existing`.
    - Invalid emails count as `invalid`.
    - Duplicates within a file are counted once, under the first occurrence's outcome.
  - Admin UI on the Subscribers page:
    - An "Import subscribers" section with a file input (`accept=".csv,text/csv"`) posting `multipart/form-data` to admin-post `sesan_import`.
    - The import handler checks the nonce and `manage_options`, rejects missing uploads, upload errors and files over 2 MB with a notice, reads via `$_FILES['csv']['tmp_name']` (checked with `is_uploaded_file`), and redirects with `sesan_notice=imported&added=…&updated=…&existing=…&invalid=…`.
    - The notice reads "Imported: %1$d added, %2$d updated, %3$d already subscribed, %4$d invalid." and is followed by the line "Imported subscribers are active immediately and receive no confirmation email."
    - Error notices are passed by whitelisted codes (`import_no_file`, `import_too_large`, `import_no_email_column`).
    - An "Export CSV" button is a nonce'd admin-post `sesan_export` link. The handler checks the nonce and capability, sends `Content-Type: text/csv; charset=utf-8` and `Content-Disposition: attachment; filename="subscribers-{sanitize_title(blogname)}-{Y-m-d}.csv"` plus `nocache_headers()`, echoes `Sesan_Csv::build()` of all subscribers ordered by id, and exits behind `sesan_exit_after_redirect`.

- [ ] **Step 1: Write the failing tests** in `tests/test-csv.php`:
  - `test_parse_comma_with_header_aliases`
  - `test_parse_semicolon_bom_crlf`
  - `test_parse_quoted_delimiter_and_newline`
  - `test_parse_full_name_split`
  - `test_parse_full_name_ignored_when_first_last_present`
  - `test_parse_no_email_column_error`
  - `test_parse_skips_blank_lines`
  - `test_parse_non_ascii_names`
  - `test_cell_defuses_formula_prefixes`: data provider covering `=`, `+`, `-`, `@`, TAB, CR and a normal value
  - `test_build_header_bom_and_quoting`

  And in `tests/test-admin-subscribers.php`:
  - `test_import_rows_counts_and_states`: new active with `confirmed_at` set and no mail; existing pending keeps pending, gets its empty name filled and counts as updated; existing with a name is not overwritten and counts as existing; invalid; in-file duplicate
  - `test_import_handler_requires_nonce_and_cap`
  - `test_import_handler_rejects_too_large`
  - `test_export_handler_outputs_csv_with_defused_cells`: capture output with `ob_start` and the exit filter
  - `test_export_requires_cap`
  - `test_import_section_and_export_link_render`
- [ ] **Step 2: Run the tests to confirm they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests to confirm they pass,** then both full suites and lint.
- [ ] **Step 5: Commit.** `feat: CSV import and export of subscribers`

### Task 5: Docs, .pot, release checks

**Files:** Modify `plugin/readme.txt`, `README.md`, `plugin/languages/*.pot`.

- [ ] **Step 1: Update the docs.**
  - **readme.txt:**
    - Feature list: names, greeting, CSV import/export.
    - FAQ "How do I move subscribers from another plugin?" with steps covering exporting a CSV from the old plugin, the recognised column names, that imported people are active with no email sent (consent assumed), that existing subscribers are not changed apart from filling missing names, and the 2 MB limit.
    - FAQ "Can I personalise the greeting?" with `Kia ora {first_name}` as the example.
    - Changelog entry for 0.2.0.
  - **README.md:** the same, briefly.
  - **Version bump:** 0.2.0 in the plugin header, `SESAN_VERSION`, the readme Stable tag, and the test that asserts the version.
- [ ] **Step 2: Regenerate the .pot** with the make-pot command used before.
- [ ] **Step 3: Run the release checks.** Run `npm run lint:php`, `npm run plugin-check`, and both test suites. Expected: all clean or green.
- [ ] **Step 4: Run an end-to-end check by hand** with the dev mail-log mu-plugin:
  1. Import a small semicolon CSV containing a name with a macron (e.g. "Māia").
  2. Export it and check the row round-trips.
  3. Publish a post and run the queue.
  4. Check the logged email starts with the configured greeting `Kia ora Māia`, and with `Kia ora` for a subscriber without a name.
- [ ] **Step 5: Commit.** `docs: names, greeting, import/export; v0.2.0`

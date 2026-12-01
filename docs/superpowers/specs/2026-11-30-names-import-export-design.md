# Names, greeting, CSV import/export — Design addendum

Date: 2026-11-30. Extends `2026-11-30-subscribe-notification-design.md`, which still governs everything not changed here.

## Intent

Site owners need to move existing subscriber lists from other plugins (Icegram Express, MailPoet, The Newsletter Plugin, Jetpack, …) into this one, and to get their list back out so they are never locked in. Subscribers can now have names, and emails can greet them by first name with a configurable greeting (for example "Kia ora {first_name}").

## Decided by the user

- **Import:** CSV. Consent is assumed, so imported subscribers are **active immediately** and get no confirmation email.
- **Export:** CSV containing email and name.
- **Names:** first name and last name are stored separately.
- **Signup:** the form asks for a first name. It is optional (approach C).
- **Greeting:** configurable, for example `Kia ora {first_name}`. With no first name it becomes "Kia ora".

## Proposed by Claude, not objected to

- **Storage:** two nullable columns, `first_name VARCHAR(100)` and `last_name VARCHAR(100)`. `DB_VERSION` becomes `'3'`, and the existing self-heal adds the columns on update.
- **Name cleaning:** names go through `sanitize_text_field`, have runs of whitespace collapsed, are trimmed, and are capped at 100 characters. An empty name is stored as `''`.
- **Signup form:** one optional "First name" field above the email field. The setting `ask_first_name` (default on) hides it. Last name is not asked for.
  - New signup: the name is stored.
  - Pending address that signs up again with a name: an empty name is filled in; a stored name is never overwritten (anyone can resubmit an address). Once confirmed, the subscriber can change it on the manage page. (Changed in 0.10.2 after the security review.)
  - Active address: nothing changes. This prevents third parties overwriting names, and the response stays identical (no enumeration).
- **Greeting setting `greeting`:** default `__( 'Hi {first_name},' )`.
  - It is shown as its own line at the top of notification and confirmation emails, in both HTML and text parts.
  - An empty setting means no greeting line.
  - When the first name is empty, `{first_name}` is removed along with whitespace and commas immediately before it, and the result is trimmed. So `Kia ora {first_name}` becomes `Kia ora`, and `Hi {first_name},` becomes `Hi,`.
  - The greeting is plain text and escaped. `{first_name}` is also available in the intro and footer.
- **Manage page:** a subscriber can change their first name. No confirmation is needed.
- **Admin:**
  - The "Add subscriber" form gets optional first and last name fields.
  - The list table gets a Name column.
  - Search also matches first and last name.
- **Import (Subscribers page):**
  - Upload one `.csv` of up to 2 MB, protected by a nonce and `manage_options`.
  - A UTF-8 BOM is stripped. The delimiter (`,` `;` or tab) is detected from the header line.
  - Header matching is case-insensitive and ignores spaces, `_` and `-`:
    - email: `email`, `e-mail`, `emailaddress`, `mail`, `subscriberemail`
    - first: `firstname`, `first`, `givenname`, `fname`
    - last: `lastname`, `last`, `surname`, `familyname`, `lname`
    - full name: `name`, `fullname`, `subscribername`
  - A full-name column is split at the first space, and only when there are no separate first/last columns.
  - If no header matches an email column, the import fails with a clear message.
  - Rows:
    - Invalid emails are counted and skipped.
    - A new address is created active, with `confirmed_at` = now, and no mail is sent.
    - An existing address keeps its status. Empty name fields are filled from the file, but non-empty ones are never overwritten.
    - Duplicate rows within the file are counted once.
  - Summary notice: "Imported: X added, Y updated, Z already subscribed, W invalid."
- **Export:**
  - It is a download link, protected by a nonce and `manage_options`.
  - Columns: `email,first_name,last_name,status,subscribed,confirmed`. The two dates are GMT `Y-m-d H:i:s`.
  - The file is UTF-8 with a BOM so Excel reads non-ASCII names, and has a `Content-Disposition` attachment filename of `subscribers-{site-slug}-{Y-m-d}.csv`.
  - **CSV injection defence:** a cell starting with `=`, `+`, `-`, `@`, tab or CR is prefixed with `'`.
- **Privacy:** the exporter adds First name and Last name. The eraser already deletes the row. The policy text says a name is stored if given.

## Non-goals

Plugin-specific database importers (CSV only), field mapping UI, custom fields beyond names, and import of unsubscribed or bounced lists.

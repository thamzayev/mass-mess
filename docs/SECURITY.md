# Security review

**Date:** 2026-12-07
**Scope:** the whole application: routes, controllers, Filament resources, jobs, services, configuration, Docker setup, dependencies.
**Baseline:** commit `5aa2b3e` (Laravel 12.13, Filament 3.3, Livewire 3.6).

All the findings below were fixed in the same change as the upgrade to Laravel 13 / Filament 5 (see [UPGRADE.md](UPGRADE.md)), except the items under [Open recommendations](#open-recommendations). Each fix is covered by a test in `tests/Feature`.

## Summary

| # | Finding | Severity | Status |
|---|---------|----------|--------|
| 1 | Anyone could download any private file without signing in | Critical | Fixed |
| 2 | Dependencies with 119 known vulnerabilities (25 packages) | Critical | Fixed |
| 3 | Any signed-in user could manage all users, including their passwords | Critical | Fixed |
| 4 | Decrypted SMTP passwords were sent to the browser | High | Fixed |
| 5 | Tracking events (recipient addresses, IPs) visible to and editable by every user | High | Fixed |
| 6 | CSV values were inserted into e-mails and PDFs as raw HTML | High | Fixed |
| 7 | Open redirect through the click-tracking URL | Medium | Fixed |
| 8 | Tracking events could be forged; no rate limiting | Medium | Fixed |
| 9 | PDF rendering: TLS verification off, no limits on remote/local file access (SSRF) | Medium | Partly fixed (see recommendation R1) |
| 10 | Static attachments of different users could overwrite each other | Medium | Fixed |
| 11 | "SSL" SMTP setting ignored; sender address changed globally in the queue worker | Medium | Fixed |
| 12 | Personal data written to the logs | Medium | Fixed |
| 13 | Docker image contained `.env`, dev packages and world-writable folders | Medium | Fixed |
| 14 | Full CSV data sent through the browser in a hidden field | Low | Fixed |
| 15 | Private disk configured to be served over HTTP | Low | Fixed |
| 16 | User form forced a password reset on every edit; no unique e-mail check | Low | Fixed |

Bugs found along the way and fixed:

- The "Send" action on a single e-mail marked it as sent **without sending it**. It now queues `SendQueuedEmailJob`.
- On a fresh install the `emails` table had a `batch_id` column, but the code uses `email_batch_id`, so generating e-mails failed. A migration renames the column when needed.
- Tracking could not work: the pixel URL was built with a method that does not exist (`Route::url`) and wrong parameter names, and link rewriting was never called.
- `emails.error_message` was limited to 255 characters, so long SMTP errors failed to save.

## Findings

### 1. Unauthenticated download of any private file (Critical)

`GET /attachments/download?path=…` had no authentication and took the file path from the query string. Anyone who could reach the server could download every file on the private disk, including every user's recipient CSV files (personal data) and generated PDFs.

**Fix:** the route is now `GET /emails/{email}/attachments/{index}`. It requires a signed-in user, checks `EmailPolicy::downloadAttachment` (the user must own the e-mail's batch) and picks the file from the e-mail's own attachment list. A path from the request is never used. See `app/Http/Controllers/AttachmentController.php`.

### 2. Vulnerable dependencies (Critical)

`composer audit` on the old lock file reported **119 advisories across 25 packages**, including critical ones in `laravel/framework` and `livewire/livewire`, plus issues in Filament (action authorization bypass, unauthenticated uploads on auth pages), Dompdf (local file read through SVG, chroot bypass), Guzzle, Symfony and TinyMCE.

**Fix:** everything was upgraded (see [UPGRADE.md](UPGRADE.md)). `composer audit` now reports no advisories, and the CI workflow runs it on every push.

### 3. No authorization on user management (Critical)

There were no policies, so every resource was open to every user who could sign in. Through the Users resource any user could list all users, change anyone's e-mail address or password (taking over the account), create users and delete users.

**Fix:**
- A `users.is_admin` flag (migration `2026_12_07_000000`), not mass-assignable.
- Policies for every model in `app/Policies`. Filament checks them on every page and action:
  - `UserPolicy`: admins only; admins cannot delete themselves.
  - `EmailBatchPolicy`, `SmtpConfigurationPolicy`: owner only.
  - `EmailPolicy`, `EmailTrackingEventPolicy`: owner of the batch only. Tracking events cannot be created or edited by hand.
- Resource queries stay scoped to the current user, as defense in depth.
- `php artisan user:admin {email}` grants admin rights (`--revoke` removes them).

### 4. SMTP passwords sent to the browser (High)

The SMTP form loaded the decrypted password into the Livewire form state, so it was part of the page sent to the browser. Because the Users resource reused that form for every user's SMTP configurations, **any user could read every other user's SMTP password**.

**Fix:** the password field is never filled from the database. It is saved only when a new value is typed, so leaving it empty keeps the current password. The model also hides `password` when it is serialized. The host must be a plain hostname, and the port must be between 1 and 65535.

### 5. Tracking events not scoped (High)

The tracking-events resource had no query scope or policy. Every user could list, view, edit, create and delete the open/click events of every batch, which include recipient addresses, IP addresses and user agents.

**Fix:** the query is scoped to the current user's batches, the policy forbids creating and editing, and the create/edit pages were removed.

### 6. CSV values inserted as raw HTML (High)

`[[ column ]]` placeholders were replaced with the raw CSV value in the HTML body and in PDF templates. A CSV cell such as `<img src="http://internal-host/…">` or a phishing link ended up in the e-mail. In PDFs it was also fetched by Dompdf on the server, which is server-side request forgery (SSRF). The PDF templates were also processed twice, so placeholders inside CSV values were expanded.

**Fix:** `EmailTemplateService::replacePlaceholders()` takes an `$escapeHtml` flag. HTML outputs (e-mail body, PDF header, body and footer) escape CSV values. Plain-text outputs (addresses, subject, file names) do not. PDF templates are processed once.

> **Behavior change:** if a CSV deliberately contains HTML (for example `<b>`), it now shows as text. Put formatting in the template instead.

### 7. Open redirect (Medium)

`/tracking/click/{batch}/{recipient}/{url}` redirected to any base64-encoded URL without checking it, even when tracking was disabled. Anyone could build `https://your-domain/tracking/click/…` links that redirect to a phishing site, using your domain's reputation.

**Fix:** tracking URLs are signed (`URL::signedRoute`) when the e-mail is generated. A click without a valid signature returns 403, and only absolute `http`/`https` targets are allowed.

### 8. Forged tracking events (Medium)

The open/click endpoints recorded an event for any batch ID and recipient without any check, so anyone could fill the database or fake statistics.

**Fix:** events are recorded only when the signature is valid, tracking is enabled both globally and on the batch, and the input is length-limited. The routes are rate-limited (`throttle:tracking`, 120 requests per minute per IP, defined in `AppServiceProvider`).

### 9. PDF rendering (Medium, partly fixed)

Dompdf ran with remote resources enabled, **TLS certificate verification turned off**, and no limit on which hosts or local folders it could read. Template HTML could make the server fetch internal URLs, such as cloud metadata endpoints.

**Fix:**
- TLS verification is on by default (`PDF_VERIFY_SSL`).
- Local file access is limited to the Dompdf package, `storage/fonts` and `public/`.
- PHP and JavaScript in PDFs are explicitly disabled.
- `PDF_ALLOWED_REMOTE_HOSTS` limits which hosts remote resources may come from.
- Dompdf was upgraded to 3.1.6 (fixes local file read and chroot bypass CVEs).
- CSV values can no longer inject tags (finding 6).

**Still open:** remote resources are allowed from any host until `PDF_ALLOWED_REMOTE_HOSTS` is set; see R1.

### 10. Static attachments overwriting each other (Medium)

Static attachments were stored with their original names in one shared `static-attachments/` folder. If two users, or two batches, uploaded `brochure.pdf`, the second upload replaced the first, and the first batch then sent the other user's file.

**Fix:** each upload is stored in its own folder, `static-attachments/{user}/{ulid}/`. The original file name is kept, so recipients still see it. Recipient CSVs go to `csv-uploads/{user}/`. Upload sizes are limited (`UPLOAD_CSV_MAX_KB`, `UPLOAD_ATTACHMENT_MAX_KB`).

### 11. SMTP transport (Medium)

- Laravel 11+ ignores the `encryption` mailer key, so "SSL" on a port other than 465 silently connected without TLS. "TLS" did not *require* STARTTLS, so a downgraded connection could send credentials in clear text.
- The job changed the global `mail.from` config inside the long-running queue worker and never removed the per-job mailers, which kept SMTP credentials in memory.

**Fix:** "SSL" maps to `smtps` (implicit TLS), and "TLS" sets `require_tls`. The sender is set on each message. The mailer is purged and its config removed after each job.

### 12. Personal data in logs (Medium)

Every generated e-mail body was logged at `info` level, failed rows were logged with all their CSV data, and sends were logged with the recipient address.

**Fix:** those log lines were removed or reduced to IDs.

### 13. Docker setup (Medium)

- `COPY . .` copied `.env` (APP_KEY, database and mail credentials) into the image.
- `composer install` installed dev packages (Debugbar) in the production image.
- `storage/` was `chmod 777`, and the container ran as root during the build.
- Database passwords were hard-coded in `docker-compose.yml`, and `mysql:latest` was unpinned.
- The `intl` extension could not build (missing `libicu-dev`), and `gd` was missing, which Dompdf needs for images.

**Fix:**
- A new `.dockerignore`.
- `composer install --no-dev`.
- Ownership by `www-data` with `ug+rwX`, and the image runs as `www-data`.
- Secrets read from `.env`.
- Pinned `mysql:8.4` and `nginx:1.29-alpine`.
- `PHP_VERSION` build argument.
- nginx now sets basic security headers, hides its version, executes only `index.php` and denies dotfiles.

### 14. CSV data sent through the browser (Low)

The whole parsed CSV was put in a hidden form field and saved from what the browser sent back. That is a large payload on every request, and the data could be tampered with.

**Fix:** the upload handler only builds the preview. When the batch is saved, the Create and Edit pages re-read the stored CSV on the server (`EmailBatchResource::withCsvData()`).

### 15. Private disk served over HTTP (Low)

`config/filesystems.php` had `'serve' => true` on the private disk. It was protected by signed URLs, but nothing needs it, and on Laravel 13 it also clashes with the `local` disk.

**Fix:** set to `false`.

### 16. User form (Low)

Editing a user required entering a new password every time, there was no password policy, and e-mail addresses were not checked for uniqueness.

**Fix:**
- The password is required only when creating a user and kept when left empty.
- `Password::defaults()`: at least 8 characters, or in production 12 characters with mixed case and numbers.
- The e-mail address must be unique.
- The panel e-mail domain allow-list, previously hard-coded to `ada.edu.az`, is now `PANEL_ALLOWED_EMAIL_DOMAINS`.

## Open recommendations

| # | Recommendation | Why |
|---|----------------|-----|
| R1 | Set `PDF_ALLOWED_REMOTE_HOSTS` in production (for example your own domain and image CDN) | Template authors can still make the server fetch any URL while rendering PDFs (SSRF). |
| R2 | Restrict outgoing connections from the app and queue containers, or reject private IP ranges as SMTP hosts | Users can point an SMTP configuration at internal hosts and ports and use the sender as a port scanner. |
| R3 | Turn on Filament multi-factor authentication (`->multiFactorAuthentication()` in `AdminPanelProvider`) | The panel holds SMTP credentials and recipient personal data. |
| R4 | Use an opaque token instead of the base64 recipient address in tracking URLs | The address is readable in the URL, although it cannot be changed. |
| R5 | Define retention: delete old CSV uploads, generated PDFs, `email_batches.data_rows` and tracking events (IP addresses, user agents) after a set period | Data minimisation (GDPR). Nothing is deleted today. |
| R6 | In production set `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, and serve over HTTPS only | Standard hardening. |
| R7 | Add a Content-Security-Policy header | Defense in depth for the admin panel. |
| R8 | Add an unsubscribe link and header for bulk mail | Required by most anti-spam laws and by large mailbox providers. |

# Upgrade to Laravel 13 / Filament 5 / PHP 8.5

**Date:** 2026-12-07

## Versions

| Component | Before | After |
|-----------|--------|-------|
| PHP (minimum in `composer.json`) | 8.2 | **8.4** (PHPUnit 13 needs 8.4.1+) |
| PHP (Docker image) | 8.3 | **8.5** (build argument `PHP_VERSION`) |
| Laravel | 12.13 | **13.45** |
| Filament | 3.3 | **5.12** |
| Livewire | 3.6 | **4.4** |
| TinyEditor plugin | 2.x | **5.0** |
| Dompdf | 3.1.x | **3.1.6** |
| league/csv | 9.23 | **9.30** |
| laravel/tinker | 2.x | **3.2** |
| PHPUnit | 11.5 | **13.5** |
| Debugbar (dev) | 3.x | **4.4** |

The test suite passes on PHP 8.4 and 8.5. `composer audit` reports no advisories.

### Why PHP 8.5 and not 8.6?

PHP 8.6.0 came out on 2026-11-19. The app was not tested on it here (no 8.6 build was available locally). The dependencies above do not exclude it, so once it has been tried, switching is one setting:

```bash
docker compose build --build-arg PHP_VERSION=8.6
# or set PHP_VERSION=8.6 in .env
```

Add `'8.6'` to the matrix in `.github/workflows/tests.yml` to check it in CI.

## How the upgrade was done

1. **Filament 3 → 4:** installed `filament/upgrade:^4` and ran `vendor/bin/filament-v4 app`. The Rector rules rewrote 34 files:
   - `Form` → `Schema`
   - layout components (`Section`, `Grid`) moved to `Filament\Schemas\Components`
   - `Get` and `Set` moved to `Filament\Schemas\Components\Utilities`
   - table actions moved to `Filament\Actions`, and `->actions()` became `->recordActions()`, `->bulkActions()` became `->toolbarActions()`
   - `$navigationIcon` is now typed `string|BackedEnum|null`
   - widget `$heading` and `$pollingInterval` are no longer static
2. **Laravel 12 → 13 and Filament 4 → 5:** bumped all constraints, ran `composer update -W`, then `vendor/bin/filament-v5 app`. Rector found nothing more to change. The v5 change is mainly Livewire 4.
3. **Manual changes:**
   - Deleted `resources/views/vendor/filament-tinyeditor/tiny-editor.blade.php`. It overrode the TinyEditor **v2** view with `ax-load` attributes that Filament 4+ no longer supports, so it would have broken the editor. If it held a deliberate customisation, publish the new view (`php artisan vendor:publish --tag=filament-tinyeditor-views`) and re-apply it.
   - `config/filesystems.php`: the private disk's `serve` is now `false`. Laravel 13 refuses to start when two served disks share `/storage`.
   - `config/database.php`: `PDO::MYSQL_ATTR_SSL_CA` is deprecated in PHP 8.5; it now uses `Pdo\Mysql::ATTR_SSL_CA` on 8.5+.
   - Replaced the deprecated `->reactive()` with `->live()` and `BadgeColumn` with `TextColumn::badge()`.
   - The CSV upload callback no longer relies on the v3 `?UploadedFile` signature.
   - `bootstrap/app.php` sends guests to the Filament login (`redirectGuestsTo`), because the app has no `login` route.
   - Removed `filament/upgrade` afterwards (it brings Rector and PHPStan).
4. **Security fixes:** see [SECURITY.md](SECURITY.md).

## Updating an existing installation

Back up the database and `storage/app/private` first.

```bash
git pull
composer install --no-dev --optimize-autoloader   # PHP 8.4+ required
php artisan migrate --force                        # adds users.is_admin, fixes the emails table
php artisan filament:upgrade                       # publishes Filament 5 assets
php artisan optimize:clear

# Give at least one person access to user management:
php artisan user:admin you@example.com

# Queue workers hold the old code in memory and must be restarted:
php artisan queue:restart
```

Review the new `.env` settings (all optional; see `.env.example` and `config/massmess.php`):

| Variable | Default | Purpose |
|----------|---------|---------|
| `PANEL_ALLOWED_EMAIL_DOMAINS` | `ada.edu.az` | E-mail domains that may sign in to `/admin` (previously hard-coded). Admins can always sign in. Empty means anyone with an account. |
| `EMAIL_TRACKING_ENABLED` | `false` | Global switch for open/click tracking. |
| `UPLOAD_CSV_MAX_KB` / `UPLOAD_ATTACHMENT_MAX_KB` | `10240` | Upload limits. |
| `PDF_ALLOWED_REMOTE_HOSTS` | *(empty = any)* | Hosts Dompdf may fetch images and fonts from. **Set this in production.** |
| `PDF_VERIFY_SSL` | `true` | Verify TLS certificates when Dompdf fetches remote files. |
| `DB_ROOT_PASSWORD` | – | Docker only: MySQL root password. |

### Behavior changes users may notice

- **User management is admin-only.** Run `php artisan user:admin` for whoever should keep it.
- **CSV values are HTML-escaped** in the e-mail body and PDFs. A CSV cell containing HTML now shows as text.
- **SMTP password field is always empty** when editing. Leave it empty to keep the stored password.
- **The "Send" action on a single e-mail now really sends it** (it used to only mark it as sent).
- **Attachment links** now use `/emails/{id}/attachments/{n}` and require signing in.
- **Tracking links are signed.** Unsigned `/tracking/click/...` URLs return 403. Tracking did not work before this change, so no live e-mails contain the old links.
- **"SSL" SMTP configurations** now use implicit TLS on any port, and **"TLS"** requires STARTTLS. A server that does not offer STARTTLS on a "TLS" configuration now fails instead of sending in clear text.

### Docker

`docker-compose.yml` now reads its secrets from `.env` (`DB_PASSWORD`, `DB_ROOT_PASSWORD`, …) and builds a production image (no dev packages; `.env` is not copied in). Run `docker compose up -d --build`. Uploaded files live in the `storage` volume.

## Not upgraded (follow-ups)

- **Front-end toolchain** (`package.json`): Vite 6, `laravel-vite-plugin` 1.x and Tailwind 4.0 are behind (Vite 8, plugin 3.x and Tailwind 4.3 are current). They only build `resources/css/app.css` and `resources/js/app.js` for the welcome page; the Filament panel ships its own assets. Upgrade them together and check `npm run build`.
- **Code style:** `vendor/bin/pint` was not run over the whole codebase, to keep this diff reviewable. Run it in its own commit.

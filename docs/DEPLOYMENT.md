# Deploying to production

This guide sets up MassMess on one Linux server (Ubuntu 24.04 LTS used in the examples) with Nginx, PHP-FPM, MySQL, Supervisor and cron. A Docker variant and notes for Windows Server are at the end.

MassMess has three parts that must all run:

| Part | What it does | How it runs |
|---|---|---|
| Web app | The `/admin` panel, tracking links, attachment downloads | Nginx + PHP-FPM |
| Queue worker | Generates and sends batch e-mails, runs scheduled notifications | `php artisan queue:work`, kept alive by Supervisor |
| Scheduler | Every minute, queues the notifications that are due; prunes old runs daily | cron: `php artisan schedule:run` |

If the worker or the scheduler is not running, the panel still works but nothing is sent.

## 1. Server requirements

- **PHP 8.4** (8.5 also works, but check that an oci8 build exists for it first) with: `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `mysql` (pdo_mysql), `xml`, `zip`, `opcache`, and **`oci8`** if you use Oracle notifications.
- **MySQL 8.0+** or MariaDB 10.6+.
- **Composer 2**. Node.js is not needed.
- **Oracle Instant Client 19 or newer** for Oracle connections. Older clients connect, but queries then have no time limit.
- **Outbound network access** from the server to:
  - the SMTP servers your users configure (ports 25/465/587);
  - each Oracle database (usually port 1521);
  - `generativelanguage.googleapis.com:443`, for *Generate with AI*.
- **A host name with HTTPS**, e.g. `massmess.example.com`.

Sizing: 2 vCPU / 4 GB RAM is enough for one worker and moderate volumes. PDF generation (Dompdf) is the most memory-hungry part.

## 2. Install the packages

```bash
sudo apt update
sudo apt install -y software-properties-common unzip git nginx mysql-server supervisor
sudo add-apt-repository -y ppa:ondrej/php
sudo apt install -y php8.4-fpm php8.4-cli php8.4-bcmath php8.4-curl php8.4-gd php8.4-intl \
    php8.4-mbstring php8.4-mysql php8.4-xml php8.4-zip php8.4-opcache php8.4-dev php-pear libaio1t64
curl -sS https://getcomposer.org/installer | sudo php -- --install-dir=/usr/local/bin --filename=composer
```

### Oracle Instant Client and oci8

```bash
# Instant Client (Basic Light + SDK). Get the current zip names from:
# https://www.oracle.com/database/technologies/instant-client/linux-x86-64-downloads.html
sudo mkdir -p /opt/oracle && cd /opt/oracle
sudo curl -LO https://download.oracle.com/otn_software/linux/instantclient/instantclient-basiclite-linuxx64.zip
sudo curl -LO https://download.oracle.com/otn_software/linux/instantclient/instantclient-sdk-linuxx64.zip
sudo unzip -o instantclient-basiclite-linuxx64.zip && sudo unzip -o instantclient-sdk-linuxx64.zip
IC=$(ls -d /opt/oracle/instantclient_* | sort -V | tail -1)
echo "$IC" | sudo tee /etc/ld.so.conf.d/oracle-instantclient.conf && sudo ldconfig
# Ubuntu 24.04 renamed libaio; Instant Client looks for the old name.
[ -e /usr/lib/x86_64-linux-gnu/libaio.so.1 ] || sudo ln -s /usr/lib/x86_64-linux-gnu/libaio.so.1t64 /usr/lib/x86_64-linux-gnu/libaio.so.1

# oci8 for PHP 8.4
echo "instantclient,$IC" | sudo pecl install oci8-3.4.0
echo "extension=oci8.so" | sudo tee /etc/php/8.4/mods-available/oci8.ini
sudo phpenmod oci8 && sudo systemctl restart php8.4-fpm

php -m | grep oci8 && php -r 'echo oci_client_version(), PHP_EOL;'   # expect 19 or newer
```

Both PHP-FPM (for *Test connection* and the previews) and the CLI (for the worker) need oci8. On Ubuntu both load `mods-available`, so `phpenmod` covers both.

### PHP settings

Create `/etc/php/8.4/fpm/conf.d/99-massmess.ini` and copy it to `/etc/php/8.4/cli/conf.d/`:

```ini
upload_max_filesize = 20M
post_max_size = 20M
memory_limit = 512M
max_execution_time = 120
expose_php = Off
opcache.enable = 1
opcache.validate_timestamps = 0   ; reset by "php-fpm reload" on each deploy
```

## 3. Database

```bash
sudo mysql <<'SQL'
CREATE DATABASE massmess CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'massmess'@'localhost' IDENTIFIED BY 'CHANGE-ME-long-random-password';
GRANT ALL PRIVILEGES ON massmess.* TO 'massmess'@'localhost';
SQL
```

## 4. Get the code

```bash
sudo mkdir -p /var/www/massmess && sudo chown $USER:www-data /var/www/massmess
git clone https://github.com/thamzayev/mass-mess.git /var/www/massmess
cd /var/www/massmess
composer install --no-dev --optimize-autoloader --no-interaction
cp .env.example .env
php artisan key:generate
sudo chown -R $USER:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
```

## 5. Configure `.env`

Change at least these values from `.env.example`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://massmess.example.com

LOG_STACK=daily
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=massmess
DB_USERNAME=massmess
DB_PASSWORD=CHANGE-ME-long-random-password

SESSION_SECURE_COOKIE=true

QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=3660          # must stay longer than the longest job (3600 s)

# Who may sign in (comma-separated domains). Admins can always sign in.
PANEL_ALLOWED_EMAIL_DOMAINS=example.com

# Limit where PDF templates and Oracle connections may point to.
PDF_ALLOWED_REMOTE_HOSTS=
EXTERNAL_DB_ALLOWED_HOSTS=erp-db.example.com,erp-db2.example.com

# Generate with AI (optional). Set NOTIFICATIONS_AI_SAMPLE_ROWS=0 to send column names only.
GEMINI_API_KEY=
GEMINI_MODEL=gemini-2.5-flash
```

> **Back up `APP_KEY`.** SMTP passwords and database-connection passwords are encrypted with it. If the key is lost or changed, every saved password must be entered again. Keep `.env` out of git and readable only by the deploy user and `www-data` (`chmod 640 .env`).

All settings are described in `README.md` and `docs/SCHEDULED_NOTIFICATIONS.md`.

## 6. Initialize the app

```bash
php artisan migrate --force
php artisan optimize          # caches config, routes, views and events
php artisan filament:optimize # caches Filament components and icons
php artisan make:filament-user
php artisan user:admin you@example.com
```

After `optimize`, changes to `.env` take effect only after running `php artisan optimize` again.

## 7. Nginx and HTTPS

`/etc/nginx/sites-available/massmess`:

```nginx
server {
    listen 80;
    server_name massmess.example.com;
    root /var/www/massmess/public;
    index index.php;

    server_tokens off;
    client_max_body_size 20M;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 180;
    }

    location ~ \.php$ { return 404; }
    location ~ /\.(?!well-known).* { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/massmess /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d massmess.example.com   # adds HTTPS and the http->https redirect
```

**Behind a load balancer or reverse proxy that terminates HTTPS:** Laravel must trust the proxy, or it builds `http://` links and asset URLs. Add this to `bootstrap/app.php` inside `withMiddleware`:

```php
$middleware->trustProxies(at: ['10.0.0.0/8']); // your proxy's address range
```

## 8. Queue worker (Supervisor)

`/etc/supervisor/conf.d/massmess-worker.conf`:

```ini
[program:massmess-worker]
command=php /var/www/massmess/artisan queue:work --sleep=3 --tries=3 --max-time=3600
directory=/var/www/massmess
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=3700
redirect_stderr=true
stdout_logfile=/var/www/massmess/storage/logs/worker.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
```

```bash
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

- **More throughput:** raise `numprocs`. Each worker sends one e-mail at a time. Most SMTP servers also limit the sending rate.
- **`stopwaitsecs`:** this is longer than the longest job, so a deploy doesn't kill a job halfway through sending.
- **`DB_QUEUE_RETRY_AFTER`:** keep it above 3600. If it is shorter, a long job (sending a large batch, or a slow notification query) is handed to a second worker while the first is still running, and its e-mails can go out twice.

## 9. Scheduler (cron)

```bash
sudo crontab -u www-data -e
```

```
* * * * * cd /var/www/massmess && php artisan schedule:run >> /dev/null 2>&1
```

Check it with `php artisan schedule:list`. It should show `notifications:dispatch-due` every minute and `model:prune` daily. Run only one scheduler for the whole installation, even with several servers.

## 10. Check the installation

1. `https://massmess.example.com/up` returns **200**.
2. Sign in at `/admin` with the admin user.
3. **Settings → SMTP Configurations:** add one and send a small test batch to yourself.
4. **Settings → Database Connections:** add the Oracle connection and press *Test connection*.
5. **Scheduled Notifications:** create one on a short schedule, then use *Run now*. A run should appear with status *Completed* and the e-mail should arrive.
6. `sudo supervisorctl status` shows the workers as RUNNING, and `storage/logs/` has no errors.

### Troubleshooting: a notification is scheduled but never runs

Run this on the server, in the app folder:

```bash
php artisan notifications:diagnose
```

It shows when the scheduler last ran, how many jobs are waiting in the queue, each notification's next run, and recent failed jobs, and it names what is missing. The *Scheduled Notifications* page shows the same warnings in red. Common causes:

| Symptom in the output | Cause | Fix |
|---|---|---|
| *Scheduler last ran: never* or minutes ago; notification *overdue* | No cron entry, or cron runs as a user that cannot write `storage/` | Step 9. Check `grep CRON /var/log/syslog`. |
| Jobs waiting, oldest several minutes old | No queue worker | Step 8. Check `sudo supervisorctl status`. |
| Failed jobs with `Class ... not found` or old errors | The worker runs code from before the deploy | `php artisan queue:restart` |
| *paused: activate it to run* | New notifications start inactive, or it was paused after repeated failures | Switch *Active* on in the notification. |
| Run listed as *Failed* with an oci8 / ORA- error | Oracle client or connection problem | Section 2, and *Test connection* in the panel. |

## 11. Deploying updates

```bash
cd /var/www/massmess
php artisan down --retry=30
git pull
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan optimize
php artisan filament:optimize
sudo systemctl reload php8.4-fpm   # clears OPcache
php artisan queue:restart          # workers finish their current job, then restart with the new code
php artisan up
```

Back up the database before running migrations.

## 12. Backups and maintenance

Back up daily and test a restore now and then:
- **The MySQL database:** `mysqldump --single-transaction massmess | gzip > massmess-$(date +%F).sql.gz`.
- **`storage/app/private`:** uploaded CSV files, attachments and generated PDFs.
- **`.env`:** above all, `APP_KEY`.

Maintenance:
- **Logs:** `LOG_STACK=daily` keeps 14 days of `storage/logs/laravel-*.log`.
- **Old runs:** scheduled-notification runs and their e-mails are deleted after `NOTIFICATIONS_RETENTION_DAYS` (30). Batch e-mails are not pruned automatically.
- **Failed jobs:** list them with `php artisan queue:failed`, retry with `php artisan queue:retry all`.
- **Security updates:** run `composer audit` regularly and apply updates through the deploy steps above.

## Security checklist

- `APP_DEBUG=false` and `APP_ENV=production`.
- HTTPS only, with `SESSION_SECURE_COOKIE=true`.
- `PANEL_ALLOWED_EMAIL_DOMAINS` set to your organization's domains.
- `EXTERNAL_DB_ALLOWED_HOSTS` and `PDF_ALLOWED_REMOTE_HOSTS` set, so users cannot make the server connect to arbitrary internal machines.
- A read-only Oracle account for notification queries, with access only to the views they need.
- The firewall allows only 80/443 inbound (and SSH from admin addresses).
- MySQL listens on localhost only.
- `.env` is `chmod 640`; `storage` and `bootstrap/cache` are the only folders the web server can write to.
- If query data must not leave your network, leave `GEMINI_API_KEY` empty or set `NOTIFICATIONS_AI_SAMPLE_ROWS=0`.

See `docs/SECURITY.md` for the full review.

## Docker variant

`docker-compose.yml` runs `app` (PHP-FPM), `nginx`, `queue`, `scheduler` and `db` (MySQL):

```bash
cp .env.example .env        # set the values from step 5, plus DB_ROOT_PASSWORD
docker compose up -d --build
docker compose exec app php artisan key:generate   # first time only, then restart: docker compose up -d
docker compose exec app php artisan make:filament-user
docker compose exec app php artisan user:admin you@example.com
```

For production, also:
- **HTTPS:** put a TLS-terminating reverse proxy in front of the `nginx` service (port 8000), and add `trustProxies` as in step 7.
- **oci8:** the image does not include Oracle Instant Client or oci8. Add the steps from [Oracle Instant Client and oci8](#oracle-instant-client-and-oci8) to the `Dockerfile` (as root, before `USER www-data`) if you use Oracle notifications. With PHP 8.5 images, check that an oci8 release supports 8.5, or build with `--build-arg PHP_VERSION=8.4`.
- **Volumes:** back up the `dbdata` and `storage` volumes.
- **Shutdown:** give `queue` a long stop grace period (`stop_grace_period: 1h`) so deploys don't kill a running send.

## Windows Server

This works, but Linux is simpler to operate.
- **PHP:** use the **NTS** build behind IIS (FastCGI). Behind Apache, use the TS build. The `php_oci8_19.dll` must match that PHP build's thread safety and architecture.
- **Instant Client:** put Instant Client 19+ on the system `PATH`.
- **Certificates:** set `curl.cainfo` and `openssl.cafile` in `php.ini` to a CA bundle (https://curl.se/ca/cacert.pem), or HTTPS calls (Gemini) fail with "cURL error 60".
- **Queue worker:** run `php artisan queue:work --tries=3 --max-time=3600` as a Windows service with [NSSM](https://nssm.cc/), set to restart on exit.
- **Scheduler:** create a Task Scheduler task that runs `php artisan schedule:run` in the app folder every minute, whether or not a user is logged on.

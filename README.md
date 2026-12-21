# MassMess - A Mass Emailing Web Application

A web application built with Laravel and Filament for sending personalized mass emails with custom attachments.

## Features

- **CSV Data Import**: Upload CSV files containing recipient data and use them in your emails
- **Dynamic Content**: Personalize emails using data columns from your CSV
- **Conditional Content**: Include conditional sections in your emails based on column values
- **Rich Text Editor**: Create professional-looking emails with a WYSIWYG editor
- **Personalized Attachments**: Generate custom attachments for each recipient
- **Static Attachments**: Include the same attachments for all recipients
- **Custom SMTP Configuration**: Configure your own SMTP settings for sending emails
- **Multiple Sender Addresses**: Send emails from different addresses
- **Batch Processing**: Create batches to manage and track your email campaigns
- **Scheduled Notifications**: Query an external database (Oracle for now) on a schedule and e-mail the results: one e-mail per row, one digest per recipient, or grouped details such as purchase orders with their lines. The message can be written by AI (Google Gemini) from your instructions and the query results. See [docs/SCHEDULED_NOTIFICATIONS.md](docs/SCHEDULED_NOTIFICATIONS.md)

## Requirements

- PHP 8.4 or newer (8.5 recommended) with the `intl`, `gd`, `mbstring`, `zip` and PDO extensions
- Laravel 13, Filament 5 (installed by Composer)
- Composer 2
- MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ or SQLite
- Node.js & NPM (only to build the welcome page assets)
- For scheduled notifications from Oracle: the PHP `oci8` extension and Oracle Instant Client (see [docs/SCHEDULED_NOTIFICATIONS.md](docs/SCHEDULED_NOTIFICATIONS.md#oracle-the-oci8-extension))

## Installation

For a production server (Nginx, Supervisor, cron, HTTPS, Oracle client, backups), follow [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md). The steps below are for a local setup.

```bash
# Clone the repository
git clone https://github.com/thamzayev/mass-mess.git
cd mass-mess

# Install PHP dependencies (add --no-dev in production)
composer install

# Copy environment file and generate the application key
cp .env.example .env
php artisan key:generate

# Configure your database in .env, e.g.
# DB_CONNECTION=mysql
# DB_HOST=127.0.0.1
# DB_PORT=3306
# DB_DATABASE=massmess
# DB_USERNAME=massmess
# DB_PASSWORD=...

# Run migrations
php artisan migrate

# Create a user, then make them an administrator (admins manage other users)
php artisan make:filament-user
php artisan user:admin you@example.com

# Start the server
php artisan serve

# Start the background worker. It generates and sends the emails.
php artisan queue:work

# Start the scheduler. It starts scheduled notifications when they are due.
php artisan schedule:work
```

Only users whose e-mail domain is listed in `PANEL_ALLOWED_EMAIL_DOMAINS`, and administrators, can sign in.

### Docker

```bash
cp .env.example .env        # set APP_KEY, DB_PASSWORD and DB_ROOT_PASSWORD
docker compose up -d --build
docker compose exec app php artisan make:filament-user
docker compose exec app php artisan user:admin you@example.com
```

The app is served at http://localhost:8000. The image uses PHP 8.5; build with `--build-arg PHP_VERSION=8.6` to try another version.

### Running the tests

```bash
php artisan test
composer audit
```

The same checks run in GitHub Actions on PHP 8.4 and 8.5 (`.github/workflows/tests.yml`).

## Usage

### Setting Up

1. **Login to the admin panel** at `http://your-app-url/admin`
2. **Configure SMTP Settings**: Add your SMTP connection details to send emails

### Creating an Email Campaign

1. **Create a Batch**: Go to the Batch section and create a new email batch
2. **Upload CSV**: Navigate to the CSV Import section and upload your data file
3. **Configure Recipients**: 
   - Set "To" email addresses using a column from your CSV
   - Optionally set "CC" and "BCC" recipients
4. **Compose Email**: Use the rich text editor to compose your email content
   - Use `[[column_name]]` to insert dynamic content from your CSV
   - Use conditional statements for personalized content:
     ```
     [[IF column_name=='Yes']] 
       This content will only appear if the column value is 'Yes'
     [[ENDIF]]
     ```
   - Supported conditions: `==` (equals), `!=` (not equals)
   - Values from the CSV are HTML-escaped in the body and PDF attachments, so put formatting in the template, not in the CSV
5. **Add Attachments**: 
   - Static attachments: Upload files that will be sent to all recipients
   - Dynamic attachments: Create templates with `[[column_name]]` placeholders (Header and footer will be added to each page of the file.)
6. **Generate and Send**: Click on "Generate Emails" to create individual emails and send them

### Example

If your CSV contains columns like `name`, `email`, and `subscription_type`, you can create an email like:

```
Hello [[name]],

Thank you for your interest in our services.

[[IF subscription_type=='Premium']]
As a premium subscriber, you have access to all of our features.
Please find attached your premium resource pack.
[[ENDIF]]

[[IF subscription_type!='Premium']]
Consider upgrading to our premium plan for additional benefits.
[[ENDIF]]

Best regards,
Your Company
```

## Batch Management

- **Create**: Set up a new email campaign
- **Generate**: Process the batch to create individual emails
- **Send**: Send all generated emails

## Configuration

### Environment Variables

Configure the following in your `.env` file:

```
# Application Settings
APP_NAME="Mass Mess"
APP_ENV=production
APP_DEBUG=false

# Queue (required for generating and sending)
QUEUE_CONNECTION=database

# Who may sign in to /admin (comma-separated domains; admins can always sign in)
PANEL_ALLOWED_EMAIL_DOMAINS=example.com

# Open/click tracking (global switch; each batch also has its own toggle)
EMAIL_TRACKING_ENABLED=false

# Upload limits (KB)
UPLOAD_CSV_MAX_KB=10240
UPLOAD_ATTACHMENT_MAX_KB=10240

# Hosts PDF templates may load images/fonts from (strongly recommended in production)
PDF_ALLOWED_REMOTE_HOSTS=example.com,cdn.example.com
PDF_VERIFY_SSL=true

# Scheduled notifications (see docs/SCHEDULED_NOTIFICATIONS.md)
EXTERNAL_DB_ALLOWED_HOSTS=erp-db.example.com
NOTIFICATIONS_MAX_ROWS=5000
# "Generate with AI" for notification messages (Google Gemini)
GEMINI_API_KEY=
GEMINI_MODEL=gemini-2.5-flash
```

All application-specific settings are in `config/massmess.php`.

### Custom SMTP Settings

Users can configure their own SMTP settings through the application interface, including:

- SMTP Host
- SMTP Port
- SMTP Username
- SMTP Password (stored encrypted, never shown again after saving)
- Encryption Type (TLS = STARTTLS required, SSL = implicit TLS)
- From Email Address
- From Name

## Roadmap
 - Email tracking
 - Reporting
 ...

## Security

- Every record is owned by a user, and policies (`app/Policies`) stop users from seeing or changing other users' batches, e-mails, SMTP configurations and tracking data. Only administrators can manage users.
- CSV values are HTML-escaped when inserted into e-mail bodies and PDF templates.
- SMTP passwords are encrypted in the database and never sent back to the browser.
- Attachments can only be downloaded by the owner of the e-mail, after signing in.
- Tracking links are signed, so they cannot be used as an open redirect or to forge events, and they are rate-limited.
- External database passwords are encrypted like SMTP passwords. Scheduled notification queries are limited to a single SELECT, run in a read-only transaction, and can be restricted to known hosts with `EXTERNAL_DB_ALLOWED_HOSTS`.

See [docs/SECURITY.md](docs/SECURITY.md) for the full security review and open recommendations, and [docs/UPGRADE.md](docs/UPGRADE.md) for the Laravel 13 / Filament 5 upgrade notes.

## License

This project is licensed under the MIT License - see the LICENSE file for details.

## Contributing

1. Fork the repository
2. Create a new branch (`git checkout -b feature/amazing-feature`)
3. Make your changes
4. Commit your changes (`git commit -m 'Add some amazing feature'`)
5. Push to the branch (`git push origin feature/amazing-feature`)
6. Open a Pull Request

## Support

For support, please open an issue in the GitHub repository or contact the development team.

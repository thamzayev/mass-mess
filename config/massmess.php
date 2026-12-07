<?php

use App\Services\ExternalDatabase\Drivers\OracleDriver;

/*
|--------------------------------------------------------------------------
| Mass Mess application settings
|--------------------------------------------------------------------------
|
| Settings specific to this application, mainly security. Each one can be
| set from the environment. See docs/SECURITY.md for details.
|
*/

return [

    /*
     | Comma-separated list of e-mail domains whose users may sign in to the
     | admin panel (for example "example.com,example.org"). Users flagged as
     | admins (users.is_admin) can always sign in. An empty value lets every
     | registered user sign in.
     */
    'panel_allowed_email_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('PANEL_ALLOWED_EMAIL_DOMAINS', 'ada.edu.az'))
    ))),

    'uploads' => [
        // Maximum size of an uploaded recipient CSV file, in kilobytes.
        'csv_max_kb' => (int) env('UPLOAD_CSV_MAX_KB', 10240),

        // Maximum size of each static attachment, in kilobytes.
        'attachment_max_kb' => (int) env('UPLOAD_ATTACHMENT_MAX_KB', 10240),
    ],

    'pdf' => [
        /*
         | Hosts Dompdf may fetch remote resources (images, fonts, CSS) from,
         | comma-separated, e.g. "example.com,cdn.example.com". When empty,
         | any host can be fetched. Restrict this in production to limit
         | server-side request forgery (SSRF) through PDF templates.
         */
        'allowed_remote_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PDF_ALLOWED_REMOTE_HOSTS', ''))
        ))),

        // Set to false to allow remote resources with invalid TLS
        // certificates (development only).
        'verify_ssl' => (bool) env('PDF_VERIFY_SSL', true),
    ],

    /*
     | External databases that scheduled notifications read from.
     | See docs/SCHEDULED_NOTIFICATIONS.md.
     */
    'external_databases' => [
        // Driver key => class implementing App\Services\ExternalDatabase\ExternalDatabaseDriver.
        'drivers' => [
            'oracle' => OracleDriver::class,
        ],

        /*
         | Hosts that external database connections may point to, comma-separated.
         | When empty, any host is allowed. Set this in production so users
         | cannot make the server connect to arbitrary internal machines.
         */
        'allowed_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('EXTERNAL_DB_ALLOWED_HOSTS', ''))
        ))),

        // Seconds a connection attempt or a query may take.
        'query_timeout' => (int) env('EXTERNAL_DB_QUERY_TIMEOUT', 60),
    ],

    'scheduled_notifications' => [
        // A run fails (and sends nothing) when its query returns more rows than this.
        'max_rows' => (int) env('NOTIFICATIONS_MAX_ROWS', 5000),

        // Rows fetched for the data preview and the e-mail preview in the form.
        'preview_rows' => (int) env('NOTIFICATIONS_PREVIEW_ROWS', 200),

        // Rows of query results sent to the AI (Gemini) as examples when it writes a
        // message. 0 sends column names only.
        'ai_sample_rows' => (int) env('NOTIFICATIONS_AI_SAMPLE_ROWS', 20),

        // Runs, and the e-mails they produced, are deleted after this many days.
        'retention_days' => (int) env('NOTIFICATIONS_RETENTION_DAYS', 30),

        // A notification is paused after this many failed runs in a row (0 = never).
        'pause_after_failures' => (int) env('NOTIFICATIONS_PAUSE_AFTER_FAILURES', 10),
    ],

];

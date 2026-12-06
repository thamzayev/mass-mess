<?php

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

];

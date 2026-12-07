# Scheduled notifications

Scheduled notifications send e-mails built from data in an external database, on a schedule: every few minutes, hourly, daily, weekly, monthly or with a cron expression.

Typical uses:

- **Simple notice, one e-mail per record:** "Document 123 is waiting for your approval."
- **Digest, one e-mail per person:** "You have 4 documents in your approval queue" with a list.
- **Grouped details:** several purchase orders in one e-mail, each with its header (PO number, vendor, total) and a table of its lines.

The first supported database is **Oracle**. Others can be added as drivers (see [Adding a database type](#adding-a-database-type)).

## How it works

1. **Database connection** (*Settings → Database Connections*): host, port, service name or SID (or a connect string / TNS alias), user name and password. The password is stored encrypted and never sent back to the browser. *Test connection* checks it.
2. **Scheduled notification** (*Automation → Scheduled Notifications*). The create page is a four-step wizard:
   1. **Data:** the connection and a `SELECT` query. *Run & preview* shows the first rows.
   2. **Recipients:** one e-mail per row, or one e-mail per recipient with all their rows; To/CC/BCC (columns such as `[[ APPROVER_EMAIL ]]` or fixed addresses); optional grouping column; optional "send each record only once" column.
   3. **Message:** SMTP configuration, subject and body. *Generate with AI* asks Google Gemini to write the subject and message from your instructions and the query results (see [AI message generation](#ai-message-generation)); *Preview e-mails* shows exactly what would be sent; *Send me a test* sends the first e-mail to you only.
   4. **Schedule:** frequency, optional active hours and weekdays-only, timezone, and the *Active* switch. The next five run times are shown.
3. Every minute the scheduler queues the notifications that are due. A queue worker runs the query, builds the e-mails and sends them in the background.
4. The notification's page lists each **run** (status, rows, e-mails, sent, failed, error) and each **e-mail** (status, error, body). Failed e-mails can be resent one by one.

New notifications are **inactive**: preview and send yourself a test, then activate. *Run now* runs a notification immediately, active or not.

## Writing the query

- One `SELECT` (or `WITH ... SELECT`) statement. A trailing `;` or `/` is ignored. Anything else (`INSERT`, `UPDATE`, PL/SQL blocks, several statements, `FOR UPDATE`) is refused.
- The query runs in a read-only transaction (`SET TRANSACTION READ ONLY`). Still, **use a database account that can only read** what it needs.
- Each row is one record. Column names (or aliases) become placeholders: `SELECT doc_no, approver_email AS email ...` gives `[[ DOC_NO ]]` and `[[ EMAIL ]]`. Names are not case-sensitive in templates.
- Dates and timestamps come as `2026-12-31 14:05:00`, numbers with a dot as decimal separator. Use `TO_CHAR` for other formats, e.g. `TO_CHAR(po_date, 'DD.MM.YYYY') AS po_date`.
- A run fails, and sends nothing, if the query returns more than `NOTIFICATIONS_MAX_ROWS` rows (5000 by default).

### Only new records: `:last_run_at` and `:run_at`

Two bind variables are available:

| Variable | Value |
|---|---|
| `:run_at` | the time of the current run |
| `:last_run_at` | the time the previous successful run started; before the first run, the previous scheduled time (so the first run covers one interval) |

Both are in the notification's timezone, as `YYYY-MM-DD HH24:MI:SS`, and compare directly with `DATE` and `TIMESTAMP` columns:

```sql
SELECT d.doc_id, d.doc_no, d.title, u.email AS approver_email
FROM   approval_queue d
JOIN   users u ON u.user_id = d.approver_id
WHERE  d.entered_queue_at >  :last_run_at
AND    d.entered_queue_at <= :run_at
```

Set the notification's timezone to the one the database stores its times in.

### Or: send each record only once

Instead of a time window, pick a **"Send each record only once, by"** column (for example `DOC_ID`). Rows whose value was already e-mailed are skipped in later runs; a record whose e-mail failed is sent again. Leave it empty for reminders that should repeat while a record stays in the query ("You still have 3 documents waiting").

## Recipients and e-mails

**One e-mail per row** sends one e-mail for each row.

**One e-mail per recipient** puts all rows with the same To, CC and BCC into one e-mail. Combined with **Group rows inside the e-mail by**, the rows are split into sections, e.g. one per `PO_NUMBER`.

To, CC and BCC accept columns and fixed addresses, separated by commas: `[[ APPROVER_EMAIL ]], purchasing@example.com`. An e-mail whose address is empty or invalid is recorded as failed with the reason, and the others are still sent.

## Template syntax

On top of the placeholders and conditions used in CSV batches:

| Syntax | Meaning |
|---|---|
| `[[ COLUMN ]]` | A column's value. Outside a `ROWS` block it is the first row's value: use it for values that are the same for the whole e-mail (or group), such as the recipient's name or the PO number. |
| `[[ TABLE ]]` / `[[ TABLE COL_A, COL_B ]]` | A ready-made HTML table of the rows in scope, with all or the listed columns. |
| `[[ ROWS ]] ... [[ ENDROWS ]]` | Repeated once per row in scope. In a table, put `[[ ROWS ]]` in the first cell and `[[ ENDROWS ]]` in the last cell of a row to repeat the whole table row. |
| `[[ GROUPS ]] ... [[ ENDGROUPS ]]` | Repeated once per group. Inside, `ROWS` and `TABLE` cover that group's rows only. |
| `[[ IF COLUMN ]] ... [[ ENDIF ]]`, `[[ IF COLUMN == 'X' ]]`, `!=`, numbers | Conditional content. |
| `[[ _row_count ]]`, `[[ _group_count ]]` | Rows in scope (e-mail or group); groups in the e-mail. |
| `[[ _row_number ]]`, `[[ _group_number ]]`, `[[ _run_date ]]` | Position inside a block (from 1); date and time of the run. |

Values from the database are HTML-escaped in the body. *Generate with AI* is the quickest start: describe the e-mail and it writes a template like the one below in this syntax.

### Example: purchase orders with lines, one e-mail per approver

Query, one row per PO line:

```sql
SELECT u.email          AS approver_email,
       u.first_name     AS approver,
       h.po_number,
       v.vendor_name    AS vendor,
       TO_CHAR(h.po_date, 'DD.MM.YYYY') AS po_date,
       h.total_amount   AS po_total,
       l.line_no,
       l.item_description AS item,
       l.quantity,
       l.unit_price
FROM   po_headers h
JOIN   po_lines   l ON l.po_id = h.po_id
JOIN   vendors    v ON v.vendor_id = h.vendor_id
JOIN   users      u ON u.user_id = h.current_approver_id
WHERE  h.status = 'PENDING_APPROVAL'
ORDER  BY u.email, h.po_number, l.line_no
```

Recipients: *One e-mail per recipient*, To `[[ APPROVER_EMAIL ]]`, group by `PO_NUMBER`.

Subject: `[[ APPROVER ]], [[ _group_count ]] purchase order(s) await your approval`

Body (as the editor shows it):

```html
<p>Hello [[ APPROVER ]],</p>
<p>The following purchase orders are waiting for your approval:</p>
<p>[[ GROUPS ]]</p>
<h3>PO [[ PO_NUMBER ]] - [[ VENDOR ]] ([[ PO_DATE ]]), total [[ PO_TOTAL ]]</h3>
<table>
  <tr><th>Line</th><th>Item</th><th>Qty</th><th>Unit price</th></tr>
  <tr><td>[[ ROWS ]][[ LINE_NO ]]</td><td>[[ ITEM ]]</td><td>[[ QUANTITY ]]</td><td>[[ UNIT_PRICE ]][[ ENDROWS ]]</td></tr>
</table>
<p>[[ ENDGROUPS ]]</p>
```

or, shorter, with `[[ TABLE LINE_NO, ITEM, QUANTITY, UNIT_PRICE ]]` in place of the table.

## AI message generation

*Generate with AI* (next to the Message field) opens a box for instructions, such as "one block per purchase order with vendor and total, then a table of its lines, formal tone, in Azerbaijani". The app runs the query preview, then sends Google Gemini:

- your instructions;
- the mode (per row / per recipient), the group-by column, and the column names;
- which columns hold the addresses, so they are left out of the message;
- up to `NOTIFICATIONS_AI_SAMPLE_ROWS` rows (default 20) of query results, values cut to 200 characters, unless *Send sample rows to Gemini* is turned off;
- the current subject and message, only when *Revise the current message* is on.

Gemini returns a **template** with `[[ ... ]]` placeholders, not finished e-mails: each recipient's data is still filled in by this app when the notification runs, and nothing is sent to Gemini at run time. The result replaces the subject and message. Scripts and event handlers are removed. A warning lists placeholders that are not query columns, so check the result with *Preview e-mails* before activating.

Setup: create a key at https://aistudio.google.com/apikey and set `GEMINI_API_KEY` (and optionally `GEMINI_MODEL`) in `.env`. Each user can generate 10 times a minute.

## Statuses

A **run** is *Running* while it queries and builds e-mails, *Sending* while e-mails are in the queue, then *Completed*, *Completed with errors* (some e-mails failed), *Failed* (nothing sent: connection or query error, too many rows, or every e-mail failed) or *Nothing to send*.

When a run fails, the owner gets a notification in the panel (on the first failure in a row). After `NOTIFICATIONS_PAUSE_AFTER_FAILURES` failures in a row (10 by default) the notification is paused, and the owner is told.

Runs and their e-mails are deleted after `NOTIFICATIONS_RETENTION_DAYS` days (30 by default). Records already e-mailed stay remembered for "send each record only once".

If the scheduler was down, missed runs are not caught up: the notification runs once, then continues on schedule. Two runs of the same notification never overlap.

## Server setup

Two background processes are needed, besides the web server:

```bash
php artisan queue:work      # runs queries and sends e-mails
php artisan schedule:work   # every minute, queues the notifications that are due
```

In production, run `queue:work` under a process manager (systemd, Supervisor) and either `schedule:work` the same way or a cron entry:

```
* * * * * cd /path/to/mass-mess && php artisan schedule:run >> /dev/null 2>&1
```

With Docker, `docker compose up` starts a `scheduler` service next to `queue`.

### Oracle: the oci8 extension

Oracle is reached through PHP's **oci8** extension and **Oracle Instant Client**. Without them, the connection test and every run fail with "The PHP oci8 extension is not installed on this server"; everything else keeps working.

- **Linux:** install Instant Client (Basic or Basic Light, plus SDK) from Oracle, then `pecl install oci8` with the version that matches your PHP (`oci8-3.4.x` for PHP 8.4), answering `instantclient,/path/to/instantclient`, and enable `extension=oci8` in php.ini. The worker that runs `queue:work` needs it; the web server needs it for *Test connection* and the previews.
- **Windows (XAMPP):** download Instant Client (64-bit, Basic) and add its folder to `PATH`; download the `php_oci8` DLL matching your PHP version, thread safety and architecture from the PECL page into `ext\`, and add `extension=oci8_19` (or the name of the DLL) to `php.ini`.
- **Docker:** the image does not include Instant Client. Extend the Dockerfile with the steps above for Linux.

Check with `php -m | grep oci8`.

### Settings (`.env`)

| Variable | Default | Meaning |
|---|---|---|
| `EXTERNAL_DB_ALLOWED_HOSTS` | *(any)* | Comma-separated hosts connections may point to. Set it in production so users cannot make the server connect to arbitrary internal machines. Applies to host names in connect strings too (TNS aliases come from the server's own `tnsnames.ora`). |
| `EXTERNAL_DB_QUERY_TIMEOUT` | 60 | Seconds allowed to connect and to run a query. The query limit needs Oracle Instant Client 18 or newer; with an older client only the connect limit applies. |
| `NOTIFICATIONS_MAX_ROWS` | 5000 | A run fails above this many rows. |
| `NOTIFICATIONS_PREVIEW_ROWS` | 200 | Rows used by the e-mail preview and the test e-mail. |
| `NOTIFICATIONS_AI_SAMPLE_ROWS` | 20 | Rows of query results sent to Gemini as examples by *Generate with AI* (0 = column names only). |
| `GEMINI_API_KEY` | *(empty)* | Google Gemini API key for *Generate with AI*. Without it the button shows a setup message. |
| `GEMINI_MODEL` | gemini-2.5-flash | Gemini model used. |
| `NOTIFICATIONS_RETENTION_DAYS` | 30 | Days runs and their e-mails are kept. |
| `NOTIFICATIONS_PAUSE_AFTER_FAILURES` | 10 | Failed runs in a row before a notification is paused (0 = never). |

## Security notes

- Database connections, notifications, runs and e-mails are visible to their owner only (policies in `app/Policies`). A notification can only use its owner's connection and SMTP configuration; this is checked when saving and again on every run.
- Passwords are encrypted at rest and hidden from serialization and queue payloads.
- Queries are restricted to a single `SELECT` and run read-only; database values are HTML-escaped in e-mail bodies, and values that look like placeholders are not evaluated.
- Previews render e-mail bodies in a sandboxed iframe.
- *Generate with AI* sends column names and up to `NOTIFICATIONS_AI_SAMPLE_ROWS` sample rows to Google. Set it to 0, or leave `GEMINI_API_KEY` empty, if query data must not leave your network.

## Adding a database type

1. Write a class implementing `App\Services\ExternalDatabase\ExternalDatabaseDriver` (`test()` and `select()`), like `Drivers\OracleDriver`. Open a new connection per call, run the query read-only, return column names and rows as strings.
2. Register it in `config/massmess.php` under `external_databases.drivers`, and give it a label in `DatabaseConnection::DRIVER_LABELS`.
3. If it needs other connection fields, add them to the form in `DatabaseConnectionResource` (driver-specific values go in the `options` JSON column).

Bind variables are passed by name (`run_at`, `last_run_at`); SQL checks and the host allow-list are applied before the driver is called.

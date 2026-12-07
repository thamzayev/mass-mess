<?php

namespace App\Services\Notifications;

use App\Models\ScheduledNotification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks Google Gemini to write a notification's subject and message from the user's
 * instructions and the query results, in this app's template syntax.
 *
 * Only column names and a few sample rows (values shortened) are sent; the model
 * returns a template with placeholders, never final e-mails, so every recipient's
 * data is still filled in locally by NotificationTemplateRenderer.
 */
class AiTemplateGenerator
{
    /** Longest sample value sent to the model. */
    private const MAX_VALUE_LENGTH = 200;

    /** Placeholders the renderer provides besides the query columns. */
    private const BUILT_INS = ['_row_count', '_group_count', '_row_number', '_group_number', '_run_date'];

    /** Template keywords, which are not column placeholders. */
    private const KEYWORDS = ['ROWS', 'ENDROWS', 'GROUPS', 'ENDGROUPS', 'TABLE', 'IF', 'ENDIF'];

    public function __construct(private readonly NotificationTemplateRenderer $renderer) {}

    public static function isConfigured(): bool
    {
        return filled(config('services.gemini.key'));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $sampleRows  query results; only the first few are sent
     * @param  list<string>  $addressColumns  columns used for To/CC/BCC, not to be shown in the message
     * @param  array{subject?: ?string, body?: ?string}|null  $current  the current template, to be revised instead of replaced
     * @return array{subject: string, body: string, warnings: list<string>}
     *
     * @throws AiTemplateException
     */
    public function generate(
        string $instructions,
        array $columns,
        array $sampleRows,
        string $mode,
        ?string $groupBy,
        array $addressColumns = [],
        ?array $current = null,
    ): array {
        if (! self::isConfigured()) {
            throw new AiTemplateException('AI generation is not set up: add GEMINI_API_KEY to the .env file.');
        }

        $response = $this->request($this->systemInstruction(), $this->userMessage(
            $instructions, $columns, $sampleRows, $mode, $groupBy, $addressColumns, $current,
        ));

        $subject = trim(strip_tags((string) ($response['subject'] ?? '')));
        $body = $this->sanitize((string) ($response['body'] ?? ''));

        if ($subject === '' || trim(strip_tags($body, '<table><img>')) === '') {
            throw new AiTemplateException('Gemini returned an empty message. Try again or rephrase the instructions.');
        }

        return [
            'subject' => Str::limit($subject, 990, ''),
            'body' => $body,
            'warnings' => $this->check($subject, $body, $columns, $sampleRows, $groupBy),
        ];
    }

    /**
     * @return array<string, mixed> the decoded JSON object the model returned
     */
    private function request(string $system, string $message): array
    {
        $model = (string) config('services.gemini.model', 'gemini-2.5-flash');
        $url = rtrim((string) config('services.gemini.base_url'), '/').'/models/'.rawurlencode($model).':generateContent';

        try {
            $response = Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
                ->acceptJson()
                ->timeout(max(5, (int) config('services.gemini.timeout', 60)))
                ->post($url, [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $message]]]],
                    'generationConfig' => [
                        'temperature' => 0.4,
                        'responseMimeType' => 'application/json',
                        'responseSchema' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'subject' => ['type' => 'STRING'],
                                'body' => ['type' => 'STRING'],
                            ],
                            'required' => ['subject', 'body'],
                        ],
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new AiTemplateException('Could not reach Gemini: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed()) {
            $detail = $response->json('error.message') ?: Str::limit($response->body(), 300);

            throw new AiTemplateException(match ($response->status()) {
                400, 403 => 'Gemini refused the request: '.$detail.' Check GEMINI_API_KEY and GEMINI_MODEL.',
                429 => 'Gemini rate limit or quota reached. Try again later. ('.$detail.')',
                default => 'Gemini returned an error ('.$response->status().'): '.$detail,
            });
        }

        if ($reason = $response->json('promptFeedback.blockReason')) {
            throw new AiTemplateException("Gemini blocked the request ({$reason}). Rephrase the instructions.");
        }

        $text = collect($response->json('candidates.0.content.parts') ?? [])->pluck('text')->implode('');
        $finish = $response->json('candidates.0.finishReason');

        if ($text === '') {
            throw new AiTemplateException('Gemini returned no answer'.($finish ? " ({$finish})" : '').'. Try again.');
        }

        // Some models wrap JSON in a code fence despite the requested MIME type.
        $text = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', $text);

        try {
            $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new AiTemplateException('Gemini\'s answer was incomplete or not in the expected format'
                .($finish === 'MAX_TOKENS' ? ' (it was too long)' : '').'. Try again.');
        }

        if (! is_array($decoded)) {
            throw new AiTemplateException('Gemini\'s answer was not in the expected format. Try again.');
        }

        return $decoded;
    }

    private function systemInstruction(): string
    {
        return <<<'TXT'
You write e-mail templates for an automated notification system. A database query runs on a schedule; its result rows are merged into your template to produce the e-mails. You never see the final recipients' data: write a TEMPLATE with placeholders, not a filled-in e-mail.

Return JSON: {"subject": "...", "body": "..."}.
- "subject": plain text, one line, may contain placeholders.
- "body": an HTML fragment (no <html>, <head>, <body>, <script>, <style> or external images). Use inline style attributes only, simple layout that works in Outlook and Gmail: <p>, <h2>/<h3>, <strong>, <ul>/<li>, <a>, and <table> with inline borders and padding for lists of records.

Template syntax (the ONLY syntax available; do not invent other tags, filters or functions):
- [[ COLUMN ]] inserts a column value (HTML-escaped). Use only the column names given. Outside a ROWS block it is the value of the first row in scope: use it for values that are the same for the whole e-mail or group (recipient name, PO number, vendor).
- [[ ROWS ]] ... [[ ENDROWS ]] repeats its content once per row in scope. To repeat a table row, put [[ ROWS ]] at the start of the FIRST cell and [[ ENDROWS ]] at the end of the LAST cell of the same <tr>, e.g. <tr><td>[[ ROWS ]][[ ITEM ]]</td><td>[[ QTY ]][[ ENDROWS ]]</td></tr>. The header row stays outside.
- [[ GROUPS ]] ... [[ ENDGROUPS ]] repeats its content once per group (only when a group-by column is given). Inside it, [[ COLUMN ]] gives the group's first-row value and [[ ROWS ]] covers only that group's rows. Put [[ GROUPS ]] and [[ ENDGROUPS ]] each in their own <p> or around whole blocks, never inside a table cell.
- [[ TABLE ]] or [[ TABLE COL_A, COL_B ]] inserts a ready-made table of the rows in scope.
- [[ IF COLUMN ]] ... [[ ENDIF ]] shows content only when the value is not empty; [[ IF COLUMN == 'X' ]] / [[ IF COLUMN != 'X' ]] compares with text or a number. There is no ELSE, and IF blocks must not be nested.
- Built-in values: [[ _row_count ]] (rows in the e-mail, or in the current group), [[ _group_count ]] (groups in the e-mail), [[ _row_number ]] / [[ _group_number ]] (position inside a ROWS / GROUPS block), [[ _run_date ]] (when the notification runs).

How rows become e-mails:
- Mode "per_row": one e-mail per row. Do not use ROWS, GROUPS or TABLE; use [[ COLUMN ]] directly.
- Mode "per_recipient": all rows with the same recipients form one e-mail. List them with ROWS (or TABLE). If a group-by column is given, wrap each group (e.g. each purchase order with its lines) in GROUPS: header values of the group as [[ COLUMN ]] inside GROUPS, line values in a ROWS table inside GROUPS.

Rules:
- Follow the user's instructions about tone, language, content and layout. Write in the language the user writes in unless told otherwise.
- Decide from the sample rows which columns are per-e-mail/per-group values and which vary per line.
- Do not show the address columns (recipient e-mail addresses) unless asked.
- Do not copy sample values into the template as fixed text: always use placeholders for data. Sample data is only there to understand the meaning of the columns.
- Keep it concise and professional. Do not add placeholders for links, names or signatures that are not in the columns; write a neutral sign-off instead.
TXT;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $sampleRows
     * @param  list<string>  $addressColumns
     * @param  array{subject?: ?string, body?: ?string}|null  $current
     */
    private function userMessage(
        string $instructions,
        array $columns,
        array $sampleRows,
        string $mode,
        ?string $groupBy,
        array $addressColumns,
        ?array $current,
    ): string {
        $limit = max(0, (int) config('massmess.scheduled_notifications.ai_sample_rows', 20));
        $samples = array_map(fn (array $row) => array_map(
            fn ($value) => is_string($value) ? Str::limit($value, self::MAX_VALUE_LENGTH) : $value,
            array_intersect_key($row, array_flip($columns)),
        ), array_slice($sampleRows, 0, $limit));

        $parts = [
            'Instructions from the user:',
            trim($instructions),
            '',
            'Mode: '.($mode === ScheduledNotification::MODE_PER_RECIPIENT ? 'per_recipient' : 'per_row'),
            'Group-by column: '.($mode === ScheduledNotification::MODE_PER_RECIPIENT && $groupBy ? $groupBy : '(none)'),
            'Columns: '.implode(', ', $columns),
            'Address columns (do not show): '.($addressColumns === [] ? '(none)' : implode(', ', $addressColumns)),
            '',
            $samples === []
                ? 'Sample rows: none provided; infer the meaning from the column names.'
                : 'Sample rows ('.count($samples).' of '.count($sampleRows).', JSON):'."\n"
                    .json_encode($samples, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE),
        ];

        if ($current !== null && filled($current['body'] ?? null)) {
            $parts[] = '';
            $parts[] = 'Revise this current template according to the instructions, keeping what they do not ask to change:';
            $parts[] = 'Subject: '.($current['subject'] ?? '');
            $parts[] = "Body:\n".$current['body'];
        }

        return implode("\n", $parts);
    }

    /**
     * Removes what an e-mail body must not contain, in case the model ignores the rules.
     */
    private function sanitize(string $body): string
    {
        $body = trim(preg_replace('/^\s*```(?:html)?\s*|\s*```\s*$/', '', $body));
        $body = preg_replace('#<(script|style|iframe|object|embed|form|head|title)\b[^>]*>.*?</\1\s*>#is', '', $body);
        $body = preg_replace('#</?(html|body|meta|link|base|script|iframe|object|embed|form|input|button)\b[^>]*>#i', '', $body);
        $body = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $body);
        $body = preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1="#"', $body);

        return trim($body);
    }

    /**
     * Problems the user should look at: unknown placeholders, or a template that does not render.
     *
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $sampleRows
     * @return list<string>
     */
    private function check(string $subject, string $body, array $columns, array $sampleRows, ?string $groupBy): array
    {
        $known = array_map('strtolower', [...$columns, ...self::BUILT_INS]);
        preg_match_all('/\[\[\s*(?:IF\s+)?([A-Za-z0-9_$#]+)/', $subject.' '.$body, $m);

        $unknown = collect($m[1])
            ->reject(fn (string $name) => in_array(strtoupper($name), self::KEYWORDS, true) || in_array(strtolower($name), $known, true))
            ->unique()
            ->values();

        $warnings = [];

        if ($unknown->isNotEmpty()) {
            $warnings[] = 'Placeholders that are not query columns: '.$unknown->map(fn ($n) => "[[ {$n} ]]")->implode(', ').'.';
        }

        try {
            $this->renderer->render($body, array_slice($sampleRows, 0, 50), $columns, $groupBy);
        } catch (Throwable $e) {
            $warnings[] = 'The message may not render correctly: '.$e->getMessage();
        }

        return $warnings;
    }
}

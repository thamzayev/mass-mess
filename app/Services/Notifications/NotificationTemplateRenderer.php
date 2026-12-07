<?php

namespace App\Services\Notifications;

use App\Services\EmailTemplateService;

/**
 * Renders templates that combine several query rows into one e-mail.
 *
 * On top of the [[ COLUMN ]] and [[ IF ... ]] syntax of EmailTemplateService:
 *
 *   [[ ROWS ]] ... [[ ENDROWS ]]       repeated once per row
 *   [[ GROUPS ]] ... [[ ENDGROUPS ]]   repeated once per group (rows with the same
 *                                      "group by" column value, e.g. one PO);
 *                                      [[ ROWS ]] inside repeats the group's rows
 *   [[ TABLE ]]                        an HTML table of the rows (all columns)
 *   [[ TABLE COL_A, COL_B ]]           the same with chosen columns
 *
 * Outside a ROWS block, [[ COLUMN ]] is the value of the first row in scope
 * (the e-mail, or the group), which suits columns that are the same for all
 * of them: recipient name, PO number, vendor...
 *
 * Built-in values: _row_count (rows in scope), _group_count (groups in the e-mail),
 * _row_number and _group_number (1-based position), plus any extras passed in.
 *
 * WYSIWYG editors move text that sits between table rows out of the table, so a
 * table row whose cells contain both [[ ROWS ]] and [[ ENDROWS ]] is repeated as
 * a whole: <tr><td>[[ ROWS ]][[ ITEM ]]</td><td>[[ QTY ]][[ ENDROWS ]]</td></tr>.
 *
 * Column names are matched without regard to case: [[ po_number ]] = [[ PO_NUMBER ]].
 */
class NotificationTemplateRenderer
{
    private const GROUPS_PATTERN = '/\[\[\s*GROUPS\s*\]\](.*?)\[\[\s*ENDGROUPS\s*\]\]/s';

    private const ROWS_PATTERN = '/\[\[\s*ROWS\s*\]\](.*?)\[\[\s*ENDROWS\s*\]\]/s';

    private const TABLE_PATTERN = '/\[\[\s*TABLE(?:\s+([A-Za-z0-9_$#][A-Za-z0-9_$#,\s]*?))?\s*\]\]/';

    private const CELL_STYLE = 'border:1px solid #d1d5db;padding:6px 8px;';

    private static int $tokenSequence = 0;

    public function __construct(private readonly EmailTemplateService $templates) {}

    /**
     * @param  list<array<string, mixed>>  $rows  the rows that make up the e-mail
     * @param  list<string>  $columns  column names in query order (for [[ TABLE ]])
     * @param  array<string, mixed>  $extra  additional values (e.g. _run_date)
     * @param  bool  $html  true for HTML (values are escaped), false for plain text (subject, addresses)
     */
    public function render(string $template, array $rows, array $columns, ?string $groupBy, array $extra = [], bool $html = true): string
    {
        if ($html) {
            $template = $this->normalizeMarkers($template);
        }

        $groups = self::groupRows($rows, $groupBy);
        $extra['_group_count'] = count($groups);
        $tokens = [];

        $template = preg_replace_callback(self::GROUPS_PATTERN, function (array $m) use ($groups, $columns, $extra, $html, &$tokens) {
            $out = '';
            foreach ($groups as $index => $groupRows) {
                $out .= $this->renderScope($m[1], $groupRows, $columns, ['_group_number' => $index + 1] + $extra, $html);
            }

            return $this->stash($tokens, $out);
        }, $template) ?? $template;

        return strtr($this->renderScope($template, $rows, $columns, $extra, $html), $tokens);
    }

    /**
     * Splits rows into groups by the value of a column, keeping the order of first appearance.
     * Without a column, each row is its own group.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<list<array<string, mixed>>>
     */
    public static function groupRows(array $rows, ?string $column): array
    {
        if ($column === null || $column === '') {
            return array_map(fn (array $row) => [$row], array_values($rows));
        }

        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) self::value($row, $column)][] = $row;
        }

        return array_values($groups);
    }

    /**
     * A row's value for a column, matched without regard to case.
     */
    public static function value(array $row, string $column): mixed
    {
        if (array_key_exists($column, $row)) {
            return $row[$column];
        }

        foreach ($row as $key => $value) {
            if (strcasecmp((string) $key, $column) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Renders ROWS blocks, TABLE tags and placeholders for one scope (the e-mail or a group).
     */
    private function renderScope(string $template, array $rows, array $columns, array $extra, bool $html): string
    {
        $tokens = [];
        $extra['_row_count'] = count($rows);

        $template = preg_replace_callback(self::ROWS_PATTERN, function (array $m) use ($rows, $extra, $html, &$tokens) {
            $out = '';
            foreach (array_values($rows) as $index => $row) {
                $out .= $this->templates->replacePlaceholders($m[1], $this->context($row, ['_row_number' => $index + 1] + $extra), $html);
            }

            return $this->stash($tokens, $out);
        }, $template) ?? $template;

        if ($html) {
            $template = preg_replace_callback(self::TABLE_PATTERN, function (array $m) use ($rows, $columns, &$tokens) {
                $chosen = isset($m[1]) && trim($m[1]) !== ''
                    ? array_values(array_filter(array_map('trim', explode(',', $m[1]))))
                    : $columns;

                return $this->stash($tokens, $this->table($rows, $chosen));
            }, $template) ?? $template;
        }

        $output = $this->templates->replacePlaceholders($template, $this->context($rows[0] ?? [], $extra), $html);

        return strtr($output, $tokens);
    }

    /**
     * Placeholder values: the row's columns (also in lower and upper case) and the extras.
     */
    private function context(array $row, array $extra): array
    {
        $data = [];
        foreach ($row as $key => $value) {
            $value = is_scalar($value) || $value === null ? (string) $value : json_encode($value);
            $data[$key] = $value;
            $data[strtolower((string) $key)] ??= $value;
            $data[strtoupper((string) $key)] ??= $value;
        }

        return array_merge($data, $extra);
    }

    /**
     * Puts rendered output aside, so later placeholder passes do not touch it
     * (a database value that looks like "[[ X ]]" stays as it is).
     */
    private function stash(array &$tokens, string $output): string
    {
        $token = "\u{E000}".(++self::$tokenSequence)."\u{E001}";
        $tokens[$token] = $output;

        return $token;
    }

    /**
     * Unwraps markers that a WYSIWYG editor put in their own paragraph, and turns a
     * table row containing [[ ROWS ]] ... [[ ENDROWS ]] into a repeated row.
     */
    private function normalizeMarkers(string $template): string
    {
        $template = preg_replace(
            '/<p\b[^>]*>(?:\s|&nbsp;)*(\[\[\s*(?:END)?(?:GROUPS|ROWS)\s*\]\])(?:\s|&nbsp;)*<\/p>/i',
            '$1',
            $template
        ) ?? $template;

        return preg_replace(
            '/(<tr\b[^>]*>)((?:(?!<\/tr>).)*?)\[\[\s*ROWS\s*\]\]((?:(?!<\/tr>).)*?)\[\[\s*ENDROWS\s*\]\]((?:(?!<\/tr>).)*?)(<\/tr>)/is',
            '[[ ROWS ]]$1$2$3$4$5[[ ENDROWS ]]',
            $template
        ) ?? $template;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     */
    private function table(array $rows, array $columns): string
    {
        $e = fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:14px;margin:8px 0;"><thead><tr>';
        foreach ($columns as $column) {
            $html .= '<th style="'.self::CELL_STYLE.'background:#f3f4f6;text-align:left;">'.$e(str_replace('_', ' ', $column)).'</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $column) {
                $value = self::value($row, $column);
                $align = is_numeric($value) ? 'text-align:right;' : '';
                $html .= '<td style="'.self::CELL_STYLE.$align.'">'.$e($value).'</td>';
            }
            $html .= '</tr>';
        }

        return $html.'</tbody></table>';
    }
}

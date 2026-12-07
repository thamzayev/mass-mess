<?php

namespace App\Services\Notifications;

use App\Models\ScheduledNotification;

/**
 * Writes a starting e-mail subject and body from the query's columns, so users
 * only adjust the wording instead of learning the template syntax first.
 *
 * The body uses only constructs that survive the WYSIWYG editor: markers in
 * their own paragraph, and [[ ROWS ]] / [[ ENDROWS ]] inside table cells.
 */
class TemplateGenerator
{
    private const TABLE = '<table style="border-collapse:collapse;width:100%;font-size:14px;margin:8px 0;">';

    private const TH = '<th style="border:1px solid #d1d5db;padding:6px 8px;background:#f3f4f6;text-align:left;">';

    private const TD = '<td style="border:1px solid #d1d5db;padding:6px 8px;">';

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $sampleRows  preview rows, used to tell header columns from line columns
     * @param  list<string>  $exclude  columns not to show (e.g. the recipient address)
     * @return array{subject: string, body: string}
     */
    public function generate(array $columns, string $mode, ?string $groupBy, array $sampleRows = [], array $exclude = []): array
    {
        $excluded = array_map('strtolower', $exclude);
        $columns = array_values(array_filter($columns, fn (string $c) => ! in_array(strtolower($c), $excluded, true)));

        if ($columns === []) {
            return [
                'subject' => 'Notification',
                'body' => '<p>Hello,</p><p>Write your message here.</p>',
            ];
        }

        if ($mode !== ScheduledNotification::MODE_PER_RECIPIENT) {
            return $this->perRow($columns);
        }

        if ($groupBy) {
            return $this->grouped($columns, $groupBy, $sampleRows);
        }

        return [
            'subject' => 'You have [[ _row_count ]] new item(s)',
            'body' => '<p>Hello,</p>'
                .'<p>You have [[ _row_count ]] item(s) waiting for you:</p>'
                .$this->rowsTable($columns)
                .$this->footer(),
        ];
    }

    private function perRow(array $columns): array
    {
        $body = '<p>Hello,</p><p>Please find the details below.</p>'.self::TABLE.'<tbody>';
        foreach ($columns as $column) {
            $body .= '<tr>'.self::TH.$this->label($column).'</th>'.self::TD.'[[ '.$column.' ]]</td></tr>';
        }

        return [
            'subject' => $this->label($columns[0]).': [[ '.$columns[0].' ]]',
            'body' => $body.'</tbody></table>'.$this->footer(),
        ];
    }

    private function grouped(array $columns, string $groupBy, array $sampleRows): array
    {
        [$header, $lines] = $this->splitColumns($columns, $groupBy, $sampleRows);
        $groupColumn = $this->match($columns, $groupBy) ?? $groupBy;
        $label = $this->label($groupColumn);

        $body = '<p>Hello,</p>'
            .'<p>You have [[ _group_count ]] item(s) waiting for you.</p>'
            .'<p>[[ GROUPS ]]</p>'
            .'<h3>'.$label.' [[ '.$groupColumn.' ]]</h3>';

        $otherHeader = array_values(array_filter($header, fn ($c) => strcasecmp($c, $groupColumn) !== 0));
        if ($otherHeader !== []) {
            $body .= self::TABLE.'<tbody>';
            foreach ($otherHeader as $column) {
                $body .= '<tr>'.self::TH.$this->label($column).'</th>'.self::TD.'[[ '.$column.' ]]</td></tr>';
            }
            $body .= '</tbody></table>';
        }

        if ($lines !== []) {
            $body .= $this->rowsTable($lines);
        }

        return [
            'subject' => 'You have [[ _group_count ]] '.strtolower($label).'(s) waiting',
            'body' => $body.'<p>[[ ENDGROUPS ]]</p>'.$this->footer(),
        ];
    }

    /**
     * A table with a header row and one repeated row per data row.
     */
    private function rowsTable(array $columns): string
    {
        $html = self::TABLE.'<thead><tr>';
        foreach ($columns as $column) {
            $html .= self::TH.$this->label($column).'</th>';
        }
        $html .= '</tr></thead><tbody><tr>';

        $last = count($columns) - 1;
        foreach ($columns as $i => $column) {
            $html .= self::TD.($i === 0 ? '[[ ROWS ]]' : '').'[[ '.$column.' ]]'.($i === $last ? '[[ ENDROWS ]]' : '').'</td>';
        }

        return $html.'</tr></tbody></table>';
    }

    /**
     * Header columns have one value per group in the sample data (PO number, vendor);
     * the others are line columns (item, quantity). Without sample data, only the
     * group column is a header column.
     *
     * @return array{list<string>, list<string>}
     */
    private function splitColumns(array $columns, string $groupBy, array $sampleRows): array
    {
        $groups = NotificationTemplateRenderer::groupRows($sampleRows, $groupBy);
        $header = [];
        $lines = [];

        foreach ($columns as $column) {
            $isHeader = strcasecmp($column, $groupBy) === 0;

            if (! $isHeader && $groups !== [] && max(array_map('count', $groups)) > 1) {
                $isHeader = true;
                foreach ($groups as $groupRows) {
                    $values = array_unique(array_map(fn ($row) => (string) NotificationTemplateRenderer::value($row, $column), $groupRows));
                    if (count($values) > 1) {
                        $isHeader = false;
                        break;
                    }
                }
            }

            $isHeader ? $header[] = $column : $lines[] = $column;
        }

        return [$header, $lines];
    }

    private function match(array $columns, string $name): ?string
    {
        foreach ($columns as $column) {
            if (strcasecmp($column, $name) === 0) {
                return $column;
            }
        }

        return null;
    }

    private function label(string $column): string
    {
        return htmlspecialchars(ucwords(strtolower(str_replace('_', ' ', $column))), ENT_QUOTES, 'UTF-8');
    }

    private function footer(): string
    {
        return '<p style="color:#6b7280;font-size:12px;">This is an automated message.</p>';
    }
}

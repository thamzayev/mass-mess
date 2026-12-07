<?php

namespace App\Services\Notifications;

use App\Models\ScheduledNotification;

/**
 * Turns query rows into e-mails, following the notification's send mode.
 */
class NotificationComposer
{
    public function __construct(private readonly NotificationTemplateRenderer $renderer) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $extra  additional template values (e.g. _run_date)
     * @return list<EmailDraft>
     */
    public function compose(ScheduledNotification $notification, array $rows, array $columns, array $extra = []): array
    {
        $groupBy = $notification->group_by_column ?: null;
        $drafts = [];

        foreach ($this->split($notification, $rows, $columns, $extra) as $emailRows) {
            $plain = fn (?string $template): string => trim($this->renderer->render((string) $template, $emailRows, $columns, $groupBy, $extra, false));

            $cc = $plain($notification->email_cc);
            $bcc = $plain($notification->email_bcc);

            $drafts[] = new EmailDraft(
                to: $plain($notification->email_to),
                cc: $cc !== '' ? $cc : null,
                bcc: $bcc !== '' ? $bcc : null,
                // Subjects are one line.
                subject: trim(preg_replace('/\s+/', ' ', $plain($notification->email_subject))),
                body: $this->renderer->render((string) $notification->email_body, $emailRows, $columns, $groupBy, $extra, true),
                rows: $emailRows,
            );
        }

        return $drafts;
    }

    /**
     * The rows of each e-mail: one row per e-mail, or all rows with the same recipients.
     *
     * @return list<list<array<string, mixed>>>
     */
    private function split(ScheduledNotification $notification, array $rows, array $columns, array $extra): array
    {
        if (! $notification->isPerRecipient()) {
            return array_map(fn (array $row) => [$row], array_values($rows));
        }

        $emails = [];
        foreach ($rows as $row) {
            $key = implode('|', array_map(
                fn (?string $template) => strtolower(preg_replace('/\s+/', '', $this->renderer->render((string) $template, [$row], $columns, null, $extra, false))),
                [$notification->email_to, $notification->email_cc, $notification->email_bcc],
            ));
            $emails[$key][] = $row;
        }

        return array_values($emails);
    }
}

<?php

namespace App\Services\Mail;

use App\Models\SmtpConfiguration;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Sends one HTML e-mail through a user's SMTP configuration.
 */
class SmtpMailer
{
    /**
     * @param  list<string>  $attachments  paths on the private disk
     */
    public function send(
        SmtpConfiguration $smtpConfig,
        string $to,
        ?string $cc,
        ?string $bcc,
        string $subject,
        string $html,
        array $attachments = [],
    ): void {
        // Laravel picks the scheme from it: "smtps" is implicit TLS ("SSL"); with
        // "smtp", STARTTLS is used when offered, and required when TLS is chosen.
        $mailerName = 'dynamic_smtp_'.$smtpConfig->id;
        $scheme = ($smtpConfig->encryption === 'ssl' || (int) $smtpConfig->port === 465) ? 'smtps' : 'smtp';
        Config::set("mail.mailers.{$mailerName}", [
            'transport' => 'smtp',
            'scheme' => $scheme,
            'host' => $smtpConfig->host,
            'port' => (int) $smtpConfig->port,
            'username' => $smtpConfig->username,
            'password' => $smtpConfig->password,
            'require_tls' => $smtpConfig->encryption === 'tls',
            'timeout' => 60,
            'local_domain' => config('mail.mailers.smtp.local_domain'),
        ]);

        try {
            Mail::mailer($mailerName)->send([], [], function (Message $message) use ($smtpConfig, $to, $cc, $bcc, $subject, $html, $attachments) {
                // Set the sender on the message itself instead of changing the global
                // mail.from config, which would leak into other jobs in the same worker.
                $message->from($smtpConfig->from_address, $smtpConfig->from_name ?: config('app.name'));
                $message->to(self::splitAddresses($to));
                if ($cc) {
                    $message->cc(self::splitAddresses($cc));
                }
                if ($bcc) {
                    $message->bcc(self::splitAddresses($bcc));
                }
                $message->subject($subject);
                $message->html($html);

                foreach ($attachments as $attachmentPath) {
                    if (Storage::disk('private')->exists($attachmentPath)) {
                        $message->attachData(Storage::disk('private')->get($attachmentPath), basename($attachmentPath));
                    } else {
                        Log::warning('SmtpMailer: attachment not found.', ['path' => $attachmentPath]);
                    }
                }
            });
        } finally {
            // Drop the cached mailer so changed SMTP settings are picked up next time
            // and long-running workers do not keep credentials in memory.
            Mail::purge($mailerName);
            Config::set("mail.mailers.{$mailerName}", null);
        }
    }

    /**
     * Splits a comma/semicolon-separated address list, dropping empty entries.
     *
     * @return list<string>
     */
    public static function splitAddresses(string $addresses): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;]/', $addresses) ?: [])));
    }
}

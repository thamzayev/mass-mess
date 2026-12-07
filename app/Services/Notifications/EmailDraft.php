<?php

namespace App\Services\Notifications;

use App\Services\Mail\SmtpMailer;

/**
 * One e-mail composed from query rows, before it is stored.
 */
final class EmailDraft
{
    /**
     * @param  list<array<string, mixed>>  $rows  the rows the e-mail was made from
     */
    public function __construct(
        public readonly string $to,
        public readonly ?string $cc,
        public readonly ?string $bcc,
        public readonly string $subject,
        public readonly string $body,
        public readonly array $rows,
    ) {}

    /**
     * Why the addresses cannot be used, or null when they are fine.
     */
    public function addressError(): ?string
    {
        if (SmtpMailer::splitAddresses($this->to) === []) {
            return 'No recipient: the To field is empty for this data.';
        }

        foreach (['To' => $this->to, 'CC' => $this->cc, 'BCC' => $this->bcc] as $field => $addresses) {
            foreach (SmtpMailer::splitAddresses((string) $addresses) as $address) {
                if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                    return "Invalid {$field} address: \"{$address}\".";
                }
            }
        }

        return null;
    }
}

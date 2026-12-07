<?php

namespace App\Jobs;

use App\Models\Email;
use App\Services\Mail\SmtpMailer;
use Exception;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendQueuedEmailJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120; // Timeout for sending a single email

    public $failOnTimeout = true;

    public $tries = 3; // Retry sending 3 times if it fails

    public $backoff = [60, 120]; // Delay 60s, then 120s between retries

    protected int $emailId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $emailId)
    {
        $this->emailId = $emailId;
    }

    /**
     * Execute the job.
     *
     * @throws Throwable
     */
    public function handle(): void
    {
        // Check if the batch this job belongs to has been cancelled
        if ($this->batch() && $this->batch()->cancelled()) {
            Log::info("SendQueuedEmailJob cancelled for Email ID: {$this->emailId} due to batch cancellation.");

            return;
        }

        $email = Email::with(['email_batch.smtpConfiguration', 'scheduledNotificationRun.scheduledNotification.smtpConfiguration'])
            ->find($this->emailId);

        if (! $email) {
            Log::error('SendQueuedEmailJob: Email record not found.', ['email_id' => $this->emailId]);
            $this->fail(new Exception("Email record not found for ID: {$this->emailId}."));

            return;
        }

        // Only attempt to send if status is 'pending' (or 'failed' when retrying)
        if (! in_array($email->status, ['pending', 'failed'])) {
            Log::info("SendQueuedEmailJob: Email ID {$this->emailId} is not in 'pending' or 'failed' status. Current status: {$email->status}. Skipping.");

            return; // Don't fail the job, just skip if already sent/processed
        }

        $smtpConfig = $email->resolveSmtpConfiguration();

        if (! $smtpConfig) {
            Log::error("SendQueuedEmailJob: SMTP configuration missing for Email ID: {$this->emailId}.", ['email_id' => $this->emailId]);
            $email->update(['status' => 'failed', 'error_message' => 'Batch, notification or SMTP configuration missing.']);
            $this->fail(new Exception("SMTP configuration missing for Email ID: {$this->emailId}."));

            return;
        }

        try {
            app(SmtpMailer::class)->send(
                $smtpConfig,
                $email->to_address,
                $email->cc_address,
                $email->bcc_address,
                $email->subject,
                $email->body,
                $email->attachments ?? [],
            );

            $email->update(['status' => 'sent', 'sent_at' => now(), 'error_message' => null]);
            Log::info('SendQueuedEmailJob: Email sent successfully.', ['email_id' => $this->emailId]);
            $this->refreshRunOfResentEmail($email);
        } catch (Throwable $e) {
            Log::error('SendQueuedEmailJob: Failed to send email.', ['email_id' => $this->emailId, 'error' => $e->getMessage()]);
            $email->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
            $this->refreshRunOfResentEmail($email);
            // Re-throw the exception to mark the job as failed within the batch
            throw $e;
        }
    }

    /**
     * A notification e-mail sent on its own (resent by hand) updates its run's counts;
     * e-mails sent as part of a run's batch are counted when the batch finishes.
     */
    private function refreshRunOfResentEmail(Email $email): void
    {
        if ($email->scheduled_notification_run_id && ! $this->batch()) {
            $email->scheduledNotificationRun?->refreshCounts();
        }
    }

    /**
     * Handle a job failure after all retries.
     */
    public function failed(Throwable $exception): void
    {
        Log::error("SendQueuedEmailJob ultimately failed after retries for Email ID: {$this->emailId}. Error: {$exception->getMessage()}");
        // The status should already be 'failed' from the handle method's catch block,
        // but we can ensure it here just in case.
        $email = Email::find($this->emailId);
        if ($email && $email->status !== 'sent') { // Avoid overwriting if somehow sent on a later try but still failed? Unlikely.
            $email->update(['status' => 'failed', 'error_message' => $exception->getMessage()]);
        }
        // The batch processor will automatically count this as a failed job.
    }
}

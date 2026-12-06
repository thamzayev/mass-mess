<?php

namespace App\Jobs;

use App\Notifications\BatchGenerationCompleted;
use App\Notifications\BatchGenerationFailed;
use App\Models\Email;
use App\Models\EmailBatch;
use App\Services\EmailTemplateService;
use App\Services\PdfGeneratorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateBatchEmailsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 1200;
    public $failOnTimeout = true;

    protected EmailBatch $batch;

    public function __construct(EmailBatch $batch)
    {
        $this->batch = $batch->withoutRelations();
    }

    public function handle(EmailTemplateService $templateService, PdfGeneratorService $pdfService): void
    {
        $batch = EmailBatch::with(['personalizedAttachments', 'user'])->findOrFail($this->batch->id);

        Log::info("Starting email generation for Batch ID: {$batch->id} User ID: {$batch->user_id}");

        if ($batch->status !== 'generating') {
            $batch->update(['status' => 'generating', 'generated_count' => 0, 'failed_count' => 0]);
        } else {
             $batch->update(['generated_count' => 0, 'failed_count' => 0]);
             Email::where('email_batch_id', $batch->id)->delete();
        }

        // data_rows is a JSON array; older batches stored it as a JSON-encoded string.
        $dataRows = $batch->data_rows ?? [];
        if (is_string($dataRows)) {
            $dataRows = json_decode($dataRows, true) ?: [];
        }
        $staticAttachments = $batch->attachment_paths ?? [];
        $personalizedAttachmentsConfig = $batch->personalizedAttachments;
        $totalRows = count($dataRows);
        $generatedCount = 0;
        $failedCount = 0;

        foreach ($dataRows as $index => $row) {
            try {
                $row['_index'] = $index;
                $row['_email_batch_id'] = $batch->id;

                // Plain-text fields: values are inserted as-is.
                $toAddress = trim($templateService->replacePlaceholders($batch->email_to, $row));
                $ccAddress = $batch->email_cc ? $templateService->replacePlaceholders($batch->email_cc, $row) : null;
                $bccAddress = $batch->email_bcc ? $templateService->replacePlaceholders($batch->email_bcc, $row) : null;
                $subject = $templateService->replacePlaceholders($batch->email_subject, $row);

                // HTML body: values are HTML-escaped.
                $body = $templateService->replacePlaceholders($batch->email_body, $row, true);

                if ($batch->tracking_enabled) {
                    $body = $templateService->rewriteLinks($body, $batch->id, $toAddress);
                    $body = $templateService->embedTrackingPixel($body, $batch->id, $toAddress);
                }

                $currentAttachments = [];

                if ($batch->has_personalized_attachments && $personalizedAttachmentsConfig->isNotEmpty()) {
                    foreach ($personalizedAttachmentsConfig as $config) {
                        $compiledFilename = $templateService->replacePlaceholders($config->filename, $row);
                        $safeFilename = preg_replace('/[^A-Za-z0-9\.\-\_]/', '_', $compiledFilename);
                        $safeFilename = ltrim($safeFilename, '.');
                        if (!str_ends_with(strtolower($safeFilename), '.pdf')) {
                            $safeFilename .= '.pdf';
                        }

                        // generateHtmlContent() replaces the placeholders (once, HTML-escaped).
                        $htmlContent = $pdfService->generateHtmlContent(
                            $config->template,
                            $row,
                            $config->header ?? '',
                            $config->footer ?? ''
                        );
                        $pdfContent = $pdfService->generatePdfContent($htmlContent);

                        $pdfPath = "personalized-attachments/batch_{$batch->id}/row_{$index}/{$safeFilename}";

                        Storage::disk('private')->put($pdfPath, $pdfContent);

                        $currentAttachments[] = $pdfPath;
                    }
                }

                $currentAttachments = array_merge($currentAttachments, $staticAttachments);

                Email::create([
                    'email_batch_id' => $batch->id,
                    'user_id' => $batch->user_id,
                    'to_address' => $toAddress,
                    'cc_address' => $ccAddress,
                    'bcc_address' => $bccAddress,
                    'subject' => $subject,
                    'body' => $body,
                    'attachments' => $currentAttachments,
                    'status' => 'pending',
                    'sent_at' => null,
                    'error_message' => null,
                ]);

                $generatedCount++;

            } catch (Throwable $e) {
                $failedCount++;
                // Recipient data is not logged: it is personal data.
                Log::error("Failed to generate email for row {$index} in Batch ID: {$batch->id}. Error: " . $e->getMessage(), [
                    'exception' => $e,
                ]);
                Email::create([
                    'email_batch_id' => $batch->id,
                    'user_id' => $batch->user_id,
                    'to_address' => $templateService->replacePlaceholders($batch->email_to, $row),
                    'subject' => $templateService->replacePlaceholders($batch->email_subject, $row),
                    'body' => 'Error during generation.',
                    'status' => 'failed',
                    'error_message' => 'Generation failed: ' . $e->getMessage(),
                ]);
            }

            if ($index % 10 === 0 || $index === $totalRows - 1) {
                 $batch->update([
                     'generated_count' => $generatedCount,
                     'failed_count' => $failedCount,
                 ]);
            }
        }

        $finalStatus = ($failedCount === 0) ? 'generated' : 'failed';
        if ($generatedCount === 0 && $failedCount > 0) {
            $finalStatus = 'failed';
        }

        $batch->update([
            'status' => $finalStatus,
            'generated_count' => $generatedCount,
            'failed_count' => $failedCount,
        ]);

        Log::info("Finished email generation for Batch ID: {$batch->id}. Generated: {$generatedCount}, Failed: {$failedCount}. Final Status: {$finalStatus}");

        $batch->user->notify(
            new BatchGenerationCompleted($batch, $generatedCount, $failedCount)
        );
    }

    public function failed(Throwable $exception): void
    {
         Log::error("GenerateBatchEmailsJob failed for Batch ID: {$this->batch->id}. Error: {$exception->getMessage()}");
         $batch = EmailBatch::find($this->batch->id);
         if ($batch) {
             $batch->loadMissing('user');
             $batch->update([
                 'status' => 'failed',
             ]);

             $batch->user?->notify(new BatchGenerationFailed($batch, $exception->getMessage()));
         }
     }
}

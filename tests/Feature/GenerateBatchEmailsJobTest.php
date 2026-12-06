<?php

namespace Tests\Feature;

use App\Jobs\GenerateBatchEmailsJob;
use App\Models\Email;
use App\Models\PersonalizedAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesBatches;
use Tests\TestCase;

class GenerateBatchEmailsJobTest extends TestCase
{
    use CreatesBatches, RefreshDatabase;

    public function test_generates_emails_with_escaped_values_and_personalized_pdf(): void
    {
        Storage::fake('private');

        $batch = $this->makeBatch(User::factory()->create(), [
            'status' => 'generating',
            'has_personalized_attachments' => true,
            'email_subject' => 'Hello [[name]]',
            'email_body' => '<p>Hello [[name]]</p>[[IF vip==\'yes\']]<p>VIP</p>[[ENDIF]]',
            'data_rows' => [
                1 => ['name' => '<img src=x onerror=alert(1)>', 'email' => 'alice@example.test', 'vip' => 'yes'],
                2 => ['name' => 'Bob & Co', 'email' => 'bob@example.test', 'vip' => 'no'],
            ],
        ]);
        PersonalizedAttachment::create([
            'email_batch_id' => $batch->id,
            'filename' => 'invoice-[[name]]',
            'template' => '<h1>Invoice for [[name]]</h1>',
        ]);

        (new GenerateBatchEmailsJob($batch))->handle(app(\App\Services\EmailTemplateService::class), app(\App\Services\PdfGeneratorService::class));

        $batch->refresh();
        $this->assertSame('generated', $batch->status);
        $this->assertSame(2, $batch->generated_count);

        $alice = Email::where('to_address', 'alice@example.test')->sole();
        // HTML body: CSV values are escaped; the subject is plain text.
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $alice->body);
        $this->assertStringNotContainsString('<img src=x', $alice->body);
        $this->assertStringContainsString('<p>VIP</p>', $alice->body);
        $this->assertSame('Hello <img src=x onerror=alert(1)>', $alice->subject);

        $bob = Email::where('to_address', 'bob@example.test')->sole();
        $this->assertStringContainsString('Bob &amp; Co', $bob->body);
        $this->assertStringNotContainsString('VIP', $bob->body);

        $this->assertCount(1, $alice->attachments);
        Storage::disk('private')->assertExists($alice->attachments[0]);
        $this->assertStringStartsWith('%PDF', Storage::disk('private')->get($alice->attachments[0]));
    }

    public function test_tracking_rewrites_links_with_signed_urls(): void
    {
        Storage::fake('private');
        config(['app.email_tracking_enabled' => true]);

        $batch = $this->makeBatch(User::factory()->create(), [
            'status' => 'generating',
            'tracking_enabled' => true,
            'email_body' => '<p><a href="https://example.com/?a=1&amp;b=2">Offer</a> <a href="mailto:x@example.test">Mail</a></p>',
        ]);

        (new GenerateBatchEmailsJob($batch))->handle(app(\App\Services\EmailTemplateService::class), app(\App\Services\PdfGeneratorService::class));

        $body = Email::sole()->body;
        $this->assertStringContainsString('/tracking/click/', $body);
        $this->assertStringContainsString('signature=', $body);
        $this->assertStringContainsString('href="mailto:x@example.test"', $body);
        $this->assertStringContainsString('/tracking/open/', $body);
    }
}

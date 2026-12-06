<?php

namespace Tests\Feature;

use App\Models\EmailTrackingEvent;
use App\Models\User;
use App\Services\EmailTemplateService;
use App\Support\Base64Url;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\CreatesBatches;
use Tests\TestCase;

class TrackingTest extends TestCase
{
    use CreatesBatches, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.email_tracking_enabled' => true]);
    }

    private function trackedBatch()
    {
        return $this->makeBatch(User::factory()->create(), ['tracking_enabled' => true]);
    }

    public function test_unsigned_click_is_rejected_and_not_redirected(): void
    {
        $batch = $this->trackedBatch();

        $this->get(route('tracking.click', [
            'batchId' => $batch->id,
            'encodedRecipientIdentifier' => Base64Url::encode('alice@example.test'),
            'encodedUrl' => Base64Url::encode('https://evil.example/phish'),
        ]))->assertForbidden();

        $this->assertSame(0, EmailTrackingEvent::count());
    }

    public function test_signed_click_records_event_and_redirects(): void
    {
        $batch = $this->trackedBatch();

        $url = URL::signedRoute('tracking.click', [
            'batchId' => $batch->id,
            'encodedRecipientIdentifier' => Base64Url::encode('alice@example.test'),
            'encodedUrl' => Base64Url::encode('https://example.com/offer?a=1&b=2'),
        ]);

        $this->get($url)->assertRedirect('https://example.com/offer?a=1&b=2');

        $event = EmailTrackingEvent::sole();
        $this->assertSame('click', $event->type);
        $this->assertSame('alice@example.test', $event->recipient_identifier);
    }

    public function test_signed_click_to_non_http_url_is_refused(): void
    {
        $batch = $this->trackedBatch();

        $url = URL::signedRoute('tracking.click', [
            'batchId' => $batch->id,
            'encodedRecipientIdentifier' => Base64Url::encode('alice@example.test'),
            'encodedUrl' => Base64Url::encode('javascript:alert(1)'),
        ]);

        $this->get($url)->assertNotFound();
    }

    public function test_unsigned_open_returns_pixel_without_recording(): void
    {
        $batch = $this->trackedBatch();

        $this->get(route('tracking.open', [
            'batchId' => $batch->id,
            'encodedRecipientIdentifier' => Base64Url::encode('alice@example.test'),
        ]))->assertOk()->assertHeader('Content-Type', 'image/gif');

        $this->assertSame(0, EmailTrackingEvent::count());
    }

    public function test_pixel_generated_by_template_service_records_open(): void
    {
        $batch = $this->trackedBatch();

        $html = app(EmailTemplateService::class)->embedTrackingPixel('<p>Hi</p>', $batch->id, 'alice@example.test');
        preg_match('/src="([^"]+)"/', $html, $m);

        $this->get(html_entity_decode($m[1]))->assertOk();

        $this->assertSame('open', EmailTrackingEvent::sole()->type);
    }

    public function test_nothing_is_recorded_when_batch_tracking_is_off(): void
    {
        $batch = $this->makeBatch(User::factory()->create(), ['tracking_enabled' => false]);

        $url = URL::signedRoute('tracking.open', [
            'batchId' => $batch->id,
            'encodedRecipientIdentifier' => Base64Url::encode('alice@example.test'),
        ]);

        $this->get($url)->assertOk();
        $this->assertSame(0, EmailTrackingEvent::count());
    }
}

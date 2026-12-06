<?php

namespace App\Http\Controllers;

use App\Models\EmailBatch;
use App\Models\EmailTrackingEvent;
use App\Support\Base64Url;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Public endpoints that record e-mail opens and link clicks.
 *
 * The tracking URLs are signed when the e-mail is generated. A request with a
 * missing or invalid signature records nothing, and a click request is never
 * redirected to a URL it supplies (otherwise this would be an open redirect).
 */
class TrackingController extends Controller
{
    // Transparent 1x1 pixel GIF
    protected const TRACKING_PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function trackOpen(Request $request, int $batchId, string $encodedRecipientIdentifier): Response
    {
        if (! $request->hasValidSignature() || ! $this->trackingEnabledFor($batchId)) {
            return $this->pixelResponse();
        }

        $recipientIdentifier = Base64Url::decode($encodedRecipientIdentifier);

        if ($recipientIdentifier !== null) {
            $this->record($request, $batchId, $recipientIdentifier, 'open');
        }

        return $this->pixelResponse();
    }

    public function trackClick(Request $request, int $batchId, string $encodedRecipientIdentifier, string $encodedUrl): RedirectResponse
    {
        // Without a valid signature the target URL cannot be trusted.
        if (! $request->hasValidSignature()) {
            abort(403);
        }

        $originalUrl = Base64Url::decode($encodedUrl);

        if (! self::isSafeRedirectUrl($originalUrl)) {
            abort(404);
        }

        if ($this->trackingEnabledFor($batchId)) {
            $recipientIdentifier = Base64Url::decode($encodedRecipientIdentifier);

            if ($recipientIdentifier !== null) {
                $this->record($request, $batchId, $recipientIdentifier, 'click', $originalUrl);
            }
        }

        return redirect()->away($originalUrl);
    }

    /**
     * Only absolute http(s) URLs may be redirected to.
     */
    public static function isSafeRedirectUrl(?string $url): bool
    {
        if ($url === null || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    protected function trackingEnabledFor(int $batchId): bool
    {
        if (! config('app.email_tracking_enabled')) {
            return false;
        }

        return EmailBatch::whereKey($batchId)->where('tracking_enabled', true)->exists();
    }

    protected function record(Request $request, int $batchId, string $recipientIdentifier, string $type, ?string $url = null): void
    {
        try {
            EmailTrackingEvent::create([
                'email_batch_id' => $batchId,
                'recipient_identifier' => mb_substr($recipientIdentifier, 0, 255),
                'type' => $type,
                'tracked_at' => now(),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'link_url' => $url,
            ]);
        } catch (Throwable $e) {
            // Never break the image or the redirect because tracking failed.
            Log::error('Failed to record e-mail tracking event.', [
                'batch_id' => $batchId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function pixelResponse(): Response
    {
        return response(base64_decode(self::TRACKING_PIXEL), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-cache, no-store, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }
}

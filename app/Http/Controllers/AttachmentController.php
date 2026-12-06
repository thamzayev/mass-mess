<?php

namespace App\Http\Controllers;

use App\Models\Email;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    /**
     * Download one attachment of a generated e-mail.
     *
     * The file is chosen by its position in the e-mail's own attachment list,
     * never by a path from the request, so users can only download files that
     * belong to e-mails they own.
     */
    public function download(Email $email, int $index): StreamedResponse
    {
        Gate::authorize('downloadAttachment', $email);

        $attachments = array_values($email->attachments ?? []);
        $path = $attachments[$index] ?? null;

        abort_unless(is_string($path) && Storage::disk('private')->exists($path), 404);

        return Storage::disk('private')->download($path, basename($path));
    }
}

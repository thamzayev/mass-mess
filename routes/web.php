<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\TrackingController;
use Illuminate\Support\Facades\Route;

// The app is the admin panel; the stock welcome page needed a Vite build.
Route::redirect('/', '/admin');

// Public endpoints hit by e-mail clients. The URLs are signed when the e-mail
// is generated (see EmailTemplateService); the controller checks the signature.
Route::middleware('throttle:tracking')->group(function () {
    Route::get('/tracking/open/{batchId}/{encodedRecipientIdentifier}', [TrackingController::class, 'trackOpen'])
        ->whereNumber('batchId')
        ->name('tracking.open');
    Route::get('/tracking/click/{batchId}/{encodedRecipientIdentifier}/{encodedUrl}', [TrackingController::class, 'trackClick'])
        ->whereNumber('batchId')
        ->name('tracking.click');
});

// Attachment downloads require a signed-in user who owns the e-mail.
Route::get('/emails/{email}/attachments/{index}', [AttachmentController::class, 'download'])
    ->middleware(['auth', 'throttle:60,1'])
    ->whereNumber('index')
    ->name('attachments.download');

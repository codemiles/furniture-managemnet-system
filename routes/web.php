<?php

use App\Http\Controllers\BackupDownloadController;
use App\Http\Controllers\LiveNotificationController;
use App\Http\Controllers\OrderSlipController;
use App\Http\Controllers\OrderVoiceNoteController;
use App\Http\Controllers\PrivateAttachmentController;
use App\Http\Controllers\PublicStorageFallbackController;
use App\Http\Controllers\PublicTrackingController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReportExportController;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/track-order', [PublicTrackingController::class, 'index'])
    ->name('tracking.index');
Route::get('/track-order/invoice', [PublicTrackingController::class, 'downloadInvoice'])
    ->name('tracking.invoice');
Route::get('/track-order/polished-photo/{attachment}', [PublicTrackingController::class, 'showPolishedPhoto'])
    ->name('tracking.polished-photo');

Route::get('/i/{code}', [PublicTrackingController::class, 'shortInvoice'])
    ->where('code', '[A-Za-z0-9]{6,20}')
    ->name('short.invoice');
Route::get('/t/{code}', [PublicTrackingController::class, 'shortTracking'])
    ->where('code', '[A-Za-z0-9]{6,20}')
    ->name('short.tracking');

// Fallback when public/storage symlink is disabled on shared cPanel hosting
Route::get('/storage/{path}', [PublicStorageFallbackController::class, 'show'])
    ->where('path', '.*')
    ->name('storage.fallback');

Route::middleware(['auth', EnsureUserIsActive::class, EnsurePasswordChanged::class])
    ->prefix('erp')
    ->name('erp.')
    ->group(function () {
        Route::get('/attachments/{attachment}', [PrivateAttachmentController::class, 'show'])
            ->name('attachments.show');
        Route::get('/khata/{khataLog}/photo/{index}', [PrivateAttachmentController::class, 'showKhataPhoto'])
            ->name('khata.photo');
        Route::get('/orders/{order}/draft-slip', [OrderSlipController::class, 'draft'])
            ->name('orders.draft-slip');
        Route::get('/orders/{order}/invoice', [OrderSlipController::class, 'invoice'])
            ->name('orders.invoice');
        Route::post('/orders/voice-note-upload', [OrderVoiceNoteController::class, 'upload'])
            ->name('orders.voice-note-upload');

        Route::get('/orders/{order}/voice-note', [OrderVoiceNoteController::class, 'show'])
            ->name('orders.voice-note');

        Route::get('/order-internal-notes/{note}/voice', [OrderVoiceNoteController::class, 'showNoteVoice'])
            ->name('order-internal-notes.voice');

        Route::post('/order-internal-notes/{note}/acknowledge', [OrderVoiceNoteController::class, 'acknowledge'])
            ->name('order-internal-notes.ack');
        Route::get('/reports/export', [ReportExportController::class, 'export'])
            ->name('reports.export');
        Route::get('/notifications/live', LiveNotificationController::class)
            ->name('notifications.live');
        Route::post('/notifications/{notification}/read', [LiveNotificationController::class, 'markRead'])
            ->name('notifications.read');

        Route::post('/push/status', [PushSubscriptionController::class, 'status'])
            ->name('push.status');
        Route::post('/push/subscribe', [PushSubscriptionController::class, 'subscribe'])
            ->name('push.subscribe');
        Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])
            ->name('push.unsubscribe');
        Route::post('/push/test', [PushSubscriptionController::class, 'sendTest'])
            ->name('push.test');
        Route::post('/push/test-delayed', [PushSubscriptionController::class, 'sendTestDelayed'])
            ->name('push.test-delayed');
        Route::get('/backups/download/{filename}', [BackupDownloadController::class, 'download'])
            ->name('backups.download');
    });

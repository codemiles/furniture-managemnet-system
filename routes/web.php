<?php

use App\Http\Controllers\LiveNotificationController;
use App\Http\Controllers\OrderSlipController;
use App\Http\Controllers\PrivateAttachmentController;
use App\Http\Controllers\PublicTrackingController;
use App\Http\Controllers\ReportExportController;
use App\Http\Middleware\EnforceRoleIdleTimeout;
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

Route::middleware(['auth', EnsureUserIsActive::class, EnforceRoleIdleTimeout::class, EnsurePasswordChanged::class])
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
        Route::get('/reports/export', [ReportExportController::class, 'export'])
            ->name('reports.export');
        Route::get('/notifications/live', LiveNotificationController::class)
            ->name('notifications.live');
    });

<?php

use App\Services\BackupService;
use App\Services\WebPushService;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Schedule::call(static function (): void {
    Storage::disk('local')->put('scheduler-heartbeat.txt', now()->toIso8601String());
    app(BackupService::class)->processRequestedBackups();
    app(WebPushService::class)->processRetryQueue();
})->everyMinute()->name('erp-scheduler-heartbeat')->withoutOverlapping(10);

Schedule::command('erp:backup-local --type=db')->dailyAt('02:00')->timezone('Asia/Dhaka');
Schedule::command('erp:delivery-reminders')->dailyAt('09:00')->timezone('Asia/Dhaka')->withoutOverlapping();

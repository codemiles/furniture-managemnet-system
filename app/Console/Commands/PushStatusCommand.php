<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPushService;
use App\Support\ErpDate;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PushStatusCommand extends Command
{
    protected $signature = 'erp:push-status';

    protected $description = 'Read-only Web Push diagnostics (never prints VAPID keys, endpoints, or phone numbers).';

    public function handle(WebPushService $push): int
    {
        $keysConfigured = $push->isConfigured();
        $subsTableExists = Schema::hasTable('push_subscriptions');
        $retryTableExists = Schema::hasTable('push_retry_queue');
        $tablesExist = $subsTableExists && $retryTableExists;

        $hasCurl = extension_loaded('curl');
        $hasMbstring = extension_loaded('mbstring');
        $hasOpenssl = extension_loaded('openssl');
        $hasMath = extension_loaded('bcmath') || extension_loaded('gmp');
        $extensionsOk = $hasCurl && $hasMbstring && $hasOpenssl && $hasMath;

        $schedulerLastRun = 'Not recorded yet';
        if (Storage::disk('local')->exists('scheduler-heartbeat.txt')) {
            $rawTs = trim((string) Storage::disk('local')->get('scheduler-heartbeat.txt'));
            if ($rawTs !== '') {
                try {
                    $schedulerLastRun = ErpDate::formatDhaka(Carbon::parse($rawTs), 'd M Y, h:i:s A').' (Asia/Dhaka)';
                } catch (\Throwable) {
                    $schedulerLastRun = $rawTs;
                }
            }
        }

        $this->info('=== ERP Web Push Status (read-only) ===');
        $this->line('VAPID keys configured   : '.($keysConfigured ? 'yes' : 'no'));
        $this->line('Push tables exist       : '.($tablesExist ? 'yes' : 'no').' (push_subscriptions: '.($subsTableExists ? 'yes' : 'no').', push_retry_queue: '.($retryTableExists ? 'yes' : 'no').')');
        $this->line('Required PHP extensions : '.($extensionsOk ? 'yes' : 'no').' (curl: '.($hasCurl ? 'yes' : 'no').', mbstring: '.($hasMbstring ? 'yes' : 'no').', openssl: '.($hasOpenssl ? 'yes' : 'no').', bcmath/gmp: '.($hasMath ? 'yes' : 'no').')');
        $this->line('Scheduler last run      : '.$schedulerLastRun);

        $roleRows = [];
        $lastSuccess = 'Never';
        $lastError = 'None';

        if ($subsTableExists) {
            foreach (UserRole::cases() as $role) {
                $activeUsers = User::query()
                    ->where('role', $role->value)
                    ->where('status', UserStatus::Active->value)
                    ->pluck('id');

                $devices = $activeUsers->isEmpty()
                    ? 0
                    : PushSubscription::query()->whereIn('user_id', $activeUsers)->count();

                $roleRows[] = [$role->value, (string) $activeUsers->count(), (string) $devices];
            }

            $latestSuccessRow = PushSubscription::query()
                ->whereNotNull('last_success_at')
                ->orderByDesc('last_success_at')
                ->first(['last_success_at']);

            if ($latestSuccessRow && $latestSuccessRow->last_success_at) {
                $lastSuccess = ErpDate::formatDhaka($latestSuccessRow->last_success_at, 'd M Y, h:i:s A').' (Asia/Dhaka)';
            }

            $latestErrorRow = PushSubscription::query()
                ->whereNotNull('last_error')
                ->where('last_error', '!=', '')
                ->orderByDesc('updated_at')
                ->first(['last_error', 'updated_at']);

            if ($latestErrorRow) {
                // Sanitize out any URLs/endpoints or long tokens from error output
                $cleanErr = preg_replace('/https?:\/\/\S+/i', '[redacted-url]', (string) $latestErrorRow->last_error) ?? '';
                $cleanErr = preg_replace('/\b01[3-9]\d{8}\b/', '[redacted]', $cleanErr) ?? $cleanErr;
                $lastError = trim($cleanErr) !== '' ? trim($cleanErr) : 'Error recorded';
            }
        }

        $this->newLine();
        $this->table(['Role', 'Active Users', 'Push Devices'], $roleRows);
        $this->line('Last success time       : '.$lastSuccess);
        $this->line('Last error              : '.$lastError);

        return self::SUCCESS;
    }
}

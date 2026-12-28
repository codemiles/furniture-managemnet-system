<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\DeployedVersion;
use App\Support\ErpDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DeployNotifyCommand extends Command
{
    public const LAST_NOTIFIED_COMMIT_FILE = 'app/deploy-last-notified-commit.txt';

    protected $signature = 'erp:deploy-notify
                            {status : "success" or "failed"}
                            {--step= : Step name where deployment failed}
                            {--commit=unknown : Short git commit hash}';

    protected $description = 'Record deployed version metadata and notify staff of deploy success (all active users) or failure (Super Admin only)';

    public function handle(NotificationService $notifications): int
    {
        $status = strtolower(trim((string) $this->argument('status')));
        $commit = trim((string) ($this->option('commit') ?: 'unknown'));
        $step = trim((string) ($this->option('step') ?: 'unknown step'));
        $now = now();
        $timeDhaka = ErpDate::formatDhaka($now, 'j M Y, g:i A');

        try {
            if ($status === 'success') {
                DeployedVersion::record($commit, $now);

                $commitFile = storage_path(self::LAST_NOTIFIED_COMMIT_FILE);
                $lastNotified = is_file($commitFile) ? trim((string) @file_get_contents($commitFile)) : '';

                if ($commit !== '' && $commit !== 'unknown' && $lastNotified === $commit) {
                    $this->info("Deploy notification already sent for commit [{$commit}]; skipping duplicate.");

                    return self::SUCCESS;
                }

                $activeUsers = User::query()
                    ->where('status', UserStatus::Active->value)
                    ->get();

                $notifiedCount = 0;
                $failedCount = 0;
                foreach ($activeUsers as $user) {
                    $body = $user->isRole(UserRole::SuperAdmin)
                        ? "A new version is ready. Tap to refresh. (Version {$commit} deployed on {$timeDhaka})"
                        : 'A new version is ready. Tap to refresh.';

                    try {
                        $notifications->notifyUser(
                            $user,
                            'App updated',
                            $body,
                            'deploy',
                            null,
                            false,
                        );
                        $notifiedCount++;
                    } catch (\Throwable $e) {
                        $failedCount++;
                        Log::warning('Deploy notification failed for user', [
                            'user_id' => $user->id,
                            'commit' => $commit,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                // Save last notified commit ONLY AFTER sending succeeded
                if ($failedCount === 0 && ($notifiedCount > 0 || $activeUsers->isEmpty()) && $commit !== '' && $commit !== 'unknown') {
                    if (! is_dir(dirname($commitFile))) {
                        @mkdir(dirname($commitFile), 0755, true);
                    }
                    @file_put_contents($commitFile, $commit);
                }

                $this->info("Recorded deploy [{$commit}] and notified {$notifiedCount} active user(s).");

                return self::SUCCESS;
            }

            $notifications->notifyRole(
                UserRole::SuperAdmin,
                "Deploy failed at step {$step}",
                "Commit {$commit} failed during [{$step}] at {$timeDhaka}. Check storage/logs/deploy.log.",
                'backup',
                null,
                false,
            );

            $this->warn("Notified super_admin of deploy failure at [{$step}].");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::warning('Deploy notify command encountered a non-fatal error', [
                'status' => $status,
                'commit' => $commit,
                'error' => $e->getMessage(),
            ]);
            $this->warn('Deploy notification failed non-fatally: '.$e->getMessage());

            return self::SUCCESS;
        }
    }
}

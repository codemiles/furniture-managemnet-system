<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Services\NotificationService;
use App\Support\DeployedVersion;
use App\Support\ErpDate;
use Illuminate\Console\Command;

class DeployNotifyCommand extends Command
{
    public const LAST_NOTIFIED_COMMIT_FILE = 'app/deploy-last-notified-commit.txt';

    protected $signature = 'erp:deploy-notify
                            {status : "success" or "failed"}
                            {--step= : Step name where deployment failed}
                            {--commit=unknown : Short git commit hash}';

    protected $description = 'Record deployed version metadata and notify Super Admin of deploy success or failure';

    public function handle(NotificationService $notifications): int
    {
        $status = strtolower(trim((string) $this->argument('status')));
        $commit = trim((string) ($this->option('commit') ?: 'unknown'));
        $step = trim((string) ($this->option('step') ?: 'unknown step'));
        $now = now();
        $timeDhaka = ErpDate::formatDhaka($now, 'j M Y, g:i A');

        if ($status === 'success') {
            DeployedVersion::record($commit, $now);

            $commitFile = storage_path(self::LAST_NOTIFIED_COMMIT_FILE);
            $lastNotified = is_file($commitFile) ? trim((string) @file_get_contents($commitFile)) : '';

            if ($commit !== '' && $commit !== 'unknown' && $lastNotified === $commit) {
                $this->info("Deploy notification already sent for commit [{$commit}]; skipping duplicate.");

                return self::SUCCESS;
            }

            if (! is_dir(dirname($commitFile))) {
                @mkdir(dirname($commitFile), 0755, true);
            }
            @file_put_contents($commitFile, $commit);

            $notifications->notifyRole(
                UserRole::SuperAdmin,
                'App updated',
                "Version {$commit} deployed on {$timeDhaka}",
                'deploy',
                null,
                false,
            );

            $this->info("Recorded deploy [{$commit}] and notified super_admin.");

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
    }
}

<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

class CheckServerCommand extends Command
{
    protected $signature = 'erp:check-server';

    protected $description = 'Verify cPanel/server PHP version, extensions, permissions, database, storage link, and scheduler status';

    public function handle(): int
    {
        $hasFailure = false;

        $report = function (string $label, bool $ok, string $detail = '', bool $critical = true) use (&$hasFailure): void {
            $status = $ok ? 'OK' : 'MISSING';
            $line = sprintf('%-32s : %s%s', $label, $status, $detail !== '' ? " ({$detail})" : '');

            if ($ok) {
                $this->line("<info>{$line}</info>");
            } else {
                if ($critical) {
                    $hasFailure = true;
                    $this->line("<error>{$line}</error>");
                } else {
                    $this->line("<comment>{$line}</comment>");
                }
            }
        };

        $phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
        $report('PHP Version (>= 8.2)', $phpOk, PHP_VERSION);

        $extensions = [
            'pdo_mysql',
            'gd',
            'zip',
            'bcmath',
            'intl',
            'fileinfo',
            'mbstring',
            'openssl',
            'exif',
            'curl',
        ];

        foreach ($extensions as $ext) {
            $report("Extension: {$ext}", extension_loaded($ext), '', in_array($ext, ['pdo_mysql', 'gd', 'zip', 'bcmath', 'mbstring', 'openssl'], true));
        }

        $webpOk = function_exists('imagewebp');
        $report('GD WebP Support', $webpOk, $webpOk ? 'imagewebp enabled' : 'WebP disabled in GD', false);

        $zipEncOk = class_exists(ZipArchive::class) && defined('ZipArchive::EM_AES_256');
        $report('ZipArchive Encryption', $zipEncOk, $zipEncOk ? 'EM_AES_256 available' : 'no AES encryption', false);

        $storageWritable = is_writable(storage_path())
            && is_writable(storage_path('logs'))
            && is_writable(storage_path('app'));
        $report('Writable storage/', $storageWritable, storage_path());

        $cacheDir = base_path('bootstrap/cache');
        $bootstrapWritable = is_dir($cacheDir) && is_writable($cacheDir);
        $report('Writable bootstrap/cache', $bootstrapWritable, $cacheDir);

        $dbOk = false;
        $dbDetail = '';
        try {
            DB::connection()->getPdo();
            DB::select('SELECT 1');
            $dbOk = true;
            $dbDetail = DB::connection()->getDriverName().': '.DB::getDatabaseName();
        } catch (Throwable $e) {
            $dbDetail = $e->getMessage();
        }
        $report('Database Connection', $dbOk, $dbDetail);

        $expectedTriggers = [
            'activity_logs_no_update',
            'activity_logs_no_delete',
            'order_status_history_no_update',
            'order_status_history_no_delete',
        ];
        $triggersOk = false;
        if ($dbOk) {
            try {
                $driver = DB::connection()->getDriverName();
                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $rows = DB::select(
                        'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?',
                        [DB::getDatabaseName()]
                    );
                    $existing = array_map(static fn ($r): string => (string) ($r->TRIGGER_NAME ?? ''), $rows);
                    $triggersOk = count(array_intersect($expectedTriggers, $existing)) === count($expectedTriggers);
                }
            } catch (Throwable) {
                $triggersOk = false;
            }
        }
        $this->line(
            $triggersOk
                ? '<info>Triggers: OK</info>'
                : '<comment>Triggers: MISSING (app-level protection active)</comment>'
        );

        $linkPath = public_path('storage');
        $linkExists = is_link($linkPath) || is_dir($linkPath);
        $report(
            'Storage Link (public/storage)',
            $linkExists,
            $linkExists ? 'linked' : 'not linked — PHP /storage/{path} fallback active',
            false
        );

        $tz = config('erp.display_timezone', 'Asia/Dhaka');
        $heartbeatDisk = Storage::disk('local');
        $heartbeatRaw = $heartbeatDisk->exists('scheduler-heartbeat.txt')
            ? trim((string) $heartbeatDisk->get('scheduler-heartbeat.txt'))
            : '';

        $schedulerOk = false;
        $schedulerDetail = 'never ran yet — verify cron';
        if ($heartbeatRaw !== '') {
            try {
                $dt = Carbon::parse($heartbeatRaw);
                $schedulerOk = true;
                $schedulerDetail = $dt->copy()->timezone($tz)->format('d M Y, h:i:s A')." ({$tz})";
            } catch (Throwable) {
                $schedulerDetail = $heartbeatRaw;
            }
        }
        $report('Last Scheduler Run', $schedulerOk, $schedulerDetail, false);

        $appUrl = (string) config('app.url', '');
        $isProd = config('app.env') === 'production';
        $isLocalOrHttp = $appUrl === ''
            || str_starts_with(strtolower($appUrl), 'http://')
            || str_contains(strtolower($appUrl), 'localhost')
            || str_contains(strtolower($appUrl), '127.0.0.1');

        if ($isProd && $isLocalOrHttp) {
            $report(
                'Production APP_URL (HTTPS)',
                false,
                "APP_URL is \"{$appUrl}\" — set real https:// domain so QR codes and invoice links never point to localhost/http",
                false
            );
        } else {
            $report('APP_URL', $appUrl !== '', $appUrl, false);
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}

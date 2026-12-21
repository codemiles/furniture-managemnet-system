<?php

namespace App\Support;

use Illuminate\Support\Carbon;

class DeployedVersion
{
    public const FILE_RELATIVE = 'app/deployed-version.json';

    /**
     * Record the newly deployed short commit hash and timestamp.
     */
    public static function record(string $commit, ?Carbon $deployedAt = null): void
    {
        $cleanCommit = trim($commit);
        if ($cleanCommit === '') {
            $cleanCommit = 'unknown';
        }

        $at = ($deployedAt ?? now())->copy()->timezone('Asia/Dhaka');
        $payload = [
            'commit' => substr($cleanCommit, 0, 12),
            'deployed_at' => $at->toIso8601String(),
        ];

        $path = storage_path(self::FILE_RELATIVE);
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Return a short human label like "Version af153e1 · 21 Dec 2026, 3:05 PM"
     * from storage/app/deployed-version.json (or .git/HEAD fallback in dev),
     * without calling exec()/shell_exec().
     */
    public static function label(): ?string
    {
        $jsonPath = storage_path(self::FILE_RELATIVE);
        if (is_file($jsonPath)) {
            $raw = @file_get_contents($jsonPath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && ! empty($decoded['commit'])) {
                $commit = trim((string) $decoded['commit']);
                $dateStr = null;
                if (! empty($decoded['deployed_at'])) {
                    try {
                        $dateStr = ErpDate::toDhaka((string) $decoded['deployed_at'])->format('j M Y, g:i A');
                    } catch (\Throwable) {
                        $dateStr = null;
                    }
                }
                if ($dateStr === null) {
                    $mtime = @filemtime($jsonPath);
                    $dateStr = $mtime ? ErpDate::toDhaka(Carbon::createFromTimestamp($mtime))->format('j M Y, g:i A') : null;
                }

                return $dateStr ? "Version {$commit} · {$dateStr}" : "Version {$commit}";
            }
        }

        // Fallback: pure file read of .git/HEAD (no exec/shell_exec needed)
        $gitHeadPath = base_path('.git/HEAD');
        if (! is_file($gitHeadPath)) {
            return null;
        }

        $head = trim((string) @file_get_contents($gitHeadPath));
        if ($head === '') {
            return null;
        }

        $sha = null;
        $timestamp = @filemtime($gitHeadPath);

        if (str_starts_with($head, 'ref:')) {
            $refRel = trim(substr($head, 4));
            $refPath = base_path('.git/'.ltrim($refRel, '/'));
            if (is_file($refPath)) {
                $sha = trim((string) @file_get_contents($refPath));
                $timestamp = @filemtime($refPath) ?: $timestamp;
            } else {
                $packed = base_path('.git/packed-refs');
                if (is_file($packed)) {
                    foreach (file($packed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                        if (! str_starts_with($line, '#') && str_ends_with($line, ' '.$refRel)) {
                            $sha = strtok($line, ' ') ?: null;
                            break;
                        }
                    }
                }
            }
        } else {
            $sha = $head;
        }

        if (! $sha) {
            return null;
        }

        $short = substr($sha, 0, 7);
        $dateStr = $timestamp
            ? ErpDate::toDhaka(Carbon::createFromTimestamp($timestamp))->format('j M Y')
            : null;

        return $dateStr ? "Version {$short} · {$dateStr}" : "Version {$short}";
    }
}

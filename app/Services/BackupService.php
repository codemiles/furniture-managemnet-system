<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class BackupService
{
    public const BACKUP_DIR = 'backups';

    public const REQUEST_FLAG = 'backups/backup-requested.flag';

    public const DB_RETENTION = 3;

    public const FILES_RETENTION = 1;

    public const CHUNK_SIZE = 500;

    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function dbRetentionCount(): int
    {
        return max(1, (int) config('erp.backup.keep_db', self::DB_RETENTION));
    }

    public function filesRetentionCount(): int
    {
        return max(1, (int) config('erp.backup.keep_files', self::FILES_RETENTION));
    }

    public static function isValidBackupFilename(string $filename): bool
    {
        return preg_match('/^[A-Za-z0-9._-]+$/', $filename) === 1
            && ! str_contains($filename, '..')
            && (str_ends_with($filename, '.sql.gz') || str_ends_with($filename, '.zip'));
    }

    /**
     * Run daily streaming database backup (.sql.gz), keeping configured last N (default 3).
     * Prunes old backups BEFORE writing the new archive.
     */
    public function createDatabaseBackup(): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::BACKUP_DIR);

        // Delete oldest backups BEFORE making a new one so disk never holds extra copies
        $this->pruneBackups('db', max(0, $this->dbRetentionCount() - 1));

        $relativePath = $this->uniqueRelativePath('db', 'sql.gz');
        $fullPath = $disk->path($relativePath);

        $dir = dirname($fullPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $dumpedViaBinary = $this->tryMysqldumpToGz($fullPath);

        if (! $dumpedViaBinary) {
            $this->exportDatabaseWithPhp($fullPath);
        }

        if (! is_file($fullPath) || filesize($fullPath) === 0) {
            @unlink($fullPath);

            throw new RuntimeException('Generated database backup file is empty.');
        }

        return $relativePath;
    }

    public function requestDatabaseBackup(): void
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::BACKUP_DIR);
        $disk->put(self::REQUEST_FLAG, now()->toIso8601String());
    }

    public function hasRequestedDatabaseBackup(): bool
    {
        return Storage::disk('local')->exists(self::REQUEST_FLAG);
    }

    public function processRequestedDatabaseBackup(): bool
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::REQUEST_FLAG)) {
            return false;
        }

        $disk->delete(self::REQUEST_FLAG);

        try {
            $this->createDatabaseBackup();

            return true;
        } catch (Throwable $e) {
            $this->notifyFailure('Database', $e);

            return false;
        }
    }

    /**
     * Run weekly files backup (.zip) of storage/app/private (excluding backups/)
     * and storage/app/public, keeping only the latest 1.
     */
    public function createFilesBackup(): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::BACKUP_DIR);

        // Delete old files backup BEFORE making a new one so disk never holds extra copies
        $this->pruneBackups('files', max(0, $this->filesRetentionCount() - 1));

        $relativePath = $this->uniqueRelativePath('files', 'zip');
        $fullPath = $disk->path($relativePath);

        $dir = dirname($fullPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $zip = new ZipArchive;
        if ($zip->open($fullPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create files backup archive at {$fullPath}");
        }

        $privateDisk = Storage::disk('local');
        foreach ($privateDisk->allFiles() as $file) {
            $norm = ltrim(str_replace('\\', '/', $file), '/');
            if (
                str_starts_with($norm, self::BACKUP_DIR.'/')
                || str_starts_with($norm, 'livewire-tmp/')
                || basename($norm) === '.gitignore'
            ) {
                continue;
            }

            $abs = $privateDisk->path($file);
            if (is_file($abs)) {
                $zip->addFile($abs, "private/{$norm}");
            }
        }

        $publicDisk = Storage::disk('public');
        foreach ($publicDisk->allFiles() as $file) {
            $norm = ltrim(str_replace('\\', '/', $file), '/');
            if (basename($norm) === '.gitignore') {
                continue;
            }

            $abs = $publicDisk->path($file);
            if (is_file($abs)) {
                $zip->addFile($abs, "public/{$norm}");
            }
        }

        $zip->close();

        if (! is_file($fullPath)) {
            throw new RuntimeException('Generated files backup archive is missing.');
        }

        return $relativePath;
    }

    /**
     * Stream-import a .sql.gz (or .sql) backup file statement by statement.
     *
     * @return int Number of SQL statements executed
     */
    public function restoreDatabase(string $fileArgument): int
    {
        $fullPath = $this->resolveBackupFullPath($fileArgument);

        if (! is_file($fullPath)) {
            throw new RuntimeException("Backup file not found: {$fileArgument}");
        }

        $isGzip = str_ends_with(strtolower($fullPath), '.gz');
        $handle = $isGzip ? @gzopen($fullPath, 'rb') : @fopen($fullPath, 'rb');

        if (! $handle) {
            throw new RuntimeException("Unable to open backup file: {$fullPath}");
        }

        $executed = 0;

        try {
            $delimiter = ';';
            $buffer = '';
            $inSingleQuote = false;
            $inDoubleQuote = false;
            $inBacktick = false;
            $inBlockComment = false;

            while ($isGzip ? ! gzeof($handle) : ! feof($handle)) {
                $line = $isGzip ? gzgets($handle, 65536) : fgets($handle, 65536);
                if ($line === false) {
                    break;
                }

                // Handle phpMyAdmin / mysqldump DELIMITER directives when outside quotes & comments
                if (! $inSingleQuote && ! $inDoubleQuote && ! $inBacktick && ! $inBlockComment) {
                    if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) {
                        $delimiter = $m[1];

                        continue;
                    }
                }

                $len = strlen($line);
                $i = 0;

                while ($i < $len) {
                    if ($inBlockComment) {
                        $endPos = strpos($line, '*/', $i);
                        if ($endPos === false) {
                            $i = $len;

                            continue;
                        }
                        $inBlockComment = false;
                        $i = $endPos + 2;

                        continue;
                    }

                    $ch = $line[$i];

                    if (! $inSingleQuote && ! $inDoubleQuote && ! $inBacktick) {
                        // Line comments: -- or #
                        if ($ch === '#' || ($ch === '-' && $i + 2 < $len && $line[$i + 1] === '-' && ctype_space($line[$i + 2]))) {
                            break;
                        }

                        // Block comment start /* ... */ (also strip conditional /*! ... */ only if plain comment)
                        if ($ch === '/' && $i + 1 < $len && $line[$i + 1] === '*') {
                            $isConditional = ($i + 2 < $len && $line[$i + 2] === '!');
                            if (! $isConditional) {
                                $inBlockComment = true;
                                $i += 2;

                                continue;
                            }
                        }

                        // Check delimiter match
                        $delimLen = strlen($delimiter);
                        if ($delimLen > 0 && substr($line, $i, $delimLen) === $delimiter) {
                            $sql = trim($buffer);
                            if ($sql !== '') {
                                DB::unprepared($sql);
                                $executed++;
                            }
                            $buffer = '';
                            $i += $delimLen;

                            continue;
                        }
                    }

                    if ($ch === "'" && ! $inDoubleQuote && ! $inBacktick) {
                        if ($this->isEscapedChar($line, $i)) {
                            $buffer .= $ch;
                            $i++;

                            continue;
                        }
                        // Handle '' SQL escaped single quote
                        if ($inSingleQuote && $i + 1 < $len && $line[$i + 1] === "'") {
                            $buffer .= "''";
                            $i += 2;

                            continue;
                        }
                        $inSingleQuote = ! $inSingleQuote;
                    } elseif ($ch === '"' && ! $inSingleQuote && ! $inBacktick) {
                        if (! $this->isEscapedChar($line, $i)) {
                            $inDoubleQuote = ! $inDoubleQuote;
                        }
                    } elseif ($ch === '`' && ! $inSingleQuote && ! $inDoubleQuote) {
                        $inBacktick = ! $inBacktick;
                    }

                    $buffer .= $ch;
                    $i++;
                }

                if ($buffer !== '') {
                    $buffer .= "\n";
                }
            }

            $tail = trim($buffer);
            if ($tail !== '') {
                DB::unprepared($tail);
                $executed++;
            }
        } finally {
            if ($isGzip) {
                gzclose($handle);
            } else {
                fclose($handle);
            }
        }

        return $executed;
    }

    public function notifyFailure(string $backupKind, Throwable $exception): void
    {
        try {
            $shortErr = mb_substr(trim($exception->getMessage()), 0, 220);
            $this->notificationService->notifyRole(
                UserRole::SuperAdmin,
                "Backup Failed ({$backupKind})",
                "Scheduled or manual {$backupKind} backup failed: {$shortErr}",
                'backup',
                null
            );
        } catch (Throwable) {
            // Avoid masking primary backup error if notifications table is unavailable
        }
    }

    /**
     * List all backup archives newest-first for the Backups UI page.
     *
     * @return array<int, array{filename: string, type: string, kind: string, size_bytes: int, size_human: string, modified_at: Carbon, modified_dhaka: string}>
     */
    public function listBackups(): array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::BACKUP_DIR)) {
            return [];
        }

        $tz = config('erp.display_timezone', 'Asia/Dhaka');
        $items = [];

        foreach ($disk->files(self::BACKUP_DIR) as $file) {
            $name = basename($file);
            if (! (str_ends_with($name, '.sql.gz') || str_ends_with($name, '.zip'))) {
                continue;
            }

            $bytes = (int) $disk->size($file);
            $timestamp = (int) $disk->lastModified($file);
            $modifiedAt = Carbon::createFromTimestamp($timestamp, 'UTC');
            $kind = str_ends_with($name, '.sql.gz') ? 'db' : 'files';

            $items[] = [
                'filename' => $name,
                'kind' => $kind,
                'type' => $kind === 'db' ? 'Database (.sql.gz)' : 'Files (.zip)',
                'size_bytes' => $bytes,
                'size_human' => $this->formatBytes($bytes),
                'modified_at' => $modifiedAt,
                'modified_dhaka' => $modifiedAt->copy()->timezone($tz)->format('d M Y, h:i A'),
                'timestamp' => $timestamp,
            ];
        }

        usort($items, static fn (array $a, array $b): int => [$b['timestamp'], $b['filename']] <=> [$a['timestamp'], $a['filename']]);

        $latestDbFilename = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'db') {
                $latestDbFilename = $item['filename'];
                break;
            }
        }

        $downloadMap = $this->latestDownloadsByFilename();

        return array_map(static function (array $item) use ($latestDbFilename, $downloadMap): array {
            unset($item['timestamp']);
            $filename = $item['filename'];
            $item['is_latest_db'] = $item['kind'] === 'db' && $filename === $latestDbFilename;
            $item['can_delete'] = ! $item['is_latest_db'];
            $item['download_info'] = $downloadMap[$filename] ?? null;

            return $item;
        }, $items);
    }

    public function latestDatabaseBackupFilename(): ?string
    {
        foreach ($this->listBackups() as $item) {
            if ($item['kind'] === 'db') {
                return $item['filename'];
            }
        }

        return null;
    }

    public function isLatestDatabaseBackup(string $filename): bool
    {
        $latest = $this->latestDatabaseBackupFilename();

        return $latest !== null && $latest === $filename;
    }

    public function recordDownload(string $filename, User $actor): void
    {
        app(ActivityLogger::class)->log(
            'BACKUP_DOWNLOADED',
            "Downloaded backup [{$filename}].",
            $actor,
            'backup',
            null
        );
    }

    public function deleteBackup(string $filename, User $actor): void
    {
        if (! self::isValidBackupFilename($filename)) {
            throw new RuntimeException('Invalid backup filename.');
        }

        if ($this->isLatestDatabaseBackup($filename)) {
            throw new RuntimeException('The latest database backup is always kept on the server for safety.');
        }

        $relativePath = self::BACKUP_DIR.'/'.$filename;
        $disk = Storage::disk('local');
        if (! $disk->exists($relativePath)) {
            throw new RuntimeException("Backup file not found: {$filename}");
        }

        $sizeHuman = $this->formatBytes((int) $disk->size($relativePath));
        $disk->delete($relativePath);

        app(ActivityLogger::class)->log(
            'BACKUP_DELETED',
            "Deleted backup [{$filename}] ({$sizeHuman}) from server.",
            $actor,
            'backup',
            null
        );
    }

    /**
     * @return array<string, array{downloaded_at: Carbon, downloaded_dhaka: string, by: string}>
     */
    public function latestDownloadsByFilename(): array
    {
        $tz = config('erp.display_timezone', 'Asia/Dhaka');
        $map = [];

        $logs = ActivityLog::query()
            ->with('user:id,name')
            ->where('action_code', 'BACKUP_DOWNLOADED')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'user_id', 'action_summary', 'created_at']);

        foreach ($logs as $log) {
            if (preg_match('/\[([A-Za-z0-9._-]+)\]/', (string) $log->action_summary, $m) !== 1) {
                continue;
            }
            $name = $m[1];
            if (isset($map[$name])) {
                continue;
            }
            $at = $log->created_at ?? now();
            $map[$name] = [
                'downloaded_at' => $at,
                'downloaded_dhaka' => $at->copy()->timezone($tz)->format('d M Y, h:i A'),
                'by' => (string) ($log->user?->name ?? 'Super Admin'),
            ];
        }

        return $map;
    }

    /**
     * @return array{count: int, total_bytes: int, total_human: string, free_disk_human: ?string}
     */
    public function storageSpaceSummary(?array $backups = null): array
    {
        $list = $backups ?? $this->listBackups();
        $totalBytes = 0;
        foreach ($list as $item) {
            $totalBytes += (int) ($item['size_bytes'] ?? 0);
        }

        $dir = Storage::disk('local')->path(self::BACKUP_DIR);
        $probeDir = is_dir($dir) ? $dir : dirname($dir);
        $freeBytes = is_dir($probeDir) ? @disk_free_space($probeDir) : false;

        return [
            'count' => count($list),
            'total_bytes' => $totalBytes,
            'total_human' => $this->formatBytes($totalBytes),
            'free_disk_human' => is_numeric($freeBytes) && $freeBytes >= 0 ? $this->formatBytes((int) $freeBytes) : null,
        ];
    }

    public function shouldRemindWeeklyFilesDownload(?array $backups = null): bool
    {
        $list = $backups ?? $this->listBackups();
        $newestFiles = null;

        foreach ($list as $item) {
            if (($item['kind'] ?? '') === 'files') {
                $newestFiles = $item;
                break;
            }
        }

        if ($newestFiles === null) {
            return false;
        }

        $downloadInfo = $newestFiles['download_info'] ?? null;
        if (! is_array($downloadInfo) || empty($downloadInfo['downloaded_at'])) {
            return true;
        }

        return $downloadInfo['downloaded_at']->lt(now()->subDays(7));
    }

    public function lastSuccessfulDbBackupAt(): ?Carbon
    {
        foreach ($this->listBackups() as $item) {
            if ($item['kind'] === 'db') {
                return $item['modified_at'];
            }
        }

        return null;
    }

    /**
     * Prune existing backups of a given kind ('db' or 'files') so at most $keepCount remain.
     */
    public function pruneBackups(string $kind, int $keepCount): void
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::BACKUP_DIR)) {
            return;
        }

        $prefix = $kind === 'db' ? 'db-' : 'files-';
        $ext = $kind === 'db' ? '.sql.gz' : '.zip';

        $matching = collect($disk->files(self::BACKUP_DIR))
            ->filter(static function (string $path) use ($prefix, $ext): bool {
                $name = basename($path);

                return str_starts_with($name, $prefix) && str_ends_with($name, $ext);
            })
            ->sortByDesc(static fn (string $path): string => sprintf('%012d-%s', $disk->lastModified($path), basename($path)))
            ->values();

        foreach ($matching->slice($keepCount) as $oldPath) {
            $disk->delete($oldPath);
        }
    }

    public function resolveBackupFullPath(string $fileArgument): string
    {
        $trimmed = trim($fileArgument);
        if ($trimmed === '') {
            throw new RuntimeException('Backup filename cannot be empty.');
        }

        // Plain filename inside storage/app/private/backups
        if (! str_contains($trimmed, '/') && ! str_contains($trimmed, '\\')) {
            return Storage::disk('local')->path(self::BACKUP_DIR.'/'.$trimmed);
        }

        // Relative backups/... path on local disk
        $normalized = ltrim(str_replace('\\', '/', $trimmed), '/');
        if (str_starts_with($normalized, self::BACKUP_DIR.'/') && ! str_contains($normalized, '..')) {
            return Storage::disk('local')->path($normalized);
        }

        return $fileArgument;
    }

    private function uniqueRelativePath(string $prefix, string $extension): string
    {
        $disk = Storage::disk('local');
        $stamp = now()->timezone(config('erp.display_timezone', 'Asia/Dhaka'))->format('Y-m-d_His');
        $candidate = self::BACKUP_DIR."/{$prefix}-{$stamp}.{$extension}";

        if (! $disk->exists($candidate)) {
            return $candidate;
        }

        for ($i = 1; $i <= 99; $i++) {
            $numbered = sprintf('%s/%s-%s-%02d.%s', self::BACKUP_DIR, $prefix, $stamp, $i, $extension);
            if (! $disk->exists($numbered)) {
                return $numbered;
            }
        }

        return self::BACKUP_DIR."/{$prefix}-{$stamp}-".uniqid('', true).".{$extension}";
    }

    private function tryMysqldumpToGz(string $gzFullPath): bool
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        if (! function_exists('proc_open')) {
            return false;
        }

        $binary = $this->findMysqldumpBinary();
        if ($binary === null) {
            return false;
        }

        $config = $connection->getConfig();
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? '3306');
        $database = (string) ($config['database'] ?? '');
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        if ($database === '' || $username === '') {
            return false;
        }

        $cmd = [
            $binary,
            '--host='.$host,
            '--port='.$port,
            '--user='.$username,
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--skip-lock-tables',
            '--hex-blob',
            '--default-character-set=utf8mb4',
            $database,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = $_ENV;
        if ($password !== '') {
            $env['MYSQL_PWD'] = $password;
        }

        $process = @proc_open($cmd, $descriptors, $pipes, null, $env);
        if (! is_resource($process)) {
            return false;
        }

        fclose($pipes[0]);
        $gz = @gzopen($gzFullPath, 'wb9');
        if (! $gz) {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            return false;
        }

        $wroteBytes = 0;
        while (! feof($pipes[1])) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            // Strip DEFINER clauses so cPanel phpMyAdmin shared-hosting users without SUPER can import cleanly
            $chunk = preg_replace('/\/\*\!50013\s+DEFINER=`[^`]+`@`[^`]+`\s+SQL\s+SECURITY\s+\w+\s*\*\//i', '', $chunk) ?? $chunk;
            $chunk = preg_replace('/\/\*\!50017\s+DEFINER=`[^`]+`@`[^`]+`\*\//i', '', $chunk) ?? $chunk;
            gzwrite($gz, $chunk);
            $wroteBytes += strlen($chunk);
        }

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        gzclose($gz);

        $exitCode = proc_close($process);

        if ($exitCode !== 0 || $wroteBytes === 0) {
            @unlink($gzFullPath);

            return false;
        }

        return true;
    }

    private function findMysqldumpBinary(): ?string
    {
        $candidates = [
            'D:\\tools\\mysql\\bin\\mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        $finder = DIRECTORY_SEPARATOR === '\\' ? 'where mysqldump 2>NUL' : 'command -v mysqldump 2>/dev/null';
        if (function_exists('shell_exec')) {
            $out = @shell_exec($finder);
            if (is_string($out) && trim($out) !== '') {
                $first = trim(explode("\n", trim($out))[0]);
                if (is_file($first)) {
                    return $first;
                }
            }
        }

        return null;
    }

    private function exportDatabaseWithPhp(string $gzFullPath): void
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $database = $connection->getDatabaseName();

        $gz = @gzopen($gzFullPath, 'wb9');
        if (! $gz) {
            throw new RuntimeException("Could not open gzip stream at {$gzFullPath}");
        }

        try {
            gzwrite($gz, "-- Rahima Enterprise ERP SQL Backup\n");
            gzwrite($gz, '-- Exported at (UTC): '.now()->toIso8601String()."\n");
            gzwrite($gz, "SET NAMES utf8mb4;\n");
            gzwrite($gz, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS = 0;\n\n");

            $tables = $this->listBaseTables($database);

            // Drop existing triggers & tables cleanly first so foreign keys recreate in any table order
            $triggers = $this->listTriggers($database);
            foreach ($triggers as $trigger) {
                $tName = $this->escapeIdentifier((string) $trigger->TRIGGER_NAME);
                gzwrite($gz, "DROP TRIGGER IF EXISTS {$tName};\n");
            }
            if ($triggers !== []) {
                gzwrite($gz, "\n");
            }

            foreach ($tables as $table) {
                $quotedTable = $this->escapeIdentifier($table);
                gzwrite($gz, "DROP TABLE IF EXISTS {$quotedTable};\n");
            }
            gzwrite($gz, "\n");

            foreach ($tables as $table) {
                $quotedTable = $this->escapeIdentifier($table);
                $createRow = DB::selectOne("SHOW CREATE TABLE {$quotedTable}");
                $createArray = $createRow ? (array) $createRow : [];
                $createSql = $createArray['Create Table'] ?? '';

                if ($createSql === '') {
                    continue;
                }

                gzwrite($gz, "-- Table structure for {$table}\n");
                gzwrite($gz, $createSql.";\n\n");

                $columns = Schema::getColumnListing($table);
                if ($columns === []) {
                    continue;
                }

                $columnSqlList = implode(', ', array_map(fn (string $c): string => $this->escapeIdentifier($c), $columns));
                $hasIdColumn = in_array('id', $columns, true);

                if ($hasIdColumn) {
                    DB::table($table)
                        ->orderBy('id')
                        ->chunkById(self::CHUNK_SIZE, function ($rows) use ($gz, $quotedTable, $columnSqlList, $columns, $pdo): void {
                            $this->writeInsertBatch($gz, $quotedTable, $columnSqlList, $columns, $rows, $pdo);
                        });
                } else {
                    $batch = [];
                    foreach (DB::table($table)->cursor() as $row) {
                        $batch[] = $row;
                        if (count($batch) >= self::CHUNK_SIZE) {
                            $this->writeInsertBatch($gz, $quotedTable, $columnSqlList, $columns, $batch, $pdo);
                            $batch = [];
                        }
                    }
                    if ($batch !== []) {
                        $this->writeInsertBatch($gz, $quotedTable, $columnSqlList, $columns, $batch, $pdo);
                    }
                }

                gzwrite($gz, "\n");
            }

            if ($triggers !== []) {
                gzwrite($gz, "-- Triggers\n");
                gzwrite($gz, "DELIMITER ;;\n");
                foreach ($triggers as $trigger) {
                    $tName = $this->escapeIdentifier((string) $trigger->TRIGGER_NAME);
                    $timing = strtoupper((string) $trigger->ACTION_TIMING);
                    $event = strtoupper((string) $trigger->EVENT_MANIPULATION);
                    $tableName = $this->escapeIdentifier((string) $trigger->EVENT_OBJECT_TABLE);
                    $statement = trim((string) $trigger->ACTION_STATEMENT);

                    gzwrite(
                        $gz,
                        "CREATE TRIGGER {$tName} {$timing} {$event} ON {$tableName} FOR EACH ROW {$statement} ;;\n"
                    );
                }
                gzwrite($gz, "DELIMITER ;\n\n");
            }

            gzwrite($gz, "SET FOREIGN_KEY_CHECKS = 1;\n");
        } finally {
            gzclose($gz);
        }
    }

    /**
     * @param  iterable<int, object>  $rows
     * @param  array<int, string>  $columns
     */
    private function writeInsertBatch(
        mixed $gz,
        string $quotedTable,
        string $columnSqlList,
        array $columns,
        iterable $rows,
        \PDO $pdo,
    ): void {
        $tuples = [];

        foreach ($rows as $row) {
            $rowArr = (array) $row;
            $values = [];
            foreach ($columns as $col) {
                $val = $rowArr[$col] ?? null;
                if ($val === null) {
                    $values[] = 'NULL';
                } elseif (is_bool($val)) {
                    $values[] = $val ? '1' : '0';
                } elseif (is_int($val) || is_float($val)) {
                    $values[] = (string) $val;
                } else {
                    $values[] = $pdo->quote((string) $val);
                }
            }
            $tuples[] = '('.implode(', ', $values).')';
        }

        if ($tuples !== []) {
            gzwrite($gz, "INSERT INTO {$quotedTable} ({$columnSqlList}) VALUES\n".implode(",\n", $tuples).";\n");
        }
    }

    /**
     * @return array<int, string>
     */
    private function listBaseTables(string $database): array
    {
        $rows = DB::select(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
            [$database]
        );

        return array_map(static fn (object $row): string => (string) $row->TABLE_NAME, $rows);
    }

    /**
     * @return array<int, object>
     */
    private function listTriggers(string $database): array
    {
        return DB::select(
            'SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
            [$database]
        );
    }

    private function escapeIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    private function isEscapedChar(string $line, int $pos): bool
    {
        $backslashes = 0;
        for ($j = $pos - 1; $j >= 0 && $line[$j] === '\\'; $j--) {
            $backslashes++;
        }

        return ($backslashes % 2) === 1;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2).' KB';
        }

        return $bytes.' B';
    }
}

<?php

declare(strict_types=1);

/**
 * Build a clean, production-ready cPanel deploy zip:
 *   furniture-erp-deploy-YYYY-MM-DD.zip
 *
 * Works on Windows, macOS, and Linux (PHP CLI + Composer + npm).
 * Never mutates the local dev vendor/ or .env.
 *
 * Usage:
 *   php scripts/build-deploy.php
 */
$root = realpath(__DIR__.'/..');
if ($root === false) {
    fwrite(STDERR, "Could not resolve project root.\n");
    exit(1);
}

$date = (new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')))->format('Y-m-d');
$zipName = "furniture-erp-deploy-{$date}.zip";
$zipPath = $root.DIRECTORY_SEPARATOR.$zipName;

$isWindows = DIRECTORY_SEPARATOR === '\\';
$phpBin = PHP_BINARY;
$npmBin = $isWindows ? 'npm.cmd' : 'npm';

// Locate Composer
$composerBin = $isWindows ? 'composer.bat' : 'composer';
$phpDirComposer = dirname($phpBin).DIRECTORY_SEPARATOR.$composerBin;
if (is_file($phpDirComposer)) {
    $composerBin = $phpDirComposer;
}

function runStep(string $label, string $cmd, string $cwd): void
{
    echo "[build-deploy] {$label}...\n";
    $descriptorSpec = [
        0 => ['pipe', 'r'],
        1 => STDOUT,
        2 => STDERR,
    ];
    $proc = proc_open($cmd, $descriptorSpec, $pipes, $cwd);
    if (! is_resource($proc)) {
        fwrite(STDERR, "Failed to start: {$cmd}\n");
        exit(1);
    }
    fclose($pipes[0]);
    $exit = proc_close($proc);
    if ($exit !== 0) {
        fwrite(STDERR, "Step failed ({$exit}): {$label}\n");
        exit($exit);
    }
}

function rrmdir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $path = $item->getPathname();
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function copyTree(string $src, string $dst): void
{
    if (! is_dir($dst)) {
        mkdir($dst, 0775, true);
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        if ($item->isLink()) {
            continue;
        }
        $rel = substr($item->getPathname(), strlen($src) + 1);
        $target = $dst.DIRECTORY_SEPARATOR.$rel;
        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } elseif ($item->isFile()) {
            copy($item->getPathname(), $target);
        }
    }
}

function dirSizeBytes(string $dir): int
{
    if (! is_dir($dir)) {
        return 0;
    }
    $total = 0;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($items as $item) {
        if ($item->isFile()) {
            $total += $item->getSize();
        }
    }

    return $total;
}

// 1. Fresh minified frontend build
$nodeBin = $isWindows ? 'node.exe' : 'node';
runStep('Building frontend assets (public/build)', escapeshellarg($nodeBin).' scripts/build-assets.mjs', $root);

// 2. Stage clean copy in system temp dir
$stageDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'furniture-erp-stage-'.date('YmdHis');
rrmdir($stageDir);
mkdir($stageDir, 0775, true);

echo "[build-deploy] Staging application files in {$stageDir}...\n";

$includeDirs = [
    'app',
    'bootstrap',
    'config',
    'database',
    'docs',
    'lang',
    'public',
    'resources',
    'routes',
];

$includeFiles = [
    'artisan',
    'composer.json',
    'composer.lock',
    '.env.example',
    '.cpanel.yml',
];

foreach ($includeDirs as $dir) {
    $src = $root.DIRECTORY_SEPARATOR.$dir;
    if (is_dir($src)) {
        copyTree($src, $stageDir.DIRECTORY_SEPARATOR.$dir);
    }
}

foreach ($includeFiles as $file) {
    $src = $root.DIRECTORY_SEPARATOR.$file;
    if (is_file($src)) {
        copy($src, $stageDir.DIRECTORY_SEPARATOR.$file);
    }
}

// Remove any stale bootstrap/cache/*.php files (will be rebuilt on server)
foreach (glob($stageDir.'/bootstrap/cache/*.php') ?: [] as $cachedFile) {
    @unlink($cachedFile);
}

// Remove any .sqlite or .sql test/dump files from staged directories (e.g. database/database.sqlite)
$stageScan = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS)
);
foreach ($stageScan as $stItem) {
    if ($stItem->isFile()) {
        $ext = strtolower($stItem->getExtension());
        if (in_array($ext, ['sqlite', 'sql', 'log'], true)) {
            @unlink($stItem->getPathname());
        }
    }
}

// Remove public/hot or public/storage symlink if copied
@unlink($stageDir.'/public/hot');
if (is_link($stageDir.'/public/storage')) {
    @unlink($stageDir.'/public/storage');
} elseif (is_dir($stageDir.'/public/storage')) {
    rrmdir($stageDir.'/public/storage');
}

// 3. Create clean empty storage skeleton with .gitignore files (ZERO dummy/uploaded files)
$storageDirs = [
    'storage/app/private/backups',
    'storage/app/private/invoices',
    'storage/app/private/order-attachments',
    'storage/app/private/khata-photos',
    'storage/app/private/invoice-samples',
    'storage/app/private/livewire-tmp',
    'storage/app/livewire-tmp',
    'storage/app/mpdf-temp',
    'storage/app/public',
    'storage/app/public/avatars',
    'storage/app/public/catalog-thumbnails',
    'storage/framework/cache/data',
    'storage/framework/sessions',
    'storage/framework/testing',
    'storage/framework/views',
    'storage/logs',
];
$gitignoreBody = "*\n!.gitignore\n";
foreach ($storageDirs as $sDir) {
    $full = $stageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $sDir);
    mkdir($full, 0775, true);
    file_put_contents($full.DIRECTORY_SEPARATOR.'.gitignore', $gitignoreBody);
}

// 4. Install production-only Composer dependencies inside staging dir
$composerCmd = escapeshellarg($composerBin)
    .' install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-scripts --prefer-dist';
runStep('Installing production Composer vendor (--no-dev, authoritative classmap)', $composerCmd, $stageDir);

// 5. Remove unused mPDF bundled ttfonts (~87 MB) — app uses resources/fonts/
$mpdfFontsDir = $stageDir.'/vendor/mpdf/mpdf/ttfonts';
if (is_dir($mpdfFontsDir)) {
    $freed = dirSizeBytes($mpdfFontsDir);
    rrmdir($mpdfFontsDir);
    echo sprintf("[build-deploy] Removed vendor/mpdf/mpdf/ttfonts (freed %.2f MB)\n", $freed / 1048576);
}

// 6. Report staged sizes
$stagedTotal = dirSizeBytes($stageDir);
$stagedVendor = dirSizeBytes($stageDir.'/vendor');
echo sprintf(
    "[build-deploy] Staged total: %.2f MB (production vendor: %.2f MB)\n",
    $stagedTotal / 1048576,
    $stagedVendor / 1048576
);

// 7. Create zip archive
if (is_file($zipPath)) {
    @unlink($zipPath);
}

echo "[build-deploy] Creating {$zipName}...\n";
$zip = new ZipArchive;
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Failed to create zip: {$zipPath}\n");
    rrmdir($stageDir);
    exit(1);
}

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

$fileCount = 0;
foreach ($files as $item) {
    $fullPath = $item->getPathname();
    $relPath = str_replace('\\', '/', substr($fullPath, strlen($stageDir) + 1));

    if ($item->isDir()) {
        $zip->addEmptyDir($relPath);
    } else {
        $zip->addFile($fullPath, $relPath);
        $zip->setCompressionName($relPath, ZipArchive::CM_DEFLATE, 9);
        $fileCount++;
    }
}

$zip->close();
rrmdir($stageDir);

$zipSizeMB = filesize($zipPath) / 1048576;
echo sprintf("[build-deploy] DONE: %s (%.2f MB, %d files)\n", $zipPath, $zipSizeMB, $fileCount);

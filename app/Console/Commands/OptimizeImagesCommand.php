<?php

namespace App\Console\Commands;

use App\Models\KhataLog;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\ImageOptimizationService;
use Illuminate\Console\Command;

class OptimizeImagesCommand extends Command
{
    protected $signature = 'erp:optimize-images';

    protected $description = 'Compress, convert to WebP, strip EXIF, and generate 300px thumbnails for existing stored images';

    public function handle(ImageOptimizationService $optimizer): int
    {
        $converted = 0;
        $savedBytes = 0;

        OrderAttachment::query()
            ->whereNotIn('attachment_type', ['invoice_pdf', 'revised_invoice_pdf', 'all_paid_invoice_pdf'])
            ->orderBy('id')
            ->chunkById(100, function ($attachments) use ($optimizer, &$converted, &$savedBytes): void {
                foreach ($attachments as $attachment) {
                    $res = $optimizer->optimizeDiskImage('local', (string) $attachment->file_url);
                    if ($res !== null) {
                        if ($res['path'] !== $attachment->file_url) {
                            $attachment->update(['file_url' => $res['path']]);
                        }
                        $converted++;
                        $savedBytes += max(0, $res['bytes_before'] - $res['bytes_after']);
                    }
                }
            });

        ProductCatalog::query()
            ->whereNotNull('thumbnail_url')
            ->orderBy('id')
            ->chunkById(100, function ($products) use ($optimizer, &$converted, &$savedBytes): void {
                foreach ($products as $product) {
                    $res = $optimizer->optimizeDiskImage('public', (string) $product->thumbnail_url);
                    if ($res !== null) {
                        if ($res['path'] !== $product->thumbnail_url) {
                            $product->update(['thumbnail_url' => $res['path']]);
                        }
                        $converted++;
                        $savedBytes += max(0, $res['bytes_before'] - $res['bytes_after']);
                    }
                }
            });

        User::query()
            ->whereNotNull('avatar_url')
            ->orderBy('id')
            ->chunkById(100, function ($users) use ($optimizer, &$converted, &$savedBytes): void {
                foreach ($users as $user) {
                    $res = $optimizer->optimizeDiskImage('public', (string) $user->avatar_url);
                    if ($res !== null) {
                        if ($res['path'] !== $user->avatar_url) {
                            $user->update(['avatar_url' => $res['path']]);
                        }
                        $converted++;
                        $savedBytes += max(0, $res['bytes_before'] - $res['bytes_after']);
                    }
                }
            });

        KhataLog::query()
            ->whereNotNull('photo_urls')
            ->orderBy('id')
            ->chunkById(100, function ($logs) use ($optimizer, &$converted, &$savedBytes): void {
                foreach ($logs as $log) {
                    $urls = $log->photo_urls ?? [];
                    $updated = [];
                    $dirty = false;
                    foreach ($urls as $path) {
                        $res = $optimizer->optimizeDiskImage('local', (string) $path);
                        if ($res !== null) {
                            $updated[] = $res['path'];
                            if ($res['path'] !== $path) {
                                $dirty = true;
                            }
                            $converted++;
                            $savedBytes += max(0, $res['bytes_before'] - $res['bytes_after']);
                        } else {
                            $updated[] = $path;
                        }
                    }
                    if ($dirty) {
                        $log->update(['photo_urls' => $updated]);
                    }
                }
            });

        $savedKb = round($savedBytes / 1024, 2);
        $this->info("Optimized {$converted} image(s) to WebP with 300px thumbnails (saved {$savedKb} KB).");

        return self::SUCCESS;
    }
}

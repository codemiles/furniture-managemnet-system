<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Services\BackupService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupDownloadController extends Controller
{
    public function download(string $filename): StreamedResponse
    {
        abort_unless(auth()->user()?->isRole(UserRole::SuperAdmin) === true, 403);

        abort_unless(
            preg_match('/^[A-Za-z0-9._-]+$/', $filename) === 1
                && ! str_contains($filename, '..')
                && (str_ends_with($filename, '.sql.gz') || str_ends_with($filename, '.zip')),
            404
        );

        $relativePath = BackupService::BACKUP_DIR.'/'.$filename;
        $disk = Storage::disk('local');
        abort_unless($disk->exists($relativePath), 404);

        return $disk->download($relativePath, $filename, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

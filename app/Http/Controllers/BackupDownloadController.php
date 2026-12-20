<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Services\BackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class BackupDownloadController extends Controller
{
    public function download(Request $request, string $filename, BackupService $backupService): BinaryFileResponse
    {
        $user = auth()->user();
        abort_unless($user?->isRole(UserRole::SuperAdmin) === true, 403);

        abort_unless(BackupService::isValidBackupFilename($filename), 404);

        $relativePath = BackupService::BACKUP_DIR.'/'.$filename;
        $disk = Storage::disk('local');
        abort_unless($disk->exists($relativePath), 404);

        $fullPath = $disk->path($relativePath);
        abort_unless(is_file($fullPath), 404);

        // Log once per download (avoid duplicate log entries on secondary Range chunks)
        $rangeHeader = (string) $request->header('Range', '');
        if ($rangeHeader === '' || str_starts_with($rangeHeader, 'bytes=0-')) {
            $backupService->recordDownload($filename, $user);
        }

        $mime = str_ends_with($filename, '.zip') ? 'application/zip' : 'application/gzip';

        $response = new BinaryFileResponse($fullPath, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
        ]);

        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->prepare($request);

        return $response;
    }
}

<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\KhataLog;
use App\Models\OrderAttachment;
use App\Services\ImageOptimizationService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateAttachmentController extends Controller
{
    public function show(Request $request, OrderAttachment $attachment): StreamedResponse
    {
        Gate::authorize('view', $attachment->order);

        if (auth()->user()?->isRole(UserRole::FactoryManager) && $attachment->attachment_type->isInvoice()) {
            abort(403, 'Factory Manager cannot access billing invoices.');
        }

        $path = ltrim(str_replace('\\', '/', trim((string) $attachment->file_url)), '/');
        abort_if($path === '' || str_contains($path, '..'), 404);

        $expectedPrefix = $attachment->attachment_type->isInvoice() ? 'invoices/' : 'order-attachments/';
        abort_unless(str_starts_with($path, $expectedPrefix), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        if (! $attachment->attachment_type->isInvoice() && $request->boolean('thumb')) {
            $thumbPath = ImageOptimizationService::thumbnailPathFor($path);
            if ($thumbPath !== '' && $disk->exists($thumbPath)) {
                $path = $thumbPath;
            }
        }

        return $this->safeStream($disk, $path, ! $attachment->attachment_type->isInvoice());
    }

    public function showKhataPhoto(KhataLog $khataLog, int $index): StreamedResponse
    {
        Gate::authorize('view', $khataLog);

        $photos = $khataLog->photo_urls ?? [];
        $path = ltrim(str_replace('\\', '/', trim((string) ($photos[$index] ?? ''))), '/');

        abort_if($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'khata-photos/'), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $this->safeStream($disk, $path);
    }

    private function safeStream(Filesystem $disk, string $path, bool $cacheableImage = false): StreamedResponse
    {
        $mime = (string) ($disk->mimeType($path) ?: '');
        $safeInlineMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

        $headers = [
            'Cache-Control' => $cacheableImage && $mime !== 'application/pdf' ? 'private, max-age=3600' : 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (! in_array($mime, $safeInlineMimes, true)) {
            $headers['Content-Security-Policy'] = 'sandbox';

            return $disk->download($path, basename($path), $headers);
        }

        return $disk->response($path, null, $headers);
    }
}

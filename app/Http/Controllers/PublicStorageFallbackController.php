<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicStorageFallbackController extends Controller
{
    public function show(string $path): StreamedResponse
    {
        $normalized = ltrim(str_replace('\\', '/', trim($path)), '/');

        abort_if(
            $normalized === ''
            || str_contains($normalized, '..')
            || str_starts_with($normalized, '.'),
            404
        );

        $ext = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
        abort_unless(in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true), 404);

        $disk = Storage::disk('public');
        abort_unless($disk->exists($normalized), 404);

        $mime = strtolower((string) ($disk->mimeType($normalized) ?: ''));
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        abort_unless(in_array($mime, $allowedMimes, true), 404);

        return $disk->response($normalized, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

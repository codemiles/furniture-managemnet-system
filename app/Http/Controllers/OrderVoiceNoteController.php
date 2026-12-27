<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OrderVoiceNoteController extends Controller
{
    private const ALLOWED_MIMES = [
        'audio/webm',
        'audio/mp4',
        'audio/x-m4a',
        'audio/m4a',
        'audio/ogg',
        'audio/mpeg',
        'audio/mp3',
        'audio/wav',
        'audio/x-wav',
        'audio/aac',
        'video/webm',
    ];

    public function show(Order $order): BinaryFileResponse
    {
        Gate::authorize('view', $order);

        $path = ltrim(str_replace('\\', '/', trim((string) ($order->internal_voice_note_path ?? ''))), '/');
        abort_if($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'voice-notes/'), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $mime = trim((string) ($order->internal_voice_note_mime ?: $disk->mimeType($path) ?: 'audio/webm'));
        $baseMime = strtolower(trim(explode(';', $mime)[0]));
        if (! in_array($baseMime, self::ALLOWED_MIMES, true)) {
            $baseMime = 'audio/webm';
        }

        // BinaryFileResponse natively supports HTTP Range requests (seeking in mobile/desktop <audio>)
        $response = response()->file($disk->path($path), [
            'Content-Type' => $baseMime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}

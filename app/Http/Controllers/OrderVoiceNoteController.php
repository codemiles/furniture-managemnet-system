<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderInternalNote;
use App\Services\OrderInternalNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OrderVoiceNoteController extends Controller
{
    public const ALLOWED_MIMES = [
        'audio/webm',
        'audio/mp4',
        'audio/x-m4a',
        'audio/m4a',
        'audio/ogg',
        'audio/opus',
        'audio/mpeg',
        'audio/mp3',
        'audio/wav',
        'audio/x-wav',
        'audio/aac',
        'audio/x-matroska',
        'video/webm',
        'video/mp4',
        'video/x-matroska',
        'application/ogg',
    ];

    public const ALLOWED_EXTENSIONS = [
        'webm',
        'mp4',
        'm4a',
        'ogg',
        'oga',
        'opus',
        'mp3',
        'wav',
        'aac',
    ];

    public function upload(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $file = $request->file('voice');
        if (! $file || ! $file->isValid()) {
            return response()->json([
                'ok' => false,
                'message' => 'Could not receive the voice file. Please try again.',
            ], 422);
        }

        if ($file->getSize() > 2 * 1024 * 1024) {
            return response()->json([
                'ok' => false,
                'message' => 'Voice note must be 2 MB or smaller.',
            ], 422);
        }

        $clientMime = strtolower(trim(explode(';', (string) ($file->getClientMimeType() ?: ''))[0]));
        $detectedMime = strtolower(trim(explode(';', (string) ($file->getMimeType() ?: ''))[0]));
        $ext = strtolower(trim((string) $file->getClientOriginalExtension()));

        $mimeAllowed = in_array($detectedMime, self::ALLOWED_MIMES, true)
            || ($detectedMime === 'application/octet-stream' && in_array($clientMime, self::ALLOWED_MIMES, true));
        $extAllowed = in_array($ext, self::ALLOWED_EXTENSIONS, true);

        if (! $mimeAllowed || ! $extAllowed) {
            return response()->json([
                'ok' => false,
                'message' => 'Only audio files (WebM, MP4/M4A, OGG, MP3, WAV) are allowed.',
            ], 422);
        }

        $filename = 'order-voice-'.Str::uuid()->toString().'.'.$ext;
        $storedPath = $file->storeAs('voice-notes', $filename, 'local');

        if (! $storedPath) {
            return response()->json([
                'ok' => false,
                'message' => 'Could not save voice note on server. Please try again.',
            ], 500);
        }

        $cleanMime = in_array($clientMime, self::ALLOWED_MIMES, true) ? $clientMime : $detectedMime;
        if (in_array($cleanMime, ['video/webm', 'video/x-matroska', 'audio/x-matroska'], true)) {
            $cleanMime = 'audio/webm';
        } elseif ($cleanMime === 'video/mp4') {
            $cleanMime = 'audio/mp4';
        }

        $duration = max(1, min(120, (int) $request->input('duration', 1)));

        return response()->json([
            'ok' => true,
            'path' => $storedPath,
            'mime' => $cleanMime,
            'duration' => $duration,
        ]);
    }

    public function show(Order $order): BinaryFileResponse
    {
        Gate::authorize('view', $order);

        return $this->streamPrivateVoice(
            (string) ($order->internal_voice_note_path ?? ''),
            $order->internal_voice_note_mime
        );
    }

    public function showNoteVoice(OrderInternalNote $note): BinaryFileResponse
    {
        $note->loadMissing('order');
        abort_unless($note->order !== null, 404);
        Gate::authorize('view', $note->order);

        if ($note->hidden_at !== null && ! auth()->user()?->isSuperAdmin()) {
            abort(404);
        }

        return $this->streamPrivateVoice(
            (string) ($note->voice_path ?? ''),
            $note->voice_mime
        );
    }

    public function acknowledge(Request $request, OrderInternalNote $note): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        app(OrderInternalNoteService::class)->acknowledgeNoteForUser($note, $user);

        return response()->json(['ok' => true]);
    }

    private function streamPrivateVoice(string $rawPath, ?string $storedMime): BinaryFileResponse
    {
        $path = ltrim(str_replace('\\', '/', trim($rawPath)), '/');
        abort_if($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'voice-notes/'), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $mime = trim((string) ($storedMime ?: $disk->mimeType($path) ?: 'audio/webm'));
        $baseMime = strtolower(trim(explode(';', $mime)[0]));
        if (! in_array($baseMime, self::ALLOWED_MIMES, true)) {
            $baseMime = 'audio/webm';
        }
        if (in_array($baseMime, ['video/webm', 'video/x-matroska', 'audio/x-matroska'], true)) {
            $baseMime = 'audio/webm';
        } elseif ($baseMime === 'video/mp4') {
            $baseMime = 'audio/mp4';
        }

        $response = response()->file($disk->path($path), [
            'Content-Type' => $baseMime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}

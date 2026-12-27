<?php

namespace App\Filament\Resources\OrderResource\Pages\Concerns;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

trait HasInternalVoiceNote
{
    use WithFileUploads;

    /** @var TemporaryUploadedFile|null */
    public $voiceNoteUpload = null;

    public int $voiceNotePendingDuration = 0;

    public ?string $voiceNoteSessionPath = null;

    public ?string $voiceNoteError = null;

    private const VOICE_ALLOWED_BASE_MIMES = [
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

    private const VOICE_ALLOWED_EXTENSIONS = [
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

    public function updatedVoiceNoteUpload(): void
    {
        $this->voiceNoteError = null;

        if (! $this->voiceNoteUpload instanceof TemporaryUploadedFile) {
            return;
        }

        try {
            $this->validate([
                'voiceNoteUpload' => ['required', 'file', 'max:2048'],
            ], [
                'voiceNoteUpload.max' => 'Voice note must be 2 MB or smaller.',
            ]);
        } catch (ValidationException $e) {
            $this->voiceNoteError = $e->validator->errors()->first('voiceNoteUpload') ?: 'Invalid voice note file.';
            $this->voiceNoteUpload = null;

            return;
        }

        $clientMime = strtolower(trim(explode(';', (string) ($this->voiceNoteUpload->getClientMimeType() ?: ''))[0]));
        $detectedMime = strtolower(trim(explode(';', (string) ($this->voiceNoteUpload->getMimeType() ?: ''))[0]));
        $ext = strtolower(trim((string) $this->voiceNoteUpload->getClientOriginalExtension()));

        $mimeAllowed = in_array($detectedMime, self::VOICE_ALLOWED_BASE_MIMES, true)
            || ($detectedMime === 'application/octet-stream' && in_array($clientMime, self::VOICE_ALLOWED_BASE_MIMES, true));

        $extAllowed = in_array($ext, self::VOICE_ALLOWED_EXTENSIONS, true);

        if (! $mimeAllowed || ! $extAllowed) {
            $this->voiceNoteError = 'Only audio files (WebM, MP4/M4A, OGG, MP3, WAV) are allowed.';
            $this->voiceNoteUpload = null;

            return;
        }

        // Delete any earlier unsaved session voice note before replacing it
        if ($this->voiceNoteSessionPath && Storage::disk('local')->exists($this->voiceNoteSessionPath)) {
            Storage::disk('local')->delete($this->voiceNoteSessionPath);
        }

        $filename = 'order-voice-'.Str::uuid()->toString().'.'.$ext;
        $storedPath = $this->voiceNoteUpload->storeAs('voice-notes', $filename, 'local');

        $this->voiceNoteUpload = null;

        if (! $storedPath) {
            $this->voiceNoteError = 'Could not save voice note. Please try again.';

            return;
        }

        $cleanMime = in_array($clientMime, self::VOICE_ALLOWED_BASE_MIMES, true) ? $clientMime : $detectedMime;
        if (in_array($cleanMime, ['video/webm', 'video/x-matroska', 'audio/x-matroska'], true)) {
            $cleanMime = 'audio/webm';
        } elseif ($cleanMime === 'video/mp4') {
            $cleanMime = 'audio/mp4';
        }

        $duration = max(1, min(120, (int) $this->voiceNotePendingDuration));

        $this->voiceNoteSessionPath = $storedPath;
        $this->data['internal_voice_note_path'] = $storedPath;
        $this->data['internal_voice_note_mime'] = $cleanMime;
        $this->data['internal_voice_note_duration_seconds'] = $duration;
    }

    public function attachUploadedVoiceNote(string $path, string $mime, int $duration): void
    {
        $cleanPath = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($cleanPath === '' || str_contains($cleanPath, '..') || ! str_starts_with($cleanPath, 'voice-notes/')) {
            $this->voiceNoteError = 'Invalid voice note path.';

            return;
        }
        if (! Storage::disk('local')->exists($cleanPath)) {
            $this->voiceNoteError = 'Uploaded voice file was not found. Please try again.';

            return;
        }

        if ($this->voiceNoteSessionPath && $this->voiceNoteSessionPath !== $cleanPath && Storage::disk('local')->exists($this->voiceNoteSessionPath)) {
            Storage::disk('local')->delete($this->voiceNoteSessionPath);
        }

        $this->voiceNoteError = null;
        $this->voiceNoteSessionPath = $cleanPath;
        $this->data['internal_voice_note_path'] = $cleanPath;
        $this->data['internal_voice_note_mime'] = $mime ?: 'audio/webm';
        $this->data['internal_voice_note_duration_seconds'] = max(1, min(120, $duration));
    }

    public function removeInternalVoiceNote(): void
    {
        $this->voiceNoteError = null;
        $this->voiceNoteUpload = null;

        // If the current voice note was uploaded in this unsaved session, delete it from disk right away.
        // If it belonged to an existing saved order, OrderWorkflowService deletes it when the form is saved.
        if ($this->voiceNoteSessionPath && Storage::disk('local')->exists($this->voiceNoteSessionPath)) {
            Storage::disk('local')->delete($this->voiceNoteSessionPath);
        }

        $this->voiceNoteSessionPath = null;
        $this->voiceNotePendingDuration = 0;
        $this->data['internal_voice_note_path'] = null;
        $this->data['internal_voice_note_mime'] = null;
        $this->data['internal_voice_note_duration_seconds'] = null;
    }
}

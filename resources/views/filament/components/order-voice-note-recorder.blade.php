@php
    $record = $getRecord();
    $savedPath = $this->data['internal_voice_note_path'] ?? ($record?->internal_voice_note_path ?? null);
    $savedDuration = (int) ($this->data['internal_voice_note_duration_seconds'] ?? ($record?->internal_voice_note_duration_seconds ?? 0));
    $existingUrl = ($record && filled($record->internal_voice_note_path) && $savedPath === $record->internal_voice_note_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($record->internal_voice_note_path))
        ? route('erp.orders.voice-note', $record)
        : null;
@endphp

<div
    class="erp-voice-recorder"
    wire:ignore.self
    x-data="{
        supported: typeof window !== 'undefined' && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder),
        recording: false,
        uploading: false,
        elapsed: 0,
        maxSeconds: 120,
        timerId: null,
        recorder: null,
        stream: null,
        chunks: [],
        localPreviewUrl: null,
        savedUrl: @js($existingUrl),
        hasSavedPath: @js(filled($savedPath)),
        savedDuration: @js($savedDuration),
        errorMsg: '',

        get displayDuration() {
            const secs = this.recording ? this.elapsed : (this.savedDuration || this.elapsed || 0);
            const m = Math.floor(secs / 60);
            const s = secs % 60;
            return m + ':' + String(s).padStart(2, '0');
        },

        get audioSrc() {
            return this.localPreviewUrl || this.savedUrl;
        },

        pickMimeType() {
            if (!window.MediaRecorder || typeof MediaRecorder.isTypeSupported !== 'function') {
                return '';
            }
            const candidates = [
                'audio/webm;codecs=opus',
                'audio/webm',
                'audio/mp4',
                'audio/ogg;codecs=opus',
            ];
            for (const c of candidates) {
                if (MediaRecorder.isTypeSupported(c)) return c;
            }
            return '';
        },

        extensionForMime(mime) {
            const m = (mime || '').toLowerCase();
            if (m.includes('mp4') || m.includes('m4a')) return 'm4a';
            if (m.includes('ogg')) return 'ogg';
            if (m.includes('mpeg') || m.includes('mp3')) return 'mp3';
            if (m.includes('wav')) return 'wav';
            return 'webm';
        },

        async startRecording() {
            this.errorMsg = '';
            if (!this.supported) {
                this.errorMsg = 'Voice recording is not supported in this browser. You can still type an internal note.';
                return;
            }
            if (this.recording || this.uploading) return;

            try {
                this.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            } catch (err) {
                if (err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError')) {
                    this.errorMsg = 'Microphone permission was denied. Allow mic access or type a text note instead.';
                } else {
                    this.errorMsg = 'Could not access microphone. You can still type an internal note.';
                }
                return;
            }

            const chosenMime = this.pickMimeType();
            const options = chosenMime ? { mimeType: chosenMime, audioBitsPerSecond: 32000 } : { audioBitsPerSecond: 32000 };

            try {
                this.recorder = new MediaRecorder(this.stream, options);
            } catch (e) {
                try {
                    this.recorder = new MediaRecorder(this.stream);
                } catch (e2) {
                    this.stopTracks();
                    this.errorMsg = 'Could not start audio recorder on this device. You can still type a text note.';
                    return;
                }
            }

            this.chunks = [];
            this.elapsed = 0;

            this.recorder.ondataavailable = (ev) => {
                if (ev.data && ev.data.size > 0) {
                    this.chunks.push(ev.data);
                }
            };

            this.recorder.onstop = () => {
                this.stopTracks();
                clearInterval(this.timerId);
                this.timerId = null;
                this.recording = false;

                const mime = this.recorder?.mimeType || chosenMime || 'audio/webm';
                const blob = new Blob(this.chunks, { type: mime });
                if (!blob.size) {
                    this.errorMsg = 'Recording was empty. Please try again.';
                    return;
                }
                if (blob.size > 2 * 1024 * 1024) {
                    this.errorMsg = 'Recording is larger than 2 MB. Please record a shorter note.';
                    return;
                }

                if (this.localPreviewUrl) {
                    URL.revokeObjectURL(this.localPreviewUrl);
                }
                this.localPreviewUrl = URL.createObjectURL(blob);
                this.savedDuration = Math.max(1, this.elapsed);

                const ext = this.extensionForMime(mime);
                const file = new File([blob], 'voice-note.' + ext, { type: mime.split(';')[0] });

                this.uploading = true;
                this.$wire.set('voiceNotePendingDuration', this.savedDuration, false);
                this.$wire.upload(
                    'voiceNoteUpload',
                    file,
                    () => {
                        this.uploading = false;
                        this.hasSavedPath = true;
                    },
                    () => {
                        this.uploading = false;
                        this.errorMsg = 'Could not upload voice note. Please try again.';
                    }
                );
            };

            this.recording = true;
            this.recorder.start();
            this.timerId = setInterval(() => {
                this.elapsed += 1;
                if (this.elapsed >= this.maxSeconds) {
                    this.stopRecording();
                }
            }, 1000);
        },

        stopRecording() {
            if (this.recorder && this.recorder.state !== 'inactive') {
                this.recorder.stop();
            } else {
                this.stopTracks();
                clearInterval(this.timerId);
                this.timerId = null;
                this.recording = false;
            }
        },

        stopTracks() {
            if (this.stream) {
                this.stream.getTracks().forEach((t) => t.stop());
                this.stream = null;
            }
        },

        async deleteRecording() {
            this.errorMsg = '';
            if (this.localPreviewUrl) {
                URL.revokeObjectURL(this.localPreviewUrl);
                this.localPreviewUrl = null;
            }
            this.savedUrl = null;
            this.hasSavedPath = false;
            this.savedDuration = 0;
            this.elapsed = 0;
            await this.$wire.removeInternalVoiceNote();
        },

        async reRecord() {
            await this.deleteRecording();
            await this.startRecording();
        }
    }"
>
    <div class="erp-voice-row">
        {{-- Idle state: mic button --}}
        <template x-if="!recording && !hasSavedPath && !uploading">
            <button
                type="button"
                class="erp-voice-mic-btn"
                @click="startRecording()"
            >
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 18.75a6 6 0 0 0 6-6v-1.5m-6 7.5a6 6 0 0 1-6-6v-1.5m6 7.5v3.75m-3.75 0h7.5M12 15.75a3 3 0 0 1-3-3V4.5a3 3 0 1 1 6 0v8.25a3 3 0 0 1-3 3Z" />
                </svg>
                <span>Record voice note</span>
                <span class="erp-voice-limit">(max 2 min)</span>
            </button>
        </template>

        {{-- Recording state: timer + Stop --}}
        <template x-if="recording">
            <div class="erp-voice-active-bar">
                <span class="erp-voice-rec-dot" aria-hidden="true"></span>
                <span class="erp-voice-timer" x-text="displayDuration + ' / 2:00'"></span>
                <button type="button" class="erp-voice-stop-btn" @click="stopRecording()">
                    Stop
                </button>
            </div>
        </template>

        {{-- Uploading state --}}
        <template x-if="uploading">
            <div class="erp-voice-uploading">
                <span>Saving voice note...</span>
            </div>
        </template>

        {{-- Preview / saved state --}}
        <template x-if="!recording && !uploading && hasSavedPath">
            <div class="erp-voice-preview-box">
                <div class="erp-voice-player-line">
                    <template x-if="audioSrc">
                        <audio controls preload="metadata" :src="audioSrc" class="erp-voice-audio"></audio>
                    </template>
                    <template x-if="!audioSrc">
                        <span class="erp-voice-saved-pill">Voice note attached</span>
                    </template>
                    <span class="erp-voice-dur-badge" x-show="savedDuration > 0" x-text="displayDuration"></span>
                </div>
                <div class="erp-voice-actions">
                    <button type="button" class="erp-voice-action-btn" @click="reRecord()">Re-record</button>
                    <button type="button" class="erp-voice-action-btn is-danger" @click="deleteRecording()">Delete</button>
                </div>
            </div>
        </template>
    </div>

    <p x-show="errorMsg" x-cloak x-text="errorMsg" class="erp-voice-error"></p>

    @if (! empty($this->voiceNoteError))
        <p class="erp-voice-error">{{ $this->voiceNoteError }}</p>
    @endif
</div>

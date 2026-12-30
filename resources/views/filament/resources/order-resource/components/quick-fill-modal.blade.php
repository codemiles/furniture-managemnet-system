@if ($this->canUseQuickFill())
    @php
        $checkFields = $this->quickFillCheckFields ?? [];
        $checkCount = count($checkFields);
        $placeholderExample = "নাম - নিখিল চন্দ্র\nফোন - 01718829243\nঠিকানা - ...\nপ্রোডাক্ট - C 13\nকালার - কাঠ কালার\nসাইজ - ৬*৪ ফিট\nকাঠ - মেহেগুনি\nপ্রাইজ - ১০৮০০\nডেলিভারি চার্জ - ১০০০\nএডভান্স - ২০০০";
        $quickFillTemplate = "নাম - \nফোন - \nঠিকানা - \nপ্রোডাক্ট - \nকাঠ - \nকালার - \nসাইজ - \nপ্রাইজ - \nডেলিভারি চার্জ - \nএডভান্স - \nডিসকাউন্ট - \nনোট - ";
    @endphp

    {{-- Soft yellow banner after Quick Fill is applied --}}
    @if ($this->quickFillApplied)
        <div
            class="erp-qf-banner"
            role="status"
            x-data="{
                checkFields: @js($checkFields),
                scrollToFirstCheck() {
                    const targets = this.checkFields.length > 0 ? this.checkFields : ['advance_payment_method', 'discount', 'customer_id'];
                    for (const field of targets) {
                        const el = document.querySelector('[id=\'data.' + field + '\'], [name=\'data.' + field + '\'], [id^=\'data.' + field + '.\']');
                        if (el) {
                            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            setTimeout(() => { try { el.focus(); } catch (e) {} }, 250);
                            return;
                        }
                    }
                }
            }"
        >
            <div class="erp-qf-banner-main">
                <div class="erp-qf-banner-top">
                    <span class="erp-qf-banner-title">
                        ⚡ Filled by Quick Fill — please check the highlighted fields.
                    </span>
                    @if ($checkCount > 0)
                        <button type="button" class="erp-qf-review-link" @click="scrollToFirstCheck()">
                            Review ⚠️ {{ $checkCount }} {{ $checkCount === 1 ? 'field' : 'fields' }}
                        </button>
                    @endif
                </div>
                @if (count($this->quickFillWarnings) > 0)
                    <ul class="erp-qf-banner-warnings">
                        @foreach ($this->quickFillWarnings as $warn)
                            <li>⚠️ {{ $warn }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <button
                type="button"
                class="erp-qf-banner-close"
                wire:click="dismissQuickFillBanner"
                aria-label="Dismiss Quick Fill notice"
            >
                ✕
            </button>
        </div>
    @endif

    {{-- Quick Fill Modal (Full-height Bottom Sheet on Phone, Centered ~640px Modal on Desktop) --}}
    @if ($this->quickFillOpen)
        @php
            $qfPhotos = $this->quickFillColorPhotos ?? [];
            $qfPhotoMeta = $this->quickFillColorPhotoMeta ?? [];
            $qfPhotoCount = count($qfPhotos);
            $qfMaxPhotos = $this::MAX_QUICK_FILL_PHOTOS;
            $qfParsedItems = $this->quickFillParsed['items'] ?? [];
            $qfItemOptions = [];
            foreach ($qfParsedItems as $idx => $pItem) {
                $code = $pItem['model_code'] ?? $pItem['raw_product'] ?? null;
                $qfItemOptions[$idx] = 'Item '.($idx + 1).($code ? " ({$code})" : '');
            }
        @endphp
        <div
            class="erp-qf-backdrop"
            x-data="{
                rawText: @entangle('quickFillRawText'),
                clipboardError: '',
                photoClientError: '',
                showFoundRows: @js($qfPhotoCount > 0),
                isDraggingPhoto: false,
                pendingUploads: [],
                failedUploads: [],
                parsing: false,
                applying: false,
                maxPhotos: {{ $qfMaxPhotos }},
                get uploadingCount() {
                    return this.pendingUploads.length;
                },
                formatSize(bytes) {
                    if (!bytes) return '';
                    if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
                    return Math.max(1, Math.round(bytes / 1024)) + ' KB';
                },
                async runParse() {
                    if (this.parsing || !this.rawText || this.rawText.trim() === '' || this.uploadingCount > 0) return;
                    this.parsing = true;
                    try {
                        await this.$wire.parseQuickFill();
                    } finally {
                        this.parsing = false;
                    }
                },
                async runApply() {
                    if (this.applying || this.uploadingCount > 0) return;
                    this.applying = true;
                    try {
                        await this.$wire.applyQuickFill();
                    } finally {
                        this.applying = false;
                    }
                },
                async pasteFromClipboard() {
                    this.clipboardError = '';
                    try {
                        if (!navigator.clipboard || typeof navigator.clipboard.readText !== 'function') {
                            throw new Error('unsupported');
                        }
                        const text = await navigator.clipboard.readText();
                        if (text && text.trim() !== '') {
                            this.rawText = text;
                        } else {
                            this.clipboardError = 'Clipboard is empty.';
                        }
                    } catch (e) {
                        this.clipboardError = 'Clipboard blocked — long-press inside the box and tap Paste.';
                        this.$refs.qfTextarea?.focus();
                    }
                },
                insertTemplate() {
                    this.clipboardError = '';
                    const tpl = @js($quickFillTemplate);
                    const current = (this.rawText || '').trim();
                    if (current === '') {
                        this.rawText = tpl;
                        this.$nextTick(() => {
                            const el = this.$refs.qfTextarea;
                            if (el) {
                                el.focus();
                                const firstPos = 'নাম - '.length;
                                try { el.setSelectionRange(firstPos, firstPos); } catch (e) {}
                            }
                        });
                    } else {
                        this.rawText = this.rawText.replace(/\s+$/, '') + '\n\n' + tpl;
                        this.$nextTick(() => this.$refs.qfTextarea?.focus());
                    }
                },
                handlePaste(event) {
                    const items = event.clipboardData?.items;
                    if (!items) return;
                    const imageFiles = [];
                    for (let i = 0; i < items.length; i++) {
                        if (items[i].type && items[i].type.startsWith('image/')) {
                            const f = items[i].getAsFile();
                            if (f) imageFiles.push(f);
                        }
                    }
                    if (imageFiles.length > 0) {
                        event.preventDefault();
                        this.handleFileList(imageFiles);
                    }
                },
                async compressImage(file) {
                    const maxDim = 1280;
                    const quality = 0.80;
                    if (!file.type || !file.type.startsWith('image/') || file.type === 'image/gif') {
                        return file;
                    }
                    return new Promise((resolve) => {
                        const img = new Image();
                        const url = URL.createObjectURL(file);
                        img.onload = () => {
                            try {
                                let w = img.naturalWidth || img.width;
                                let h = img.naturalHeight || img.height;
                                if (w > maxDim || h > maxDim) {
                                    if (w >= h) {
                                        h = Math.round((h * maxDim) / w);
                                        w = maxDim;
                                    } else {
                                        w = Math.round((w * maxDim) / h);
                                        h = maxDim;
                                    }
                                }
                                const canvas = document.createElement('canvas');
                                canvas.width = w;
                                canvas.height = h;
                                const ctx = canvas.getContext('2d');
                                ctx.drawImage(img, 0, 0, w, h);
                                canvas.toBlob((blob) => {
                                    URL.revokeObjectURL(url);
                                    if (!blob || blob.size >= file.size) {
                                        resolve(file);
                                        return;
                                    }
                                    const baseName = (file.name || 'color-sample').replace(/\.[^.]+$/, '');
                                    resolve(new File([blob], baseName + '.jpg', { type: 'image/jpeg' }));
                                }, 'image/jpeg', quality);
                            } catch (e) {
                                URL.revokeObjectURL(url);
                                resolve(file);
                            }
                        };
                        img.onerror = () => {
                            URL.revokeObjectURL(url);
                            resolve(file);
                        };
                        img.src = url;
                    });
                },
                async handleFileList(fileList) {
                    if (!fileList || fileList.length === 0) return;
                    this.photoClientError = '';
                    const files = Array.from(fileList);
                    const currentServerCount = Number(this.$el.dataset.qfPhotoCount || 0);
                    let remaining = this.maxPhotos - (currentServerCount + this.pendingUploads.length);

                    if (remaining <= 0) {
                        this.photoClientError = 'Maximum ' + this.maxPhotos + ' color sample photos allowed.';
                        return;
                    }

                    for (const rawFile of files) {
                        if (remaining <= 0) {
                            this.photoClientError = 'Maximum ' + this.maxPhotos + ' color sample photos allowed.';
                            break;
                        }
                        if (!rawFile.type || !rawFile.type.startsWith('image/')) {
                            this.photoClientError = 'Only JPG, PNG, WebP, or GIF image files are allowed.';
                            continue;
                        }

                        remaining--;
                        const tempId = 'qf-up-' + Date.now() + '-' + Math.random().toString(36).slice(2, 7);
                        const previewUrl = URL.createObjectURL(rawFile);
                        this.pendingUploads.push({ id: tempId, url: previewUrl, progress: 0 });

                        try {
                            const compressed = await this.compressImage(rawFile);
                            if (compressed.size > 4 * 1024 * 1024) {
                                this.photoClientError = 'ছবিটি অনেক বড়, আবার চেষ্টা করুন (সর্বোচ্চ 4 MB)।';
                                this.removePending(tempId);
                                continue;
                            }
                            await this.uploadSingleFile(tempId, compressed, previewUrl);
                        } catch (e) {
                            this.markUploadFailed(tempId, rawFile, previewUrl, 'Upload failed - tap to retry');
                        }
                    }
                },
                uploadSingleFile(tempId, fileObj, previewUrl) {
                    return new Promise((resolve) => {
                        this.$wire.upload(
                            'quickFillPendingPhoto',
                            fileObj,
                            () => {
                                this.removePending(tempId);
                                resolve();
                            },
                            () => {
                                this.markUploadFailed(tempId, fileObj, previewUrl, 'Upload failed - tap to retry');
                                resolve();
                            },
                            (evt) => {
                                const item = this.pendingUploads.find((u) => u.id === tempId);
                                if (item && evt.detail && typeof evt.detail.progress === 'number') {
                                    item.progress = evt.detail.progress;
                                }
                            }
                        );
                    });
                },
                markUploadFailed(tempId, fileObj, previewUrl, errorText) {
                    const idx = this.pendingUploads.findIndex((u) => u.id === tempId);
                    if (idx !== -1) {
                        this.pendingUploads.splice(idx, 1);
                    }
                    this.failedUploads.push({
                        id: tempId,
                        file: fileObj,
                        url: previewUrl,
                        name: fileObj?.name || 'color-sample.jpg',
                        sizeLabel: this.formatSize(fileObj?.size || 0),
                        error: errorText || 'Upload failed - tap to retry',
                    });
                },
                async retryFailedUpload(failId) {
                    const idx = this.failedUploads.findIndex((u) => u.id === failId);
                    if (idx === -1) return;
                    const entry = this.failedUploads.splice(idx, 1)[0];
                    const tempId = 'qf-retry-' + Date.now();
                    this.pendingUploads.push({ id: tempId, url: entry.url, progress: 0 });
                    await this.uploadSingleFile(tempId, entry.file, entry.url);
                },
                removeFailedUpload(failId) {
                    const idx = this.failedUploads.findIndex((u) => u.id === failId);
                    if (idx !== -1) {
                        try { URL.revokeObjectURL(this.failedUploads[idx].url); } catch (e) {}
                        this.failedUploads.splice(idx, 1);
                    }
                },
                removePending(tempId) {
                    const idx = this.pendingUploads.findIndex((u) => u.id === tempId);
                    if (idx !== -1) {
                        try { URL.revokeObjectURL(this.pendingUploads[idx].url); } catch (e) {}
                        this.pendingUploads.splice(idx, 1);
                    }
                }
            }"
            data-qf-photo-count="{{ $qfPhotoCount }}"
            @keydown.escape.window="$wire.closeQuickFillModal()"
            @click.self="$wire.closeQuickFillModal()"
            @paste="handlePaste($event)"
            @dragover.prevent="isDraggingPhoto = true"
            @dragleave.self="isDraggingPhoto = false"
            @drop.prevent="isDraggingPhoto = false; handleFileList($event.dataTransfer?.files)"
            role="dialog"
            aria-modal="true"
            aria-label="Quick Fill Order"
        >
            <div class="erp-qf-sheet" :class="isDraggingPhoto ? 'is-drag-over' : ''">
                <div class="erp-qf-handle" aria-hidden="true"></div>

                <div class="erp-qf-header">
                    <h2 class="erp-qf-title">
                        @if ($this->quickFillStep === 'preview')
                            ⚡ Quick Fill Preview
                        @else
                            ⚡ Quick Fill Order
                        @endif
                    </h2>
                    <button
                        type="button"
                        class="erp-qf-close"
                        wire:click="closeQuickFillModal"
                        aria-label="Close Quick Fill"
                    >
                        ✕
                    </button>
                </div>

                @if ($this->quickFillStep === 'input')
                    <div class="erp-qf-body">
                        <div class="erp-qf-paste-bar" style="flex-wrap:wrap;gap:6px;">
                            <span class="erp-qf-hint">Paste message or insert template</span>
                            <div style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                <button type="button" class="erp-qf-paste-btn" @click="insertTemplate()">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5.5 3.75h9a1.5 1.5 0 0 1 1.5 1.5v9.5a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 4 14.75v-9.5a1.5 1.5 0 0 1 1.5-1.5Zm1.75 4h5.5m-5.5 3h5.5m-5.5 3h3.25" />
                                    </svg>
                                    <span>Use template</span>
                                </button>
                                <button type="button" class="erp-qf-paste-btn" @click="pasteFromClipboard()">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 3.75h5a1 1 0 0 1 1 1v1h-7v-1a1 1 0 0 1 1-1Zm-1.75 2H5a1.5 1.5 0 0 0-1.5 1.5v8.5A1.5 1.5 0 0 0 5 17.25h10a1.5 1.5 0 0 0 1.5-1.5v-8.5a1.5 1.5 0 0 0-1.5-1.5h-.75" />
                                    </svg>
                                    <span>Paste</span>
                                </button>
                            </div>
                        </div>

                        <p x-show="clipboardError" x-text="clipboardError" class="erp-qf-clip-msg"></p>

                        <textarea
                            x-ref="qfTextarea"
                            x-model="rawText"
                            rows="9"
                            class="erp-qf-textarea"
                            placeholder="{{ $placeholderExample }}"
                            dir="auto"
                        ></textarea>

                        {{-- Color Sample Photo Upload (Camera / Gallery / Ctrl+V / Drag & Drop) --}}
                        <div class="erp-qf-photo-section">
                            <input
                                type="file"
                                accept="image/*"
                                multiple
                                x-ref="qfPhotoInput"
                                class="erp-qf-sr-only"
                                @change="handleFileList($event.target.files); $event.target.value = ''"
                            >
                            <div class="erp-qf-photo-bar">
                                <button
                                    type="button"
                                    class="erp-qf-photo-btn"
                                    @click="$refs.qfPhotoInput?.click()"
                                    :disabled="({{ $qfPhotoCount }} + uploadingCount) >= maxPhotos"
                                >
                                    <span>📷 Add color sample photo</span>
                                    @if ($qfPhotoCount > 0)
                                        <span class="erp-qf-photo-count">{{ $qfPhotoCount }}/{{ $qfMaxPhotos }}</span>
                                    @endif
                                </button>
                                <span class="erp-qf-photo-tip">Paste (Ctrl+V) or drop image · max {{ $qfMaxPhotos }}</span>
                            </div>

                            @if (filled($this->quickFillPhotoError))
                                <p class="erp-qf-photo-err" role="alert">{{ $this->quickFillPhotoError }}</p>
                            @endif
                            <p x-show="photoClientError" x-text="photoClientError" class="erp-qf-photo-err" role="alert"></p>

                            <div class="erp-qf-photo-cards" x-show="{{ $qfPhotoCount }} > 0 || pendingUploads.length > 0 || failedUploads.length > 0">
                                @foreach ($qfPhotos as $photoId => $photoFile)
                                    @php
                                        $thumbUrl = null;
                                        try {
                                            $thumbUrl = method_exists($photoFile, 'temporaryUrl') ? $photoFile->temporaryUrl() : null;
                                        } catch (\Throwable $e) {
                                            $thumbUrl = null;
                                        }
                                        $photoName = $qfPhotoMeta[$photoId]['name'] ?? 'Color sample';
                                        $photoSize = $qfPhotoMeta[$photoId]['size_label'] ?? '';
                                    @endphp
                                    <div class="erp-qf-photo-card is-attached" wire:key="qf-thumb-{{ $photoId }}">
                                        <div class="erp-qf-thumb">
                                            @if ($thumbUrl)
                                                <img src="{{ $thumbUrl }}" alt="{{ $photoName }}">
                                            @else
                                                <span class="erp-qf-thumb-fallback">🖼️</span>
                                            @endif
                                        </div>
                                        <div class="erp-qf-photo-card-info">
                                            <span class="erp-qf-photo-status is-ok">✓ Photo attached</span>
                                            <span class="erp-qf-photo-meta">{{ \Illuminate\Support\Str::limit($photoName, 24) }}@if ($photoSize !== '') · {{ $photoSize }}@endif</span>
                                        </div>
                                        <button
                                            type="button"
                                            class="erp-qf-photo-del"
                                            wire:click="removeQuickFillPhoto('{{ $photoId }}')"
                                            aria-label="Remove photo {{ $photoName }}"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                @endforeach

                                <template x-for="up in pendingUploads" :key="up.id">
                                    <div class="erp-qf-photo-card is-uploading">
                                        <div class="erp-qf-thumb is-uploading">
                                            <img :src="up.url" alt="Uploading color sample">
                                            <div class="erp-qf-thumb-spinner" aria-label="Uploading">
                                                <span class="erp-qf-spin"></span>
                                            </div>
                                        </div>
                                        <div class="erp-qf-photo-card-info">
                                            <span class="erp-qf-photo-status is-loading" x-text="up.progress > 0 ? ('Uploading... ' + up.progress + '%') : 'Uploading...'"></span>
                                        </div>
                                    </div>
                                </template>

                                <template x-for="fail in failedUploads" :key="fail.id">
                                    <div class="erp-qf-photo-card is-failed">
                                        <div class="erp-qf-thumb">
                                            <img :src="fail.url" alt="Failed color sample">
                                        </div>
                                        <button type="button" class="erp-qf-photo-card-info is-retry" @click="retryFailedUpload(fail.id)">
                                            <span class="erp-qf-photo-status is-err">Upload failed - tap to retry</span>
                                            <span class="erp-qf-photo-meta" x-text="fail.name + (fail.sizeLabel ? ' · ' + fail.sizeLabel : '')"></span>
                                        </button>
                                        <button
                                            type="button"
                                            class="erp-qf-photo-del"
                                            @click="removeFailedUpload(fail.id)"
                                            aria-label="Dismiss failed upload"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <div class="erp-qf-footer">
                        <button type="button" class="erp-qf-btn erp-qf-btn--ghost" wire:click="closeQuickFillModal">
                            Cancel
                        </button>
                        <button
                            type="button"
                            class="erp-qf-btn erp-qf-btn--primary"
                            :disabled="!rawText || rawText.trim() === '' || uploadingCount > 0 || parsing"
                            @click="runParse()"
                        >
                            <span x-show="uploadingCount > 0" x-cloak>Uploading photo...</span>
                            <span x-show="uploadingCount === 0 && !parsing">Fill Form</span>
                            <span x-show="uploadingCount === 0 && parsing" x-cloak>Parsing...</span>
                        </button>
                    </div>
                @else
                    @php
                        $previewRows = $this->quickFillParsed['preview'] ?? [];
                        $unmatched = $this->quickFillParsed['unmatched_lines'] ?? [];

                        $checkRows = array_values(array_filter($previewRows, fn ($r): bool => ($r['status'] ?? '') === 'check'));
                        $missingRows = array_values(array_filter($previewRows, fn ($r): bool => ($r['status'] ?? '') === 'missing'));
                        $foundRows = array_values(array_filter($previewRows, fn ($r): bool => ($r['status'] ?? '') === 'found'));

                        $issueRows = array_merge($checkRows, $missingRows);
                        $foundCount = count($foundRows);
                        $needCheckCount = count($checkRows);
                        $notFoundCount = count($missingRows);
                    @endphp
                    <div class="erp-qf-body">
                        {{-- Summary Bar --}}
                        <div class="erp-qf-summary-bar">
                            <span class="is-found">{{ $foundCount }} found</span>
                            <span class="erp-qf-sep" aria-hidden="true">·</span>
                            <span class="is-check">{{ $needCheckCount }} need check</span>
                            <span class="erp-qf-sep" aria-hidden="true">·</span>
                            <span class="is-missing">{{ $notFoundCount }} not found</span>
                        </div>

                        {{-- Issue Rows FIRST (Check & Not Found) --}}
                        @if (count($issueRows) > 0)
                            <div class="erp-qf-preview-list">
                                @foreach ($issueRows as $row)
                                    @php
                                        $status = $row['status'] ?? 'missing';
                                        $icon = $status === 'check' ? '⚠️' : '❌';
                                    @endphp
                                    <div
                                        class="erp-qf-compact-row is-{{ $status }}"
                                        x-data="{ expanded: false }"
                                        @click="expanded = !expanded"
                                    >
                                        <div class="erp-qf-compact-main">
                                            <span class="erp-qf-compact-label">{{ $row['label'] }}</span>
                                            <div class="erp-qf-compact-right">
                                                <span class="erp-qf-compact-val" :class="expanded ? 'is-expanded' : ''">
                                                    {{ filled($row['value'] ?? null) ? $row['value'] : '—' }}
                                                </span>
                                                <span class="erp-qf-compact-icon" aria-label="{{ $status }}">{{ $icon }}</span>
                                            </div>
                                        </div>

                                        @if (filled($row['reason'] ?? null))
                                            <div class="erp-qf-compact-reason is-{{ $status }}">{{ $row['reason'] }}</div>
                                        @endif

                                        @if (! empty($row['photo_ids']))
                                            <div class="erp-qf-preview-photos" @click.stop>
                                                @foreach ($row['photo_ids'] as $pId)
                                                    @if (isset($qfPhotos[$pId]))
                                                        @php
                                                            $pUrl = null;
                                                            try {
                                                                $pUrl = method_exists($qfPhotos[$pId], 'temporaryUrl') ? $qfPhotos[$pId]->temporaryUrl() : null;
                                                            } catch (\Throwable $e) {
                                                                $pUrl = null;
                                                            }
                                                            $assignedIdx = (int) ($qfPhotoMeta[$pId]['item_index'] ?? 0);
                                                        @endphp
                                                        <div class="erp-qf-preview-photo-card" wire:key="qf-prev-issue-{{ $pId }}">
                                                            <div class="erp-qf-thumb">
                                                                @if ($pUrl)
                                                                    <img src="{{ $pUrl }}" alt="Color sample">
                                                                @else
                                                                    <span class="erp-qf-thumb-fallback">🖼️</span>
                                                                @endif
                                                                <button
                                                                    type="button"
                                                                    class="erp-qf-thumb-remove"
                                                                    wire:click="removeQuickFillPhoto('{{ $pId }}')"
                                                                    aria-label="Remove photo"
                                                                >✕</button>
                                                            </div>
                                                            @if (count($qfItemOptions) > 1)
                                                                <select
                                                                    class="erp-qf-photo-item-select"
                                                                    aria-label="Assign photo to item"
                                                                    wire:change="setQuickFillPhotoItem('{{ $pId }}', $event.target.value)"
                                                                >
                                                                    @foreach ($qfItemOptions as $optIdx => $optLabel)
                                                                        <option value="{{ $optIdx }}" @selected($assignedIdx === $optIdx)>For: {{ $optLabel }}</option>
                                                                    @endforeach
                                                                </select>
                                                            @endif
                                                        </div>
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif

                                        @if (! empty($row['candidates']) && $status === 'check' && isset($row['item_index']))
                                            <div class="erp-qf-candidates" @click.stop>
                                                @foreach ($row['candidates'] as $cand)
                                                    <button
                                                        type="button"
                                                        class="erp-qf-cand-btn"
                                                        wire:click="pickQuickFillCandidate({{ (int) $row['item_index'] }}, {{ (int) $cand['id'] }})"
                                                    >
                                                        {{ $cand['code'] }} · {{ $cand['name'] }}
                                                    </button>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        {{-- Collapsible Found Rows --}}
                        @if ($foundCount > 0)
                            <div class="erp-qf-found-group">
                                <button
                                    type="button"
                                    class="erp-qf-found-toggle"
                                    @click="showFoundRows = !showFoundRows"
                                    :aria-expanded="showFoundRows.toString()"
                                >
                                    <span x-text="showFoundRows ? 'Hide {{ $foundCount }} found fields' : 'Show {{ $foundCount }} found fields'"></span>
                                    <svg
                                        viewBox="0 0 20 20"
                                        fill="currentColor"
                                        :class="showFoundRows ? 'is-open' : ''"
                                        aria-hidden="true"
                                    >
                                        <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                                    </svg>
                                </button>

                                <div x-show="showFoundRows || {{ count($issueRows) === 0 ? 'true' : 'false' }}" class="erp-qf-preview-list erp-qf-preview-list--nested">
                                    @foreach ($foundRows as $row)
                                        <div
                                            class="erp-qf-compact-row is-found"
                                            x-data="{ expanded: false }"
                                            @click="expanded = !expanded"
                                        >
                                            <div class="erp-qf-compact-main">
                                                <span class="erp-qf-compact-label">{{ $row['label'] }}</span>
                                                <div class="erp-qf-compact-right">
                                                    <span class="erp-qf-compact-val" :class="expanded ? 'is-expanded' : ''">
                                                        {{ filled($row['value'] ?? null) ? $row['value'] : '—' }}
                                                    </span>
                                                    <span class="erp-qf-compact-icon" aria-label="found">✅</span>
                                                </div>
                                            </div>
                                            @if (filled($row['reason'] ?? null))
                                                <div class="erp-qf-compact-reason is-found">{{ $row['reason'] }}</div>
                                            @endif
                                            @if (! empty($row['photo_ids']))
                                                <div class="erp-qf-preview-photos" @click.stop>
                                                    @foreach ($row['photo_ids'] as $pId)
                                                        @if (isset($qfPhotos[$pId]))
                                                            @php
                                                                $pUrl = null;
                                                                try {
                                                                    $pUrl = method_exists($qfPhotos[$pId], 'temporaryUrl') ? $qfPhotos[$pId]->temporaryUrl() : null;
                                                                } catch (\Throwable $e) {
                                                                    $pUrl = null;
                                                                }
                                                                $assignedIdx = (int) ($qfPhotoMeta[$pId]['item_index'] ?? 0);
                                                            @endphp
                                                            <div class="erp-qf-preview-photo-card" wire:key="qf-prev-found-{{ $pId }}">
                                                                <div class="erp-qf-thumb">
                                                                    @if ($pUrl)
                                                                        <img src="{{ $pUrl }}" alt="Color sample">
                                                                    @else
                                                                        <span class="erp-qf-thumb-fallback">🖼️</span>
                                                                    @endif
                                                                    <button
                                                                        type="button"
                                                                        class="erp-qf-thumb-remove"
                                                                        wire:click="removeQuickFillPhoto('{{ $pId }}')"
                                                                        aria-label="Remove photo"
                                                                    >✕</button>
                                                                </div>
                                                                @if (count($qfItemOptions) > 1)
                                                                    <select
                                                                        class="erp-qf-photo-item-select"
                                                                        aria-label="Assign photo to item"
                                                                        wire:change="setQuickFillPhotoItem('{{ $pId }}', $event.target.value)"
                                                                    >
                                                                        @foreach ($qfItemOptions as $optIdx => $optLabel)
                                                                            <option value="{{ $optIdx }}" @selected($assignedIdx === $optIdx)>For: {{ $optLabel }}</option>
                                                                        @endforeach
                                                                    </select>
                                                                @endif
                                                            </div>
                                                        @endif
                                                    @endforeach
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if (count($unmatched) > 0)
                            <div class="erp-qf-unmatched">
                                <div class="erp-qf-unmatched-title">Not used ({{ count($unmatched) }})</div>
                                <ul>
                                    @foreach ($unmatched as $line)
                                        <li>{{ $line }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>

                    <template x-if="failedUploads.length > 0 && {{ $qfPhotoCount }} === 0">
                        <div class="erp-qf-apply-warn" role="alert">
                            ⚠️ No colour photo will be attached (upload failed). You can still apply the text fields or go Back to retry.
                        </div>
                    </template>

                    <div class="erp-qf-footer">
                        <button type="button" class="erp-qf-btn erp-qf-btn--ghost" :disabled="applying" wire:click="backToQuickFillInput">
                            Back
                        </button>
                        <button
                            type="button"
                            class="erp-qf-btn erp-qf-btn--primary"
                            :disabled="applying || uploadingCount > 0"
                            @click="runApply()"
                        >
                            <span x-show="!applying">Apply to form</span>
                            <span x-show="applying" x-cloak>Applying...</span>
                        </button>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- Highlight filled fields in soft yellow until edited by user --}}
    <script>
        (function () {
            if (window.__erpQuickFillHighlightInit) return;
            window.__erpQuickFillHighlightInit = true;

            window.addEventListener('erp-quickfill-applied', function (event) {
                const fields = (event.detail && event.detail.fields) ? event.detail.fields : [];
                setTimeout(function () {
                    document.querySelectorAll('.erp-qf-highlighted').forEach(function (el) {
                        el.classList.remove('erp-qf-highlighted');
                    });

                    fields.forEach(function (field) {
                        const selectors = [
                            '[id="data.' + field + '"]',
                            '[name="data.' + field + '"]',
                            '[wire\\:model="data.' + field + '"]',
                            '[wire\\:model\\.live="data.' + field + '"]',
                            '[wire\\:model\\.live\\.blur="data.' + field + '"]',
                            '[data-field-wrapper][data-qf-field="' + field + '"]'
                        ];

                        if (field === 'color_photos') {
                            document.querySelectorAll('[data-qf-field="color_photos"]').forEach(function (el) {
                                el.classList.add('erp-qf-highlighted');
                                const clear = function () {
                                    el.classList.remove('erp-qf-highlighted');
                                };
                                el.addEventListener('change', clear, { once: true });
                                el.addEventListener('click', clear, { once: true });
                            });
                            return;
                        }

                        if (field === 'items') {
                            document.querySelectorAll('[id^="data.items."]').forEach(function (el) {
                                if (el.value && String(el.value).trim() !== '') {
                                    markField(el);
                                }
                            });
                            return;
                        }

                        selectors.forEach(function (sel) {
                            document.querySelectorAll(sel).forEach(function (el) {
                                markField(el);
                            });
                        });
                    });
                }, 120);
            });

            function markField(el) {
                const wrapper = el.closest('.fi-input-wrp') || el;
                wrapper.classList.add('erp-qf-highlighted');
                const clear = function () {
                    wrapper.classList.remove('erp-qf-highlighted');
                };
                el.addEventListener('input', clear, { once: true });
                el.addEventListener('change', clear, { once: true });
            }
        })();
    </script>
@endif

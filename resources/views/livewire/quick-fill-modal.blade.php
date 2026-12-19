@php
    $placeholderExample = "নাম - নিখিল চন্দ্র\nফোন - 01718829243\nঠিকানা - ...\nপ্রোডাক্ট - C 13\nকালার - কাঠ কালার\nসাইজ - ৬*৪ ফিট\nকাঠ - মেহেগুনি\nপ্রাইজ - ১০৮০০\nডেলিভারি চার্জ - ১০০০\nএডভান্স - ২০০০";
    $previewRows = $parsed['preview'] ?? [];
    $unmatched = $parsed['unmatched_lines'] ?? [];

    $checkRows = array_values(array_filter($previewRows, fn ($r): bool => ($r['status'] ?? '') === 'check'));
    $missingRows = array_values(array_filter($previewRows, fn ($r): bool => ($r['status'] ?? '') === 'missing'));
    $foundRows = array_values(array_filter($previewRows, fn ($r): bool => ($r['status'] ?? '') === 'found'));

    $issueRows = array_merge($checkRows, $missingRows);
    $foundCount = count($foundRows);
    $needCheckCount = count($checkRows);
    $notFoundCount = count($missingRows);
@endphp

<div
    x-data="{
        open: false,
        rawText: '',
        restoredDraft: false,
        confirmDiscard: false,
        isBusy: false,
        clipboardError: '',
        showFoundRows: false,
        sheetHeightStyle: '',
        draftKey: 'erp_qf_draft_' + @js($userId),

        init() {
            this.$watch('open', (val) => {
                window.__erpQuickFillOpen = !!val;
                if (val) {
                    this.restoreDraftIfEmpty();
                    this.updateViewportHeight();
                    this.$nextTick(() => {
                        if ($wire.step === 'input') {
                            this.$refs.qfTextarea?.focus();
                        }
                    });
                } else {
                    this.confirmDiscard = false;
                    this.clipboardError = '';
                }
            });

            this.$watch('rawText', (val) => {
                try {
                    if (val && val.trim() !== '') {
                        window.sessionStorage.setItem(this.draftKey, val);
                    } else {
                        window.sessionStorage.removeItem(this.draftKey);
                        this.restoredDraft = false;
                    }
                } catch (e) {}
            });

            if (window.visualViewport) {
                const syncVh = () => {
                    if (this.open) this.updateViewportHeight();
                };
                window.visualViewport.addEventListener('resize', syncVh);
                window.visualViewport.addEventListener('scroll', syncVh);
            }
        },

        updateViewportHeight() {
            try {
                if (window.innerWidth < 640 && window.visualViewport) {
                    const vh = Math.max(320, Math.floor(window.visualViewport.height));
                    this.sheetHeightStyle = 'height:' + vh + 'px;max-height:' + vh + 'px;';
                } else {
                    this.sheetHeightStyle = '';
                }
            } catch (e) {
                this.sheetHeightStyle = '';
            }
        },

        restoreDraftIfEmpty() {
            if (this.rawText && this.rawText.trim() !== '') return;
            try {
                const saved = window.sessionStorage.getItem(this.draftKey);
                if (saved && saved.trim() !== '') {
                    this.rawText = saved;
                    this.restoredDraft = true;
                }
            } catch (e) {}
        },

        openModal() {
            this.open = true;
        },

        requestClose() {
            if (this.isBusy) return;
            if (this.rawText && this.rawText.trim() !== '') {
                this.confirmDiscard = true;
                return;
            }
            this.closeNow(false);
        },

        closeNow(clearDraft) {
            if (clearDraft) {
                this.rawText = '';
                this.restoredDraft = false;
                try { window.sessionStorage.removeItem(this.draftKey); } catch (e) {}
            }
            this.confirmDiscard = false;
            this.open = false;
            window.__erpQuickFillOpen = false;
            this.$wire.resetModalState();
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
                    this.restoredDraft = false;
                } else {
                    this.clipboardError = 'Clipboard is empty.';
                }
            } catch (e) {
                this.clipboardError = 'Clipboard blocked — long-press inside the box and tap Paste.';
                this.$refs.qfTextarea?.focus();
            }
        },

        async submitParse() {
            if (this.isBusy || !this.rawText || this.rawText.trim() === '') return;
            this.isBusy = true;
            try {
                await this.$wire.parseText(this.rawText);
            } catch (e) {
                this.clipboardError = 'Could not read this text — please check the format.';
            } finally {
                this.isBusy = false;
            }
        },

        async submitApply() {
            if (this.isBusy) return;
            this.isBusy = true;
            try {
                const ok = await this.$wire.applyToForm();
                if (ok) {
                    this.rawText = '';
                    this.restoredDraft = false;
                    try { window.sessionStorage.removeItem(this.draftKey); } catch (e) {}
                    this.open = false;
                    window.__erpQuickFillOpen = false;
                }
            } finally {
                this.isBusy = false;
            }
        }
    }"
    @erp-open-quick-fill.window="openModal()"
    @keydown.escape.window="if (open) { $event.preventDefault(); requestClose(); }"
>
    {{-- Backdrop does NOT close on click/tap (prevents accidental closes on mobile scroll/keyboard) --}}
    <div
        x-show="open"
        x-cloak
        class="erp-qf-backdrop"
        role="dialog"
        aria-modal="true"
        aria-label="Quick Fill Order"
    >
        <div class="erp-qf-sheet" :style="sheetHeightStyle" @click.stop>
            <div class="erp-qf-handle" aria-hidden="true"></div>

            <div class="erp-qf-header">
                <h2 class="erp-qf-title">
                    @if ($step === 'preview')
                        ⚡ Quick Fill Preview
                    @else
                        ⚡ Quick Fill Order
                    @endif
                </h2>
                <button
                    type="button"
                    class="erp-qf-close"
                    @click="requestClose()"
                    aria-label="Close Quick Fill"
                >
                    ✕
                </button>
            </div>

            {{-- Discard confirmation bar when closing with pasted text --}}
            <div x-show="confirmDiscard" x-cloak class="erp-qf-discard-bar" role="alert">
                <span>Discard pasted text?</span>
                <div class="erp-qf-discard-actions">
                    <button type="button" class="erp-qf-discard-keep" @click="confirmDiscard = false">Keep editing</button>
                    <button type="button" class="erp-qf-discard-yes" @click="closeNow(true)">Discard</button>
                </div>
            </div>

            @if ($step === 'input')
                <div class="erp-qf-body">
                    <div class="erp-qf-paste-bar">
                        <span class="erp-qf-hint">Paste Bangla or English customer message</span>
                        <button type="button" class="erp-qf-paste-btn" @click="pasteFromClipboard()">
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 3.75h5a1 1 0 0 1 1 1v1h-7v-1a1 1 0 0 1 1-1Zm-1.75 2H5a1.5 1.5 0 0 0-1.5 1.5v8.5A1.5 1.5 0 0 0 5 17.25h10a1.5 1.5 0 0 0 1.5-1.5v-8.5a1.5 1.5 0 0 0-1.5-1.5h-.75" />
                            </svg>
                            <span>Paste from clipboard</span>
                        </button>
                    </div>

                    <p x-show="restoredDraft" x-cloak class="erp-qf-restored-note">
                        Restored your last paste
                    </p>

                    <p x-show="clipboardError" x-cloak x-text="clipboardError" class="erp-qf-clip-msg"></p>

                    @if (filled($parseError))
                        <p class="erp-qf-parse-error" role="alert">{{ $parseError }}</p>
                    @endif

                    <textarea
                        x-ref="qfTextarea"
                        x-model="rawText"
                        rows="10"
                        class="erp-qf-textarea"
                        placeholder="{{ $placeholderExample }}"
                        dir="auto"
                    ></textarea>
                </div>

                <div class="erp-qf-footer">
                    <button type="button" class="erp-qf-btn erp-qf-btn--ghost" @click="requestClose()">
                        Cancel
                    </button>
                    <button
                        type="button"
                        class="erp-qf-btn erp-qf-btn--primary"
                        :disabled="isBusy || !rawText || rawText.trim() === ''"
                        @click="submitParse()"
                    >
                        <span x-show="!isBusy">Fill Form</span>
                        <span x-show="isBusy" x-cloak>Parsing...</span>
                    </button>
                </div>
            @else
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

                                    @if (! empty($row['candidates']) && $status === 'check' && isset($row['item_index']))
                                        <div class="erp-qf-candidates" @click.stop>
                                            @foreach ($row['candidates'] as $cand)
                                                <button
                                                    type="button"
                                                    class="erp-qf-cand-btn"
                                                    wire:click="pickCandidate({{ (int) $row['item_index'] }}, {{ (int) $cand['id'] }})"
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

                <div class="erp-qf-footer">
                    <button type="button" class="erp-qf-btn erp-qf-btn--ghost" :disabled="isBusy" wire:click="backToInput">
                        Back
                    </button>
                    <button
                        type="button"
                        class="erp-qf-btn erp-qf-btn--primary"
                        :disabled="isBusy"
                        @click="submitApply()"
                    >
                        <span x-show="!isBusy">Apply to form</span>
                        <span x-show="isBusy" x-cloak>Applying...</span>
                    </button>
                </div>
            @endif
        </div>
    </div>
</div>

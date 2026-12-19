@if ($this->canUseQuickFill())
    {{-- Soft yellow banner after Quick Fill is applied --}}
    @if ($this->quickFillApplied)
        <div class="erp-qf-banner" role="status">
            <div class="erp-qf-banner-main">
                <div class="erp-qf-banner-title">
                    ⚡ Filled by Quick Fill — please check the highlighted fields.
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

    {{-- Quick Fill Modal (Bottom Sheet on Phone, Modal on Desktop) --}}
    @if ($this->quickFillOpen)
        <div
            class="erp-qf-backdrop"
            x-data="{
                clipboardError: '',
                async pasteFromClipboard() {
                    this.clipboardError = '';
                    try {
                        if (!navigator.clipboard || typeof navigator.clipboard.readText !== 'function') {
                            throw new Error('unsupported');
                        }
                        const text = await navigator.clipboard.readText();
                        if (text && text.trim() !== '') {
                            $wire.set('quickFillRawText', text);
                        } else {
                            this.clipboardError = 'Clipboard is empty.';
                        }
                    } catch (e) {
                        this.clipboardError = 'Clipboard blocked — long-press inside the box and tap Paste.';
                        this.$refs.qfTextarea?.focus();
                    }
                }
            }"
            @keydown.escape.window="$wire.closeQuickFillModal()"
            @click.self="$wire.closeQuickFillModal()"
            role="dialog"
            aria-modal="true"
            aria-label="Quick Fill Order"
        >
            <div class="erp-qf-sheet">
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
                        <div class="erp-qf-paste-bar">
                            <span class="erp-qf-hint">Paste Bangla or English order message</span>
                            <button type="button" class="erp-qf-paste-btn" @click="pasteFromClipboard()">
                                Paste from clipboard
                            </button>
                        </div>

                        <p x-show="clipboardError" x-text="clipboardError" class="erp-qf-clip-msg"></p>

                        <textarea
                            x-ref="qfTextarea"
                            wire:model="quickFillRawText"
                            rows="10"
                            class="erp-qf-textarea"
                            placeholder="Paste customer message here"
                            dir="auto"
                        ></textarea>
                    </div>

                    <div class="erp-qf-footer">
                        <button type="button" class="erp-qf-btn erp-qf-btn--ghost" wire:click="closeQuickFillModal">
                            Cancel
                        </button>
                        <button
                            type="button"
                            class="erp-qf-btn erp-qf-btn--primary"
                            wire:click="parseQuickFill"
                            wire:loading.attr="disabled"
                            wire:target="parseQuickFill"
                        >
                            <span wire:loading.remove wire:target="parseQuickFill">Fill Form</span>
                            <span wire:loading wire:target="parseQuickFill">Parsing...</span>
                        </button>
                    </div>
                @else
                    @php
                        $previewRows = $this->quickFillParsed['preview'] ?? [];
                        $unmatched = $this->quickFillParsed['unmatched_lines'] ?? [];
                    @endphp
                    <div class="erp-qf-body">
                        <div class="erp-qf-preview-list">
                            @foreach ($previewRows as $row)
                                @php
                                    $status = $row['status'] ?? 'missing';
                                    $badge = match ($status) {
                                        'found' => '✅ Found',
                                        'check' => '⚠️ Check',
                                        default => '❌ Not found',
                                    };
                                @endphp
                                <div class="erp-qf-preview-row is-{{ $status }}">
                                    <div class="erp-qf-preview-top">
                                        <span class="erp-qf-preview-label">{{ $row['label'] }}</span>
                                        <span class="erp-qf-preview-badge is-{{ $status }}">{{ $badge }}</span>
                                    </div>
                                    <div class="erp-qf-preview-val">
                                        {{ filled($row['value'] ?? null) ? $row['value'] : '—' }}
                                    </div>
                                    @if (filled($row['reason'] ?? null))
                                        <div class="erp-qf-preview-reason">{{ $row['reason'] }}</div>
                                    @endif

                                    @if (! empty($row['candidates']) && $status === 'check' && isset($row['item_index']))
                                        <div class="erp-qf-candidates">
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
                        <button type="button" class="erp-qf-btn erp-qf-btn--ghost" wire:click="backToQuickFillInput">
                            Back
                        </button>
                        <button
                            type="button"
                            class="erp-qf-btn erp-qf-btn--primary"
                            wire:click="applyQuickFill"
                            wire:loading.attr="disabled"
                            wire:target="applyQuickFill"
                        >
                            <span wire:loading.remove wire:target="applyQuickFill">Apply to form</span>
                            <span wire:loading wire:target="applyQuickFill">Applying...</span>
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

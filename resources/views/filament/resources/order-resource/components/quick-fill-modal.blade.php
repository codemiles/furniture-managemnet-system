@if ($this->canUseQuickFill())
    @php
        $checkFields = $this->quickFillCheckFields ?? [];
        $checkCount = count($checkFields);
        $placeholderExample = "নাম - নিখিল চন্দ্র\nফোন - 01718829243\nঠিকানা - ...\nপ্রোডাক্ট - C 13\nকালার - কাঠ কালার\nসাইজ - ৬*৪ ফিট\nকাঠ - মেহেগুনি\nপ্রাইজ - ১০৮০০\nডেলিভারি চার্জ - ১০০০\nএডভান্স - ২০০০";
    @endphp

    {{-- Soft yellow banner after Quick Fill is applied --}}
    @if ($this->quickFillApplied && empty($hideBanner))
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
        <div
            class="erp-qf-backdrop"
            x-data="{
                rawText: @entangle('quickFillRawText'),
                clipboardError: '',
                showFoundRows: false,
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
                            <span class="erp-qf-hint">Paste Bangla or English customer message</span>
                            <button type="button" class="erp-qf-paste-btn" @click="pasteFromClipboard()">
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 3.75h5a1 1 0 0 1 1 1v1h-7v-1a1 1 0 0 1 1-1Zm-1.75 2H5a1.5 1.5 0 0 0-1.5 1.5v8.5A1.5 1.5 0 0 0 5 17.25h10a1.5 1.5 0 0 0 1.5-1.5v-8.5a1.5 1.5 0 0 0-1.5-1.5h-.75" />
                                </svg>
                                <span>Paste from clipboard</span>
                            </button>
                        </div>

                        <p x-show="clipboardError" x-text="clipboardError" class="erp-qf-clip-msg"></p>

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
                        <button type="button" class="erp-qf-btn erp-qf-btn--ghost" wire:click="closeQuickFillModal">
                            Cancel
                        </button>
                        <button
                            type="button"
                            class="erp-qf-btn erp-qf-btn--primary"
                            :disabled="!rawText || rawText.trim() === ''"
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

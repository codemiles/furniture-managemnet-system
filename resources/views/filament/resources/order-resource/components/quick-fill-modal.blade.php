@if ($this->canUseQuickFill())
    @php
        $checkFields = $this->quickFillCheckFields ?? [];
        $checkCount = count($checkFields);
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

    {{-- Isolated Quick Fill Livewire component — wire:ignore prevents parent form morphs from closing or resetting it --}}
    <div wire:ignore>
        @livewire('quick-fill-modal', ['userId' => (int) auth()->id()], key('erp-quick-fill-modal-'.(int) auth()->id()))
    </div>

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

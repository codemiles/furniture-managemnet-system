@php
    use App\Enums\FulfillmentSource;
    use App\Enums\PaymentMethod;

    $isEdit = $this->isEditOrderPage();
    $pageTitle = $isEdit ? 'Edit Order' : 'New Order';
    $primaryLabel = $this->primaryButtonLabel;
    $selectedCustomer = $this->selectedCustomer;
    $useNewCustomer = (bool) ($this->data['use_new_customer'] ?? false);
    $fulfillment = (string) ($this->data['fulfillment_source'] ?? FulfillmentSource::Factory->value);
    $items = (array) ($this->data['items'] ?? []);
    $totals = $this->liveTotals;
    $advanceVal = (float) ($this->data['advance_paid'] ?? 0);
    $advanceMethod = (string) ($this->data['advance_payment_method'] ?? '');
    $orderRefPhotos = (array) ($this->data['reference_files'] ?? []);
    $checkFields = $this->quickFillCheckFields ?? [];
    $checkCount = count($checkFields);
    $errorCount = $errors->count();
    $minDate = $isEdit ? null : \App\Support\ErpDate::nowDhaka()->toDateString();
@endphp

<x-filament-panels::page class="erp-order-form-page">
    <div
        class="erp-of-shell"
        x-data="{
            dirty: false,
            submitting: false,
            menuOpen: false,
            uploadingPhoto: false,
            checkFields: @js($checkFields),

            init() {
                window.addEventListener('beforeunload', (e) => {
                    if (this.dirty && !this.submitting) {
                        e.preventDefault();
                        e.returnValue = '';
                    }
                });
            },

            markDirty() {
                this.dirty = true;
            },

            scrollToFirstCheck() {
                const targets = this.checkFields.length > 0
                    ? this.checkFields
                    : ['advance_payment_method', 'discount', 'customer_id', 'delivery_location'];
                for (const field of targets) {
                    const el = document.querySelector('[data-qf-field=\'' + field + '\'], [id=\'data.' + field + '\']');
                    if (el) {
                        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        setTimeout(() => { try { el.focus(); } catch (e) {} }, 220);
                        return;
                    }
                }
            },

            scrollToFirstError() {
                this.$nextTick(() => {
                    const errEl = document.querySelector('.erp-of-has-error, .erp-of-error-msg');
                    if (errEl) {
                        errEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                });
            },

            async uploadCompressed(event, propName, itemUuid = null) {
                const file = event.target.files?.[0];
                if (!file) return;
                this.uploadingPhoto = true;
                this.dirty = true;

                try {
                    const compressed = await this.compressImage(file, 1600, 0.82);
                    if (itemUuid) {
                        await this.$wire.set('pendingPhotoItemUuid', itemUuid);
                    }
                    this.$wire.upload(
                        propName,
                        compressed,
                        () => { this.uploadingPhoto = false; event.target.value = ''; },
                        () => { this.uploadingPhoto = false; event.target.value = ''; }
                    );
                } catch (e) {
                    this.uploadingPhoto = false;
                    event.target.value = '';
                }
            },

            compressImage(file, maxDim, quality) {
                return new Promise((resolve) => {
                    const reader = new FileReader();
                    reader.onload = (ev) => {
                        const img = new Image();
                        img.onload = () => {
                            let w = img.width;
                            let h = img.height;
                            if (w > maxDim || h > maxDim) {
                                const ratio = Math.min(maxDim / w, maxDim / h);
                                w = Math.max(1, Math.round(w * ratio));
                                h = Math.max(1, Math.round(h * ratio));
                            }
                            const canvas = document.createElement('canvas');
                            canvas.width = w;
                            canvas.height = h;
                            const ctx = canvas.getContext('2d');
                            if (!ctx) { resolve(file); return; }
                            ctx.drawImage(img, 0, 0, w, h);
                            canvas.toBlob((blob) => {
                                if (!blob) { resolve(file); return; }
                                const baseName = (file.name || 'photo').replace(/\.[^.]+$/, '');
                                resolve(new File([blob], baseName + '.jpg', { type: 'image/jpeg' }));
                            }, 'image/jpeg', quality);
                        };
                        img.onerror = () => resolve(file);
                        img.src = ev.target.result;
                    };
                    reader.onerror = () => resolve(file);
                    reader.readAsDataURL(file);
                });
            },
        }"
        @input="markDirty()"
        @change="markDirty()"
        @erp-order-validation-failed.window="submitting = false; scrollToFirstError();"
        @keydown.escape.window="menuOpen = false"
    >
        {{-- 1. TOP BAR ("← New Order" + Phone ⋮ menu) --}}
        <header class="erp-of-topbar">
            <div class="erp-of-topbar-left">
                <a href="{{ $this->ordersIndexUrl }}" class="erp-of-back-btn" aria-label="Back to Orders">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                    </svg>
                </a>
                <h1 class="erp-of-title">{{ $pageTitle }}</h1>
            </div>

            <div class="erp-of-topbar-menu" @click.outside="menuOpen = false">
                <button
                    type="button"
                    class="erp-of-more-btn"
                    aria-label="More options"
                    :aria-expanded="menuOpen.toString()"
                    @click="menuOpen = !menuOpen"
                >
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path d="M10 3a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM10 8.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM11.5 15.5a1.5 1.5 0 1 0-3 0 1.5 1.5 0 0 0 3 0Z" />
                    </svg>
                </button>

                <div x-show="menuOpen" x-cloak class="erp-of-dropdown" role="menu">
                    @if (! $isEdit)
                        <button
                            type="button"
                            class="erp-of-dropdown-item"
                            role="menuitem"
                            @click="menuOpen = false; submitting = true;"
                            wire:click="submitOrderForm(true)"
                        >
                            Create &amp; create another
                        </button>
                    @endif
                    <a href="{{ $this->ordersIndexUrl }}" class="erp-of-dropdown-item" role="menuitem">
                        Cancel
                    </a>
                </div>
            </div>
        </header>

        {{-- 8. Validation Error Summary Banner --}}
        @if ($errorCount > 0)
            <div class="erp-of-alert-error" role="alert">
                <strong>{{ $errorCount }} {{ $errorCount === 1 ? 'field needs' : 'fields need' }} attention</strong>
                <ul>
                    @foreach ($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- 2. QUICK FILL CARD (all sizes) --}}
        @if ($this->canUseQuickFill())
            @if ($this->quickFillApplied)
                <div class="erp-of-qf-card is-applied" role="status">
                    <div class="erp-of-qf-body">
                        <div class="erp-of-qf-top">
                            <span class="erp-of-qf-text">
                                ⚡ Filled by Quick Fill{{ $checkCount > 0 ? " — review {$checkCount} ".($checkCount === 1 ? 'field' : 'fields') : ' — please check highlighted fields' }}
                            </span>
                            @if ($checkCount > 0)
                                <button type="button" class="erp-of-qf-review-btn" @click="scrollToFirstCheck()">
                                    Review ⚠️ {{ $checkCount }}
                                </button>
                            @endif
                        </div>
                        @if (count($this->quickFillWarnings) > 0)
                            <ul class="erp-of-qf-warnings">
                                @foreach ($this->quickFillWarnings as $warn)
                                    <li>⚠️ {{ $warn }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <button type="button" class="erp-of-qf-dismiss" wire:click="dismissQuickFillBanner" aria-label="Dismiss">✕</button>
                </div>
            @else
                <div class="erp-of-qf-card">
                    <span class="erp-of-qf-text">⚡ Got a WhatsApp order? Paste it to fill the form</span>
                    <button type="button" class="erp-of-qf-btn" wire:click="openQuickFillModal">
                        Quick Fill
                    </button>
                </div>
            @endif
        @endif

        {{-- MAIN 2-COLUMN DESKTOP / 1-COLUMN PHONE GRID --}}
        <div class="erp-of-layout">
            {{-- LEFT COLUMN: Sections ① ② ③ --}}
            <div class="erp-of-main">

                {{-- ================= ① CUSTOMER ================= --}}
                <section class="erp-of-card" aria-label="Customer">
                    <div class="erp-of-section-head">
                        <span class="erp-of-step-num">1</span>
                        <h2 class="erp-of-section-title">Customer</h2>
                    </div>

                    <div class="erp-of-card-body">
                        {{-- Customer Picker or Selected Card or Deferred Quick Fill Customer --}}
                        @if ($selectedCustomer)
                            <div class="erp-of-cust-card" data-qf-field="customer_id">
                                <div class="erp-of-cust-avatar" aria-hidden="true">
                                    {{ mb_strtoupper(mb_substr((string) $selectedCustomer->full_name, 0, 1)) }}
                                </div>
                                <div class="erp-of-cust-info">
                                    <div class="erp-of-cust-name">{{ $selectedCustomer->full_name }}</div>
                                    <div class="erp-of-cust-meta">
                                        {{ $selectedCustomer->customer_code }} · {{ $selectedCustomer->primary_phone }}
                                    </div>
                                    @php
                                        $custArea = collect([$selectedCustomer->area_thana, $selectedCustomer->district])->filter()->implode(', ');
                                    @endphp
                                    @if ($custArea !== '')
                                        <div class="erp-of-cust-area">{{ $custArea }}</div>
                                    @endif
                                </div>
                                <button type="button" class="erp-of-link-btn" wire:click="clearSelectedCustomer">
                                    Change
                                </button>
                            </div>
                        @elseif ($useNewCustomer)
                            <div class="erp-of-new-cust-box">
                                <div class="erp-of-new-cust-head">
                                    <span>New Customer (saved on Submit)</span>
                                    <button type="button" class="erp-of-link-btn" wire:click="clearSelectedCustomer">
                                        Pick existing
                                    </button>
                                </div>
                                <div class="erp-of-field-grid">
                                    <label class="erp-of-field">
                                        <span>Customer Name *</span>
                                        <input
                                            type="text"
                                            id="data.new_customer_full_name"
                                            data-qf-field="new_customer_full_name"
                                            wire:model="data.new_customer_full_name"
                                            class="erp-of-input"
                                            required
                                        />
                                    </label>
                                    <label class="erp-of-field">
                                        <span>Phone / WhatsApp *</span>
                                        <input
                                            type="tel"
                                            inputmode="tel"
                                            id="data.new_customer_phone"
                                            data-qf-field="new_customer_phone"
                                            wire:model="data.new_customer_phone"
                                            placeholder="01XXXXXXXXX"
                                            class="erp-of-input"
                                            required
                                        />
                                    </label>
                                    <label class="erp-of-field">
                                        <span>Street Address</span>
                                        <input
                                            type="text"
                                            id="data.new_customer_street_address"
                                            data-qf-field="new_customer_street_address"
                                            wire:model="data.new_customer_street_address"
                                            class="erp-of-input"
                                        />
                                    </label>
                                    <label class="erp-of-field">
                                        <span>Area / Thana</span>
                                        <input
                                            type="text"
                                            id="data.new_customer_area_thana"
                                            data-qf-field="new_customer_area_thana"
                                            wire:model="data.new_customer_area_thana"
                                            class="erp-of-input"
                                        />
                                    </label>
                                    <label class="erp-of-field">
                                        <span>District</span>
                                        <input
                                            type="text"
                                            id="data.new_customer_district"
                                            data-qf-field="new_customer_district"
                                            wire:model="data.new_customer_district"
                                            class="erp-of-input"
                                        />
                                    </label>
                                </div>
                            </div>
                        @else
                            <div class="erp-of-cust-picker {{ $errors->has('data.customer_id') ? 'erp-of-has-error' : '' }}" data-qf-field="customer_id">
                                <div class="erp-of-search-row">
                                    <input
                                        type="search"
                                        wire:model.live.debounce.300ms="customerSearch"
                                        placeholder="Search customer by name, phone or ID..."
                                        class="erp-of-input erp-of-search-input"
                                        aria-label="Search customer"
                                    />
                                    <button
                                        type="button"
                                        class="erp-of-new-cust-btn"
                                        wire:click="$toggle('showNewCustomerForm')"
                                    >
                                        + New
                                    </button>
                                </div>

                                @if ($showNewCustomerForm)
                                    <div class="erp-of-new-cust-box">
                                        <div class="erp-of-new-cust-head">
                                            <span>Add New Customer</span>
                                            <button type="button" class="erp-of-link-btn" wire:click="$set('showNewCustomerForm', false)">Close</button>
                                        </div>
                                        <div class="erp-of-field-grid">
                                            <label class="erp-of-field">
                                                <span>Name *</span>
                                                <input type="text" wire:model="quickNewCustomer.full_name" class="erp-of-input" />
                                                @error('quickNewCustomer.full_name') <span class="erp-of-error-msg">{{ $message }}</span> @enderror
                                            </label>
                                            <label class="erp-of-field">
                                                <span>Phone *</span>
                                                <input type="tel" inputmode="tel" wire:model="quickNewCustomer.primary_phone" placeholder="01XXXXXXXXX" class="erp-of-input" />
                                                @error('quickNewCustomer.primary_phone') <span class="erp-of-error-msg">{{ $message }}</span> @enderror
                                            </label>
                                            <label class="erp-of-field">
                                                <span>Area / Thana</span>
                                                <input type="text" wire:model="quickNewCustomer.area_thana" class="erp-of-input" />
                                            </label>
                                            <label class="erp-of-field">
                                                <span>District</span>
                                                <input type="text" wire:model="quickNewCustomer.district" class="erp-of-input" />
                                            </label>
                                        </div>
                                        <div class="erp-of-inline-end">
                                            <button type="button" class="erp-of-btn erp-of-btn--primary erp-of-btn--sm" wire:click="saveQuickNewCustomer">
                                                Save Customer
                                            </button>
                                        </div>
                                    </div>
                                @else
                                    @php $custResults = $this->customerSearchResults; @endphp
                                    @if (count($custResults) > 0)
                                        <div class="erp-of-cust-list">
                                            @foreach ($custResults as $c)
                                                <button
                                                    type="button"
                                                    class="erp-of-cust-option"
                                                    wire:click="selectCustomer({{ $c['id'] }})"
                                                >
                                                    <span class="erp-of-cust-opt-name">{{ $c['name'] }}</span>
                                                    <span class="erp-of-cust-opt-meta">
                                                        {{ $c['code'] }} · {{ $c['phone'] }}@if ($c['area'] !== '') · {{ $c['area'] }}@endif
                                                    </span>
                                                </button>
                                            @endforeach
                                        </div>
                                    @endif
                                @endif

                                @error('data.customer_id')
                                    <p class="erp-of-error-msg">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        {{-- Delivery Location + Same as customer address checkbox --}}
                        <div class="erp-of-field {{ $errors->has('data.delivery_location') ? 'erp-of-has-error' : '' }}">
                            <div class="erp-of-label-row">
                                <span>Delivery location *</span>
                                @if ($selectedCustomer && $this->formatCustomerAddress($selectedCustomer) !== '')
                                    <label class="erp-of-checkbox-label">
                                        <input type="checkbox" wire:model.live="sameAsCustomerAddress" />
                                        <span>Same as customer address</span>
                                    </label>
                                @endif
                            </div>

                            @if ($sameAsCustomerAddress && $selectedCustomer && $this->formatCustomerAddress($selectedCustomer) !== '')
                                <div class="erp-of-readonly-addr">
                                    {{ $this->data['delivery_location'] }}
                                </div>
                            @else
                                <textarea
                                    id="data.delivery_location"
                                    data-qf-field="delivery_location"
                                    wire:model.live.blur="data.delivery_location"
                                    rows="2"
                                    class="erp-of-textarea"
                                    placeholder="Full delivery address, area / thana, district..."
                                    required
                                ></textarea>
                            @endif

                            @error('data.delivery_location')
                                <p class="erp-of-error-msg">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Fulfillment Source: 2-button segmented control --}}
                        <div class="erp-of-field">
                            <span>Fulfillment source</span>
                            <div class="erp-of-segmented erp-of-segmented--2" role="radiogroup" aria-label="Fulfillment source">
                                <button
                                    type="button"
                                    class="erp-of-seg-btn {{ $fulfillment === FulfillmentSource::Factory->value ? 'is-active' : '' }}"
                                    wire:click="setFulfillmentSource('{{ FulfillmentSource::Factory->value }}')"
                                >
                                    Factory
                                </button>
                                <button
                                    type="button"
                                    class="erp-of-seg-btn {{ $fulfillment === FulfillmentSource::ShowroomStock->value ? 'is-active' : '' }}"
                                    wire:click="setFulfillmentSource('{{ FulfillmentSource::ShowroomStock->value }}')"
                                >
                                    Showroom Stock
                                </button>
                            </div>
                        </div>

                        {{-- Expected Delivery Date: quick chips + date picker + human subtitle --}}
                        <div class="erp-of-field {{ $errors->has('data.expected_delivery_date') ? 'erp-of-has-error' : '' }}">
                            <span>Expected delivery date *</span>
                            <div class="erp-of-date-row">
                                <div class="erp-of-date-chips">
                                    <button type="button" class="erp-of-chip" wire:click="setDeliveryDateDays(7)">+7 days</button>
                                    <button type="button" class="erp-of-chip" wire:click="setDeliveryDateDays(15)">+15 days</button>
                                    <button type="button" class="erp-of-chip" wire:click="setDeliveryDateDays(30)">+30 days</button>
                                </div>
                                <input
                                    type="date"
                                    id="data.expected_delivery_date"
                                    data-qf-field="expected_delivery_date"
                                    wire:model.live="data.expected_delivery_date"
                                    @if ($minDate) min="{{ $minDate }}" @endif
                                    class="erp-of-input erp-of-date-input"
                                    required
                                />
                            </div>
                            @if ($this->formattedDeliveryDate)
                                <div class="erp-of-date-human">{{ $this->formattedDeliveryDate }}</div>
                            @endif
                            @error('data.expected_delivery_date')
                                <p class="erp-of-error-msg">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </section>

                {{-- ================= ② ITEMS ================= --}}
                <section class="erp-of-card" aria-label="Items">
                    <div class="erp-of-section-head">
                        <span class="erp-of-step-num">2</span>
                        <h2 class="erp-of-section-title">Items ({{ count($items) }})</h2>
                    </div>

                    <div class="erp-of-card-body">
                        @foreach ($items as $uuid => $item)
                            @php
                                $itemIndex = $loop->iteration;
                                $modelMeta = $this->itemModelMeta($item);
                                $isCollapsed = (bool) ($collapsedItems[$uuid] ?? false);
                                $qty = max(1, (int) ($item['quantity'] ?? 1));
                                $unitPrice = max(0.0, (float) ($item['unit_price'] ?? 0));
                                $lineTotal = $qty * $unitPrice;
                                $wood = (string) ($item['wood_type'] ?? '');
                                $sizeType = (string) ($item['size_type'] ?? '');
                                $hasNotes = filled($item['custom_notes'] ?? null) || ! empty($expandedNotes[$uuid]);
                                $colorPhotos = (array) ($item['color_photos'] ?? []);
                                $itemRefs = (array) ($item['reference_files'] ?? []);
                            @endphp

                            <div class="erp-of-item-card" wire:key="order-item-{{ $uuid }}" data-qf-field="items">
                                {{-- Item Header --}}
                                <div class="erp-of-item-head" wire:click="toggleItemCollapse('{{ $uuid }}')">
                                    <div class="erp-of-item-head-left">
                                        @if ($modelMeta && $modelMeta['thumb'])
                                            <img src="{{ $modelMeta['thumb'] }}" alt="{{ $modelMeta['name'] }}" class="erp-of-item-thumb" width="36" height="36" loading="lazy" />
                                        @else
                                            <span class="erp-of-item-badge">#{{ $itemIndex }}</span>
                                        @endif

                                        <div class="erp-of-item-head-text">
                                            @if ($modelMeta)
                                                <div class="erp-of-item-title">
                                                    {{ $modelMeta['code'] }} {{ $modelMeta['name'] }}
                                                </div>
                                                <div class="erp-of-item-sub erp-money">
                                                    {{ $qty }} × {{ $this->formatMoney($unitPrice) }} = {{ $this->formatMoney($lineTotal) }}
                                                </div>
                                            @else
                                                <div class="erp-of-item-title is-placeholder">Item #{{ $itemIndex }} — Select model</div>
                                            @endif
                                        </div>
                                    </div>

                                    <div class="erp-of-item-head-right" @click.stop>
                                        @if (count($items) > 1)
                                            <button
                                                type="button"
                                                class="erp-of-item-del"
                                                aria-label="Remove item"
                                                @click="if (confirm('Remove this item from the order?')) $wire.removeOrderItem('{{ $uuid }}')"
                                            >
                                                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                    <path fill-rule="evenodd" d="M8.75 1A2.75 2.75 0 0 0 6 3.75v.443c-.795.077-1.584.176-2.365.298a.75.75 0 1 0 .23 1.482l.149-.022.841 10.518A2.75 2.75 0 0 0 7.596 19h4.807a2.75 2.75 0 0 0 2.742-2.53l.841-10.52.149.023a.75.75 0 0 0 .23-1.482A41.03 41.03 0 0 0 14 4.193V3.75A2.75 2.75 0 0 0 11.25 1h-2.5ZM10 4c.84 0 1.673.025 2.5.075V3.75c0-.69-.56-1.25-1.25-1.25h-2.5c-.69 0-1.25.56-1.25 1.25v.325C8.327 4.025 9.16 4 10 4Z" clip-rule="evenodd" />
                                                </svg>
                                            </button>
                                        @endif
                                        <button
                                            type="button"
                                            class="erp-of-item-chev {{ ! $isCollapsed ? 'is-open' : '' }}"
                                            wire:click="toggleItemCollapse('{{ $uuid }}')"
                                            aria-label="Toggle item details"
                                        >
                                            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </div>
                                </div>

                                @if (! $isCollapsed)
                                    <div class="erp-of-item-body">
                                        {{-- Model Picker Button --}}
                                        <div class="erp-of-field {{ $errors->has("data.items.{$uuid}.product_id") ? 'erp-of-has-error' : '' }}">
                                            <span>Furniture model *</span>
                                            <button
                                                type="button"
                                                class="erp-of-model-trigger"
                                                wire:click="openItemModelPicker('{{ $uuid }}')"
                                            >
                                                @if ($modelMeta)
                                                    <span><strong>{{ $modelMeta['code'] }}</strong> — {{ $modelMeta['name'] }}</span>
                                                    <span class="erp-of-model-change">Change</span>
                                                @else
                                                    <span class="is-placeholder">Search &amp; choose a model...</span>
                                                    <span class="erp-of-model-change">Browse</span>
                                                @endif
                                            </button>
                                            @error("data.items.{$uuid}.product_id")
                                                <p class="erp-of-error-msg">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        {{-- Quantity Stepper + Unit Price --}}
                                        <div class="erp-of-qty-price-row">
                                            <div class="erp-of-field">
                                                <span>Quantity *</span>
                                                <div class="erp-of-stepper">
                                                    <button type="button" class="erp-of-step-btn" wire:click="stepItemQuantity('{{ $uuid }}', -1)" aria-label="Decrease quantity">−</button>
                                                    <input
                                                        type="number"
                                                        inputmode="numeric"
                                                        min="1"
                                                        id="data.items.{{ $uuid }}.quantity"
                                                        wire:model.live.blur="data.items.{{ $uuid }}.quantity"
                                                        class="erp-of-step-input"
                                                    />
                                                    <button type="button" class="erp-of-step-btn" wire:click="stepItemQuantity('{{ $uuid }}', 1)" aria-label="Increase quantity">+</button>
                                                </div>
                                            </div>

                                            <div class="erp-of-field">
                                                <span>Unit price *</span>
                                                <div class="erp-of-money-wrap">
                                                    <span class="erp-of-taka erp-money">৳</span>
                                                    <input
                                                        type="number"
                                                        inputmode="decimal"
                                                        step="0.01"
                                                        min="0"
                                                        id="data.items.{{ $uuid }}.unit_price"
                                                        wire:model.live.blur="data.items.{{ $uuid }}.unit_price"
                                                        placeholder="0"
                                                        class="erp-of-input erp-of-money-input"
                                                    />
                                                </div>
                                            </div>
                                        </div>

                                        {{-- Wood & Size Segmented Controls --}}
                                        <div class="erp-of-field-grid">
                                            <div class="erp-of-field">
                                                <span>Wood</span>
                                                <div class="erp-of-segmented erp-of-segmented--2">
                                                    <button
                                                        type="button"
                                                        class="erp-of-seg-btn {{ $wood === 'Shegun' ? 'is-active' : '' }}"
                                                        wire:click="setItemWood('{{ $uuid }}', 'Shegun')"
                                                    >
                                                        Shegun
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="erp-of-seg-btn {{ $wood === 'Meheguni' ? 'is-active' : '' }}"
                                                        wire:click="setItemWood('{{ $uuid }}', 'Meheguni')"
                                                    >
                                                        Meheguni
                                                    </button>
                                                </div>
                                            </div>

                                            <div class="erp-of-field">
                                                <span>Size</span>
                                                <div class="erp-of-segmented erp-of-segmented--2">
                                                    <button
                                                        type="button"
                                                        class="erp-of-seg-btn {{ $sizeType === 'Regular' ? 'is-active' : '' }}"
                                                        wire:click="setItemSizeType('{{ $uuid }}', 'Regular')"
                                                    >
                                                        Regular
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="erp-of-seg-btn {{ $sizeType === 'Custom' ? 'is-active' : '' }}"
                                                        wire:click="setItemSizeType('{{ $uuid }}', 'Custom')"
                                                    >
                                                        Custom
                                                    </button>
                                                </div>
                                            </div>
                                        </div>

                                        @if ($sizeType === 'Custom')
                                            <label class="erp-of-field {{ $errors->has("data.items.{$uuid}.custom_size") ? 'erp-of-has-error' : '' }}">
                                                <span>Custom size *</span>
                                                <input
                                                    type="text"
                                                    id="data.items.{{ $uuid }}.custom_size"
                                                    wire:model.live.blur="data.items.{{ $uuid }}.custom_size"
                                                    placeholder="e.g. 7 x 5 ft"
                                                    class="erp-of-input"
                                                    required
                                                />
                                                @error("data.items.{$uuid}.custom_size")
                                                    <p class="erp-of-error-msg">{{ $message }}</p>
                                                @enderror
                                            </label>
                                        @endif

                                        {{-- Color / Polish --}}
                                        <label class="erp-of-field">
                                            <span>Color / Polish</span>
                                            <input
                                                type="text"
                                                id="data.items.{{ $uuid }}.polish_color"
                                                wire:model.live.blur="data.items.{{ $uuid }}.polish_color"
                                                placeholder="e.g. Dark Walnut, Natural Lacquer"
                                                class="erp-of-input"
                                            />
                                        </label>

                                        {{-- Notes (collapsed under "+ Add notes" if empty) --}}
                                        @if ($hasNotes)
                                            <label class="erp-of-field">
                                                <span>Notes</span>
                                                <textarea
                                                    id="data.items.{{ $uuid }}.custom_notes"
                                                    wire:model.live.blur="data.items.{{ $uuid }}.custom_notes"
                                                    rows="2"
                                                    class="erp-of-textarea"
                                                    placeholder="Any custom instructions for factory..."
                                                ></textarea>
                                            </label>
                                        @else
                                            <div>
                                                <button type="button" class="erp-of-subtle-link" wire:click="expandItemNotes('{{ $uuid }}')">
                                                    + Add notes
                                                </button>
                                            </div>
                                        @endif

                                        {{-- Compact Photo Buttons (Camera + Gallery, NO Drag & Drop boxes) --}}
                                        <div class="erp-of-photo-bar">
                                            <label class="erp-of-photo-btn">
                                                <input
                                                    type="file"
                                                    accept="image/*"
                                                    class="erp-of-sr-only"
                                                    @change="uploadCompressed($event, 'pendingColorPhoto', '{{ $uuid }}')"
                                                />
                                                <span>📷 Color photo</span>
                                            </label>

                                            <label class="erp-of-photo-btn">
                                                <input
                                                    type="file"
                                                    accept="image/*"
                                                    class="erp-of-sr-only"
                                                    @change="uploadCompressed($event, 'pendingItemRefPhoto', '{{ $uuid }}')"
                                                />
                                                <span>📷 Reference photos</span>
                                            </label>

                                            <span x-show="uploadingPhoto" x-cloak class="erp-of-uploading-tag">Uploading...</span>
                                        </div>

                                        @if (count($colorPhotos) > 0 || count($itemRefs) > 0)
                                            <div class="erp-of-thumbs-row">
                                                @foreach ($colorPhotos as $pIdx => $path)
                                                    <div class="erp-of-thumb-chip">
                                                        <span>Color #{{ $pIdx + 1 }}</span>
                                                        <button type="button" wire:click="removeItemPhoto('{{ $uuid }}', 'color_photos', {{ $pIdx }})" aria-label="Remove color photo">✕</button>
                                                    </div>
                                                @endforeach
                                                @foreach ($itemRefs as $pIdx => $path)
                                                    <div class="erp-of-thumb-chip">
                                                        <span>Ref #{{ $pIdx + 1 }}</span>
                                                        <button type="button" wire:click="removeItemPhoto('{{ $uuid }}', 'reference_files', {{ $pIdx }})" aria-label="Remove reference photo">✕</button>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                @endif

                                {{-- Item Line Total Footer --}}
                                <div class="erp-of-item-footer erp-money">
                                    {{ $qty }} × {{ $this->formatMoney($unitPrice) }} = <strong>{{ $this->formatMoney($lineTotal) }}</strong>
                                </div>
                            </div>
                        @endforeach

                        {{-- "+ Add another item" dashed full-width button --}}
                        <button type="button" class="erp-of-add-item-btn" wire:click="addOrderItem">
                            + Add another item
                        </button>

                        {{-- Order-level reference photos --}}
                        <div class="erp-of-order-refs">
                            <label class="erp-of-photo-btn">
                                <input
                                    type="file"
                                    accept="image/*"
                                    class="erp-of-sr-only"
                                    @change="uploadCompressed($event, 'pendingOrderRefPhoto')"
                                />
                                <span>📷 Add order reference photos</span>
                            </label>

                            @if (count($orderRefPhotos) > 0)
                                <div class="erp-of-thumbs-row">
                                    @foreach ($orderRefPhotos as $oIdx => $path)
                                        <div class="erp-of-thumb-chip">
                                            <span>Order photo #{{ $oIdx + 1 }}</span>
                                            <button type="button" wire:click="removeOrderRefPhoto({{ $oIdx }})" aria-label="Remove order photo">✕</button>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </section>

                {{-- ================= ③ PAYMENT ================= --}}
                <section class="erp-of-card" aria-label="Payment">
                    <div class="erp-of-section-head">
                        <span class="erp-of-step-num">3</span>
                        <h2 class="erp-of-section-title">Payment</h2>
                    </div>

                    <div class="erp-of-card-body">
                        <div class="erp-of-money-grid">
                            <label class="erp-of-field">
                                <span>Discount</span>
                                <div class="erp-of-money-wrap">
                                    <span class="erp-of-taka erp-money">৳</span>
                                    <input
                                        type="number"
                                        inputmode="decimal"
                                        step="0.01"
                                        min="0"
                                        id="data.discount"
                                        data-qf-field="discount"
                                        wire:model.live.blur="data.discount"
                                        placeholder="0"
                                        class="erp-of-input erp-of-money-input"
                                    />
                                </div>
                            </label>

                            <label class="erp-of-field">
                                <span>Delivery charge</span>
                                <div class="erp-of-money-wrap">
                                    <span class="erp-of-taka erp-money">৳</span>
                                    <input
                                        type="number"
                                        inputmode="decimal"
                                        step="0.01"
                                        min="0"
                                        id="data.delivery_charge"
                                        data-qf-field="delivery_charge"
                                        wire:model.live.blur="data.delivery_charge"
                                        placeholder="0"
                                        class="erp-of-input erp-of-money-input"
                                    />
                                </div>
                            </label>

                            <label class="erp-of-field">
                                <span>Advance</span>
                                <div class="erp-of-money-wrap">
                                    <span class="erp-of-taka erp-money">৳</span>
                                    <input
                                        type="number"
                                        inputmode="decimal"
                                        step="0.01"
                                        min="0"
                                        id="data.advance_paid"
                                        data-qf-field="advance_paid"
                                        wire:model.live.blur="data.advance_paid"
                                        placeholder="0"
                                        class="erp-of-input erp-of-money-input"
                                    />
                                </div>
                            </label>
                        </div>

                        @if ($advanceVal > 0)
                            <div
                                class="erp-of-field {{ $errors->has('data.advance_payment_method') ? 'erp-of-has-error' : '' }}"
                                id="data.advance_payment_method"
                                data-qf-field="advance_payment_method"
                            >
                                <span>Advance payment method *</span>
                                <div class="erp-of-segmented erp-of-segmented--4">
                                    @foreach (PaymentMethod::cases() as $pm)
                                        <button
                                            type="button"
                                            class="erp-of-seg-btn {{ $advanceMethod === $pm->value ? 'is-active' : '' }}"
                                            wire:click="setAdvanceMethod('{{ $pm->value }}')"
                                        >
                                            {{ $pm->label() }}
                                        </button>
                                    @endforeach
                                </div>
                                @error('data.advance_payment_method')
                                    <p class="erp-of-error-msg">{{ $message }}</p>
                                @enderror
                            </div>

                            <label class="erp-of-field">
                                <span>TrxID / Reference (optional)</span>
                                <input
                                    type="text"
                                    wire:model.live.blur="data.advance_reference_note"
                                    placeholder="e.g. bKash TrxID..."
                                    class="erp-of-input"
                                />
                            </label>
                        @endif

                        {{-- Mobile/Inline Summary Box --}}
                        <div class="erp-of-summary-box erp-of-mobile-summary">
                            <div class="erp-of-sum-row">
                                <span>Sub-total</span>
                                <span class="erp-money">{{ $this->formatMoney($totals['sub_total']) }}</span>
                            </div>
                            @if ($totals['discount'] > 0)
                                <div class="erp-of-sum-row">
                                    <span>Discount</span>
                                    <span class="erp-money">− {{ $this->formatMoney($totals['discount']) }}</span>
                                </div>
                            @endif
                            <div class="erp-of-sum-row">
                                <span>Delivery</span>
                                <span class="erp-money">{{ $this->formatMoney($totals['delivery']) }}</span>
                            </div>
                            <div class="erp-of-sum-row is-grand">
                                <span>Grand Total</span>
                                <span class="erp-money">{{ $this->formatMoney($totals['grand_total']) }}</span>
                            </div>
                            <div class="erp-of-sum-row">
                                <span>Advance</span>
                                <span class="erp-money is-paid">{{ $this->formatMoney($totals['advance']) }}</span>
                            </div>
                            <div class="erp-of-sum-row is-due">
                                <span>Due</span>
                                <span class="erp-money {{ $totals['due'] > 0 ? 'is-warning' : 'is-paid' }}">{{ $this->formatMoney($totals['due']) }}</span>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            {{-- RIGHT COLUMN (Desktop/Tablet >= 1024px): Sticky Summary Panel --}}
            <aside class="erp-of-sidebar" aria-label="Order summary">
                <div class="erp-of-sticky-panel">
                    <h2 class="erp-of-side-title">Order Summary</h2>

                    @if ($selectedCustomer)
                        <div class="erp-of-mini-cust">
                            <div class="erp-of-mini-cust-name">{{ $selectedCustomer->full_name }}</div>
                            <div class="erp-of-mini-cust-sub">{{ $selectedCustomer->customer_code }} · {{ $selectedCustomer->primary_phone }}</div>
                        </div>
                    @elseif ($useNewCustomer && filled($this->data['new_customer_full_name'] ?? null))
                        <div class="erp-of-mini-cust">
                            <div class="erp-of-mini-cust-name">{{ $this->data['new_customer_full_name'] }}</div>
                            <div class="erp-of-mini-cust-sub">New customer · {{ $this->data['new_customer_phone'] ?? '' }}</div>
                        </div>
                    @endif

                    <div class="erp-of-side-count">
                        {{ $totals['item_count'] }} {{ $totals['item_count'] === 1 ? 'item' : 'items' }} · {{ $totals['total_qty'] }} pcs
                    </div>

                    <div class="erp-of-summary-box">
                        <div class="erp-of-sum-row">
                            <span>Sub-total</span>
                            <span class="erp-money">{{ $this->formatMoney($totals['sub_total']) }}</span>
                        </div>
                        @if ($totals['discount'] > 0)
                            <div class="erp-of-sum-row">
                                <span>Discount</span>
                                <span class="erp-money">− {{ $this->formatMoney($totals['discount']) }}</span>
                            </div>
                        @endif
                        <div class="erp-of-sum-row">
                            <span>Delivery</span>
                            <span class="erp-money">{{ $this->formatMoney($totals['delivery']) }}</span>
                        </div>
                        <div class="erp-of-sum-row is-grand">
                            <span>Grand Total</span>
                            <span class="erp-money">{{ $this->formatMoney($totals['grand_total']) }}</span>
                        </div>
                        <div class="erp-of-sum-row">
                            <span>Advance</span>
                            <span class="erp-money is-paid">{{ $this->formatMoney($totals['advance']) }}</span>
                        </div>
                        <div class="erp-of-sum-row is-due">
                            <span>Due</span>
                            <span class="erp-money {{ $totals['due'] > 0 ? 'is-warning' : 'is-paid' }}">{{ $this->formatMoney($totals['due']) }}</span>
                        </div>
                    </div>

                    <div class="erp-of-side-actions">
                        <button
                            type="button"
                            class="erp-of-btn erp-of-btn--primary"
                            @click="submitting = true"
                            wire:click="submitOrderForm(false)"
                            wire:loading.attr="disabled"
                            wire:target="submitOrderForm,create,save"
                        >
                            <span wire:loading.remove wire:target="submitOrderForm,create,save">{{ $primaryLabel }}</span>
                            <span wire:loading wire:target="submitOrderForm,create,save">Saving...</span>
                        </button>

                        @if (! $isEdit)
                            <button
                                type="button"
                                class="erp-of-btn erp-of-btn--secondary"
                                @click="submitting = true"
                                wire:click="submitOrderForm(true)"
                                wire:loading.attr="disabled"
                                wire:target="submitOrderForm,create"
                            >
                                Create &amp; create another
                            </button>
                        @endif

                        <a href="{{ $this->ordersIndexUrl }}" class="erp-of-cancel-link">
                            Cancel
                        </a>
                    </div>
                </div>
            </aside>
        </div>

        {{-- 7. PHONE STICKY BOTTOM ACTION BAR (< 1024px) --}}
        <div class="erp-of-sticky-bar-phone">
            <div class="erp-of-sticky-totals erp-money">
                <div class="erp-of-sticky-grand">Total {{ $this->formatMoney($totals['grand_total']) }}</div>
                <div class="erp-of-sticky-due {{ $totals['due'] > 0 ? 'is-warning' : 'is-paid' }}">
                    Due {{ $this->formatMoney($totals['due']) }}
                </div>
            </div>

            <button
                type="button"
                class="erp-of-btn erp-of-btn--primary erp-of-sticky-submit"
                @click="submitting = true"
                wire:click="submitOrderForm(false)"
                wire:loading.attr="disabled"
                wire:target="submitOrderForm,create,save"
            >
                <span wire:loading.remove wire:target="submitOrderForm,create,save">{{ $primaryLabel }}</span>
                <span wire:loading wire:target="submitOrderForm,create,save">Saving...</span>
            </button>
        </div>

        {{-- Searchable Model Picker Modal / Bottom Sheet --}}
        @if ($activeItemPickerUuid)
            <div class="erp-of-picker-backdrop" @click.self="$wire.closeItemModelPicker()" role="dialog" aria-modal="true" aria-label="Select furniture model">
                <div class="erp-of-picker-sheet">
                    <div class="erp-of-picker-head">
                        <h3>Select Furniture Model</h3>
                        <button type="button" class="erp-of-picker-close" wire:click="closeItemModelPicker" aria-label="Close">✕</button>
                    </div>
                    <div class="erp-of-picker-search">
                        <input
                            type="search"
                            wire:model.live.debounce.250ms="itemModelSearch"
                            placeholder="Search model name, code or category..."
                            class="erp-of-input"
                            autofocus
                        />
                    </div>
                    <div class="erp-of-picker-list">
                        @forelse ($this->catalogSearchOptions as $opt)
                            <button
                                type="button"
                                class="erp-of-picker-opt"
                                wire:click="selectItemModel('{{ $activeItemPickerUuid }}', {{ $opt['id'] }})"
                            >
                                @if ($opt['thumb'])
                                    <img src="{{ $opt['thumb'] }}" alt="{{ $opt['name'] }}" class="erp-of-picker-thumb" width="44" height="44" loading="lazy" />
                                @else
                                    <span class="erp-of-picker-thumb-ph" aria-hidden="true">🪑</span>
                                @endif
                                <div class="erp-of-picker-mid">
                                    <div class="erp-of-picker-name">{{ $opt['name'] }}</div>
                                    <div class="erp-of-picker-sub">
                                        {{ $opt['code'] }}
                                        @if ($opt['stock'] !== null)
                                            · <span class="{{ $opt['stock'] > 0 ? 'is-paid' : 'is-danger' }}">{{ $opt['stock'] }} available</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="erp-of-picker-price erp-money">{{ $opt['price_formatted'] }}</div>
                            </button>
                        @empty
                            <div class="erp-of-picker-empty">No active models match your search.</div>
                        @endforelse
                    </div>
                </div>
            </div>
        @endif

        {{-- Quick Fill Modal (Banner already rendered cleanly in top Quick Fill card above) --}}
        @include('filament.resources.order-resource.components.quick-fill-modal', ['hideBanner' => true])
    </div>
</x-filament-panels::page>

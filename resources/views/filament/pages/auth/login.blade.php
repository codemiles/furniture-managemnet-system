<x-filament-panels::page.simple class="erp-login-page">
    <div
        class="erp-login-shell"
        x-data="{
            submitting: false,
            async submitLogin() {
                if (this.submitting) return;
                this.submitting = true;
                try {
                    await this.$wire.authenticate();
                } finally {
                    this.submitting = false;
                }
            }
        }"
    >
        {{-- Brand Header --}}
        <div class="erp-login-brand">
            <img
                src="{{ asset('images/logo.jpg') }}"
                alt="{{ config('erp.company_name', 'Rahima Enterprise') }}"
                class="erp-login-logo"
                width="56"
                height="56"
            >
            <h1 class="erp-login-brand-name">{{ config('erp.company_name', 'RAHIMA ENTERPRISE') }}</h1>
            <p class="erp-login-brand-sub">Sign in to Furniture ERP</p>
        </div>

        {{-- Single Clean Form Card --}}
        <div class="erp-login-card">
            <div class="erp-login-card-accent" aria-hidden="true"></div>

            <div class="erp-login-card-body">
                @if (session('status'))
                    <div class="erp-login-status" role="status">
                        {{ session('status') }}
                    </div>
                @endif

                <form id="form" class="erp-login-form" @submit.prevent="submitLogin()" novalidate>
                    {{ $this->form }}

                    @if ($errors->any())
                        <div class="erp-login-error-box" role="alert">
                            {{ $errors->first() }}
                        </div>
                    @endif

                    <button
                        type="submit"
                        class="erp-login-submit-btn"
                        :disabled="submitting"
                        wire:loading.attr="disabled"
                        wire:target="authenticate"
                    >
                        <span x-show="!submitting">Sign in</span>
                        <span x-show="submitting" x-cloak>Signing in...</span>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        (function () {
            if (window.__erpLogin419Bound) return;
            window.__erpLogin419Bound = true;
            document.addEventListener('livewire:init', function () {
                if (window.Livewire && typeof window.Livewire.hook === 'function') {
                    window.Livewire.hook('request', function (ctx) {
                        if (ctx && typeof ctx.fail === 'function') {
                            ctx.fail(function (f) {
                                if (f && f.status === 419) {
                                    if (typeof f.preventDefault === 'function') f.preventDefault();
                                    window.location.reload();
                                }
                            });
                        }
                    });
                }
            });
        })();
    </script>
</x-filament-panels::page.simple>

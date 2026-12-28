@php
    $meta = $this->profileMeta;
    $minLen = (int) $meta['min_password_length'];
    $contactLine = collect([$meta['phone'], $meta['email']])->filter()->implode(' · ');
@endphp

<x-filament-panels::page class="erp-profile-page">
    <div
        class="erp-profile-container"
        aria-label="Profile Information"
        x-data="{
            avatarPreview: null,
            avatarUploading: false,
            avatarError: '',
            confirmSignOutOpen: false,

            showCurrentPwd: false,
            showNewPwd: false,
            showConfirmPwd: false,
            currentPwd: @entangle('currentPassword'),
            newPwd: @entangle('newPassword'),
            confirmPwd: @entangle('newPasswordConfirmation'),
            minLen: @js($minLen),

            isStandalone: false,
            isIos: false,
            deferredPrompt: null,
            pushState: @js(app(\App\Services\WebPushService::class)->isConfigured() ? 'off' : 'not_configured'),
            pushBusy: false,
            pushFeedback: '',
            pushFeedbackIsError: false,
            pushErrorReason: '',
            phoneSetupOpen: false,

            init() {
                try {
                    this.isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
                    this.isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
                    const syncPush = () => {
                        if (window.ErpPush) {
                            window.ErpPush.syncIfGranted().then((s) => {
                                this.pushState = s;
                                this.pushErrorReason = window.ErpPush.getLastError ? window.ErpPush.getLastError() : '';
                            });
                        }
                    };
                    setTimeout(syncPush, 200);
                    window.addEventListener('erp-push-state-changed', (e) => {
                        if (e.detail && e.detail.state) this.pushState = e.detail.state;
                        if (e.detail && typeof e.detail.error === 'string') this.pushErrorReason = e.detail.error;
                    });
                    window.addEventListener('beforeinstallprompt', (e) => {
                        e.preventDefault();
                        this.deferredPrompt = e;
                    });
                    window.addEventListener('appinstalled', () => {
                        this.isStandalone = true;
                        this.deferredPrompt = null;
                    });
                } catch (e) {}
            },

            get ruleLen() { return (this.newPwd || '').length >= this.minLen; },
            get passwordsMatch() {
                return (this.newPwd || '').length > 0 && this.newPwd === this.confirmPwd;
            },
            get canSavePassword() {
                return (this.currentPwd || '').length > 0 && this.ruleLen && this.passwordsMatch;
            },

            async handleAvatarFile(event) {
                const file = event.target.files?.[0];
                if (!file) return;
                this.avatarError = '';

                if (!file.type.startsWith('image/')) {
                    this.avatarError = 'Please select a valid image file.';
                    event.target.value = '';
                    return;
                }

                this.avatarUploading = true;

                try {
                    const compressed = await this.compressImage(file, 600, 0.84);
                    this.avatarPreview = URL.createObjectURL(compressed);
                    this.$wire.upload(
                        'avatarUpload',
                        compressed,
                        () => { this.avatarUploading = false; },
                        () => {
                            this.avatarUploading = false;
                            this.avatarError = 'Photo upload failed. Please try a smaller image.';
                        }
                    );
                } catch (e) {
                    this.avatarUploading = false;
                    this.avatarError = 'Could not read that photo. Please try another.';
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
                                const baseName = (file.name || 'avatar').replace(/\.[^.]+$/, '');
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

            clearLocalAvatar() {
                if (this.avatarPreview) {
                    URL.revokeObjectURL(this.avatarPreview);
                    this.avatarPreview = null;
                }
                this.avatarError = '';
                if (this.$refs.avatarInput) {
                    this.$refs.avatarInput.value = '';
                }
                this.$wire.cancelAvatarUpload();
            },

            async triggerInstall() {
                if (!this.deferredPrompt) return;
                this.deferredPrompt.prompt();
                try {
                    await this.deferredPrompt.userChoice;
                } catch (e) {}
                this.deferredPrompt = null;
            },

            async enablePush() {
                if (!window.ErpPush || this.pushBusy) return;
                this.pushBusy = true;
                this.pushFeedback = '';
                this.pushFeedbackIsError = false;
                const res = await window.ErpPush.enable();
                this.pushBusy = false;
                if (res && res.state) this.pushState = res.state;
                if (res && res.ok) {
                    this.pushErrorReason = '';
                    this.pushFeedback = 'Notifications turned on for this device.';
                } else if (res && res.message) {
                    this.pushFeedbackIsError = true;
                    this.pushErrorReason = res.message;
                    this.pushFeedback = res.message;
                }
            },

            async reconnectPush() {
                if (!window.ErpPush || this.pushBusy) return;
                this.pushBusy = true;
                this.pushFeedback = '';
                this.pushFeedbackIsError = false;
                const res = await window.ErpPush.reconnect();
                this.pushBusy = false;
                if (res && res.state) this.pushState = res.state;
                if (res && res.ok) {
                    this.pushErrorReason = '';
                    this.pushFeedback = 'Device reconnected to notification server.';
                } else {
                    this.pushFeedbackIsError = true;
                    const err = (res && res.message) ? res.message : 'Could not reconnect this device.';
                    this.pushErrorReason = err;
                    this.pushFeedback = err;
                }
            },

            async sendPushTest(delayed) {
                if (!window.ErpPush || this.pushBusy) return;
                this.pushBusy = true;
                this.pushFeedback = '';
                this.pushFeedbackIsError = false;
                const res = delayed ? await window.ErpPush.sendTestDelayed() : await window.ErpPush.sendTest();
                this.pushBusy = false;
                if (res && res.ok) {
                    this.pushFeedback = (res.message)
                        ? res.message
                        : (delayed ? 'Test scheduled — lock your phone now!' : 'Sent');
                } else {
                    this.pushFeedbackIsError = true;
                    this.pushFeedback = (res && res.message) ? res.message : 'Could not send test notification.';
                }
            },
        }"
        @keydown.escape.window="confirmSignOutOpen = false"
        @erp-password-saved.window="showCurrentPwd = false; showNewPwd = false; showConfirmPwd = false; currentPwd = ''; newPwd = ''; confirmPwd = '';"
    >
        {{-- 1. PROFILE HEADER CARD --}}
        <section class="erp-profile-card erp-profile-hero" aria-label="Profile Photo">
            <input
                type="file"
                accept="image/*"
                x-ref="avatarInput"
                class="erp-profile-sr-only"
                aria-label="Upload Profile Photo"
                @change="handleAvatarFile($event)"
            />

            <div class="erp-profile-avatar-wrap">
                <button
                    type="button"
                    class="erp-profile-avatar-btn"
                    @click="$refs.avatarInput.click()"
                    aria-label="Change Profile Photo"
                >
                    <template x-if="avatarPreview">
                        <img :src="avatarPreview" alt="{{ $meta['name'] }}" class="erp-profile-avatar-img" width="80" height="80" />
                    </template>
                    <template x-if="!avatarPreview">
                        @if ($meta['avatar_url'])
                            <img src="{{ $meta['avatar_url'] }}" alt="{{ $meta['name'] }}" class="erp-profile-avatar-img" width="80" height="80" />
                        @else
                            <span class="erp-profile-avatar-initials">{{ $meta['initials'] }}</span>
                        @endif
                    </template>
                    <span class="erp-profile-camera-badge" aria-hidden="true">
                        <svg viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M1 8a2 2 0 0 1 2-2h.93a2 2 0 0 0 1.664-.89l.812-1.22A2 2 0 0 1 8.07 3h3.86a2 2 0 0 1 1.664.89l.812 1.22A2 2 0 0 0 16.07 6H17a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8Zm13.5 3a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM10 14a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" clip-rule="evenodd" />
                        </svg>
                    </span>
                </button>
            </div>

            {{-- Avatar Action Bar (Tap to change / Save-Cancel preview / Remove) --}}
            <div class="erp-profile-avatar-actions">
                <template x-if="avatarPreview">
                    <div class="erp-profile-inline-btns">
                        <button
                            type="button"
                            class="erp-profile-btn erp-profile-btn--primary erp-profile-btn--sm"
                            :disabled="avatarUploading"
                            wire:loading.attr="disabled"
                            wire:target="saveAvatar"
                            @click="$wire.saveAvatar().then(() => { avatarPreview = null; if ($refs.avatarInput) $refs.avatarInput.value = ''; })"
                        >
                            <span x-show="avatarUploading">Preparing...</span>
                            <span x-show="!avatarUploading" wire:loading.remove wire:target="saveAvatar">Save photo</span>
                            <span x-show="!avatarUploading" wire:loading wire:target="saveAvatar">Saving...</span>
                        </button>
                        <button
                            type="button"
                            class="erp-profile-btn erp-profile-btn--ghost erp-profile-btn--sm"
                            @click="clearLocalAvatar()"
                        >
                            Cancel
                        </button>
                    </div>
                </template>

                <template x-if="!avatarPreview">
                    <div class="erp-profile-avatar-links">
                        <button type="button" class="erp-profile-link-btn" @click="$refs.avatarInput.click()">
                            Tap to change photo
                        </button>
                        @if ($meta['has_avatar'])
                            <span class="erp-profile-dot-sep" aria-hidden="true">·</span>
                            <button
                                type="button"
                                class="erp-profile-link-btn is-danger"
                                wire:click="removeAvatar"
                                wire:loading.attr="disabled"
                                wire:target="removeAvatar"
                            >
                                <span wire:loading.remove wire:target="removeAvatar">Remove photo</span>
                                <span wire:loading wire:target="removeAvatar">Removing...</span>
                            </button>
                        @endif
                    </div>
                </template>

                <p x-show="avatarError" x-text="avatarError" class="erp-profile-error-text"></p>
                @error('avatarUpload')
                    <p class="erp-profile-error-text">{{ $message }}</p>
                @enderror
            </div>

            <h1 class="erp-profile-name">{{ $meta['name'] }}</h1>

            <div class="erp-profile-badges">
                <span class="erp-profile-role-badge">{{ $meta['role_label'] }}</span>
                <span class="erp-profile-status-pill {{ $meta['is_active'] ? 'is-active' : 'is-inactive' }}">
                    <span class="erp-profile-status-dot" aria-hidden="true"></span>
                    <span>{{ $meta['status_label'] }}</span>
                </span>
            </div>

            @if ($contactLine !== '')
                <p class="erp-profile-contact">{{ $contactLine }}</p>
            @endif
        </section>

        {{-- 2. PERSONAL INFO SECTION --}}
        <section class="erp-profile-section" aria-label="Personal info">
            <div class="erp-profile-section-head">
                <h2 class="erp-profile-section-title">Personal info</h2>
                @if (! $editingPersonalInfo)
                    <button type="button" class="erp-profile-edit-link" wire:click="startEditPersonalInfo">
                        Edit
                    </button>
                @endif
            </div>

            <div class="erp-profile-group">
                @if ($editingPersonalInfo)
                    <form wire:submit.prevent="savePersonalInfo" class="erp-profile-form">
                        <div class="erp-profile-field">
                            <label for="erp-profile-name" class="erp-profile-label">Name</label>
                            <input
                                id="erp-profile-name"
                                type="text"
                                wire:model="profileName"
                                class="erp-profile-input"
                                autocomplete="name"
                                required
                            />
                            @error('profileName')
                                <p class="erp-profile-error-text">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="erp-profile-field">
                            <label for="erp-profile-email" class="erp-profile-label">Email</label>
                            <input
                                id="erp-profile-email"
                                type="email"
                                wire:model="profileEmail"
                                class="erp-profile-input"
                                autocomplete="email"
                                required
                            />
                            @error('profileEmail')
                                <p class="erp-profile-error-text">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="erp-profile-readonly-inline">
                            <div class="erp-profile-row erp-profile-row--compact">
                                <span class="erp-profile-row-label">Phone</span>
                                <span class="erp-profile-row-value">{{ $meta['phone'] ?: '—' }}</span>
                            </div>
                            <p class="erp-profile-hint">Contact admin to change your phone number</p>
                        </div>

                        <div class="erp-profile-row erp-profile-row--compact">
                            <span class="erp-profile-row-label">Role</span>
                            <span class="erp-profile-row-value">{{ $meta['role_label'] }}</span>
                        </div>

                        <div class="erp-profile-form-actions">
                            <button
                                type="button"
                                class="erp-profile-btn erp-profile-btn--ghost"
                                wire:click="cancelEditPersonalInfo"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                class="erp-profile-btn erp-profile-btn--primary"
                                wire:loading.attr="disabled"
                                wire:target="savePersonalInfo"
                            >
                                <span wire:loading.remove wire:target="savePersonalInfo">Save</span>
                                <span wire:loading wire:target="savePersonalInfo">Saving...</span>
                            </button>
                        </div>
                    </form>
                @else
                    <div class="erp-profile-row">
                        <span class="erp-profile-row-label">Name</span>
                        <span class="erp-profile-row-value">{{ $meta['name'] }}</span>
                    </div>
                    <div class="erp-profile-row">
                        <span class="erp-profile-row-label">Email</span>
                        <span class="erp-profile-row-value">{{ $meta['email'] }}</span>
                    </div>
                    <div class="erp-profile-row erp-profile-row--stacked">
                        <div class="erp-profile-row-main">
                            <span class="erp-profile-row-label">Phone</span>
                            <span class="erp-profile-row-value">{{ $meta['phone'] ?: '—' }}</span>
                        </div>
                        <span class="erp-profile-row-hint">Contact admin to change your phone number</span>
                    </div>
                    <div class="erp-profile-row">
                        <span class="erp-profile-row-label">Role</span>
                        <span class="erp-profile-row-value">{{ $meta['role_label'] }}</span>
                    </div>
                @endif
            </div>
        </section>

        {{-- 3. SECURITY SECTION --}}
        <section class="erp-profile-section" aria-label="Security">
            <div class="erp-profile-section-head">
                <h2 class="erp-profile-section-title">Security</h2>
            </div>

            <div class="erp-profile-group">
                <button
                    type="button"
                    class="erp-profile-row erp-profile-row--action"
                    wire:click="togglePasswordForm"
                    aria-expanded="{{ $editingPassword ? 'true' : 'false' }}"
                >
                    <span class="erp-profile-row-label is-strong">Change password</span>
                    <svg
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        class="erp-profile-chevron {{ $editingPassword ? 'is-open' : '' }}"
                        aria-hidden="true"
                    >
                        <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                    </svg>
                </button>

                @if ($editingPassword)
                    <form wire:submit.prevent="savePassword" class="erp-profile-form erp-profile-password-form">
                        {{-- Current Password --}}
                        <div class="erp-profile-field">
                            <label for="erp-current-password" class="erp-profile-label">Current password</label>
                            <div class="erp-profile-pwd-wrap">
                                <input
                                    id="erp-current-password"
                                    :type="showCurrentPwd ? 'text' : 'password'"
                                    x-model="currentPwd"
                                    class="erp-profile-input erp-profile-input--pwd"
                                    autocomplete="current-password"
                                    required
                                />
                                <button
                                    type="button"
                                    class="erp-profile-eye-btn"
                                    @click="showCurrentPwd = !showCurrentPwd"
                                    :aria-label="showCurrentPwd ? 'Hide current password' : 'Show current password'"
                                >
                                    <svg x-show="!showCurrentPwd" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.5 10s2.75-5 7.5-5 7.5 5 7.5 5-2.75 5-7.5 5-7.5-5-7.5-5Z" />
                                        <circle cx="10" cy="10" r="2.25" />
                                    </svg>
                                    <svg x-show="showCurrentPwd" x-cloak viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l14 14M8.5 8.6a2.25 2.25 0 0 0 2.9 2.9M6.2 6.3C4.2 7.5 2.5 10 2.5 10s2.75 5 7.5 5c1.5 0 2.8-.4 3.9-1.1M10 5c4.75 0 7.5 5 7.5 5a13.7 13.7 0 0 1-1.9 2.6" />
                                    </svg>
                                </button>
                            </div>
                            @error('currentPassword')
                                <p class="erp-profile-error-text">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- New Password --}}
                        <div class="erp-profile-field">
                            <label for="erp-new-password" class="erp-profile-label">New password</label>
                            <div class="erp-profile-pwd-wrap">
                                <input
                                    id="erp-new-password"
                                    :type="showNewPwd ? 'text' : 'password'"
                                    x-model="newPwd"
                                    class="erp-profile-input erp-profile-input--pwd"
                                    autocomplete="new-password"
                                    required
                                />
                                <button
                                    type="button"
                                    class="erp-profile-eye-btn"
                                    @click="showNewPwd = !showNewPwd"
                                    :aria-label="showNewPwd ? 'Hide new password' : 'Show new password'"
                                >
                                    <svg x-show="!showNewPwd" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.5 10s2.75-5 7.5-5 7.5 5 7.5 5-2.75 5-7.5 5-7.5-5-7.5-5Z" />
                                        <circle cx="10" cy="10" r="2.25" />
                                    </svg>
                                    <svg x-show="showNewPwd" x-cloak viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l14 14M8.5 8.6a2.25 2.25 0 0 0 2.9 2.9M6.2 6.3C4.2 7.5 2.5 10 2.5 10s2.75 5 7.5 5c1.5 0 2.8-.4 3.9-1.1M10 5c4.75 0 7.5 5 7.5 5a13.7 13.7 0 0 1-1.9 2.6" />
                                    </svg>
                                </button>
                            </div>

                            <p class="erp-profile-hint" :class="ruleLen ? 'is-ok' : ''">
                                At least {{ $minLen }} characters
                            </p>

                            @error('newPassword')
                                <p class="erp-profile-error-text">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Confirm New Password --}}
                        <div class="erp-profile-field">
                            <label for="erp-confirm-password" class="erp-profile-label">Confirm new password</label>
                            <div class="erp-profile-pwd-wrap">
                                <input
                                    id="erp-confirm-password"
                                    :type="showConfirmPwd ? 'text' : 'password'"
                                    x-model="confirmPwd"
                                    class="erp-profile-input erp-profile-input--pwd"
                                    autocomplete="new-password"
                                    required
                                />
                                <button
                                    type="button"
                                    class="erp-profile-eye-btn"
                                    @click="showConfirmPwd = !showConfirmPwd"
                                    :aria-label="showConfirmPwd ? 'Hide confirm password' : 'Show confirm password'"
                                >
                                    <svg x-show="!showConfirmPwd" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.5 10s2.75-5 7.5-5 7.5 5 7.5 5-2.75 5-7.5 5-7.5-5-7.5-5Z" />
                                        <circle cx="10" cy="10" r="2.25" />
                                    </svg>
                                    <svg x-show="showConfirmPwd" x-cloak viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l14 14M8.5 8.6a2.25 2.25 0 0 0 2.9 2.9M6.2 6.3C4.2 7.5 2.5 10 2.5 10s2.75 5 7.5 5c1.5 0 2.8-.4 3.9-1.1M10 5c4.75 0 7.5 5 7.5 5a13.7 13.7 0 0 1-1.9 2.6" />
                                    </svg>
                                </button>
                            </div>

                            <p
                                x-show="confirmPwd.length > 0"
                                :class="passwordsMatch ? 'erp-profile-match is-ok' : 'erp-profile-match is-bad'"
                                x-text="passwordsMatch ? 'Passwords match ✓' : 'Passwords do not match'"
                            ></p>

                            @error('newPasswordConfirmation')
                                <p class="erp-profile-error-text">{{ $message }}</p>
                            @enderror
                        </div>

                        <p class="erp-profile-security-note">
                            Changing your password will sign you out on other devices.
                        </p>

                        <div class="erp-profile-form-actions">
                            <button
                                type="button"
                                class="erp-profile-btn erp-profile-btn--ghost"
                                wire:click="cancelPasswordEdit"
                                @click="showCurrentPwd = false; showNewPwd = false; showConfirmPwd = false;"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                class="erp-profile-btn erp-profile-btn--primary"
                                :disabled="!canSavePassword"
                                wire:loading.attr="disabled"
                                wire:target="savePassword"
                            >
                                <span wire:loading.remove wire:target="savePassword">Save password</span>
                                <span wire:loading wire:target="savePassword">Saving...</span>
                            </button>
                        </div>
                    </form>
                @endif

                @if ($meta['last_login'])
                    <div class="erp-profile-row">
                        <span class="erp-profile-row-label">Last login</span>
                        <span class="erp-profile-row-value">{{ $meta['last_login'] }}</span>
                    </div>
                @endif
            </div>
        </section>

        {{-- 4. APP SECTION --}}
        <section class="erp-profile-section" aria-label="App">
            <div class="erp-profile-section-head">
                <h2 class="erp-profile-section-title">App</h2>
            </div>

            <div class="erp-profile-group">
                {{-- Install App (hidden when already installed in standalone mode) --}}
                <div class="erp-profile-row erp-profile-row--stacked" x-show="!isStandalone">
                    <div class="erp-profile-row-main">
                        <span class="erp-profile-row-label is-strong">Install app on this phone</span>
                        <button
                            type="button"
                            class="erp-profile-chip-btn"
                            x-show="deferredPrompt"
                            @click="triggerInstall()"
                        >
                            Install
                        </button>
                    </div>
                    <span class="erp-profile-row-hint" x-show="!deferredPrompt && isIos">
                        Tap Share → Add to Home Screen
                    </span>
                    <span class="erp-profile-row-hint" x-show="!deferredPrompt && !isIos">
                        Open browser menu → Add to Home Screen
                    </span>
                </div>

                {{-- Phone Push Notifications (Batch G) --}}
                <div class="erp-profile-row erp-profile-row--stacked">
                    <div class="erp-profile-row-main">
                        <div class="erp-profile-notif-meta">
                            <span class="erp-profile-row-label is-strong">Phone notifications</span>
                            <span class="erp-profile-row-hint" x-show="pushState === 'on'">On — alerts arrive even when app is closed</span>
                            <span class="erp-profile-row-hint" x-show="pushState === 'not_connected'" style="color:#b91c1c;">
                                Not connected<span x-show="pushErrorReason" x-text="' — ' + pushErrorReason"></span>
                            </span>
                            <span class="erp-profile-row-hint" x-show="pushState === 'off'">Off — tap Turn on to enable alerts</span>
                            <span class="erp-profile-row-hint" x-show="pushState === 'blocked'">Blocked in phone settings</span>
                            <span class="erp-profile-row-hint" x-show="pushState === 'not_supported'">Not supported in this browser</span>
                            <span class="erp-profile-row-hint" x-show="pushState === 'not_configured'">Push not configured</span>
                        </div>

                        <template x-if="pushState === 'on'">
                            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                <span class="erp-profile-state-pill is-ok">On</span>
                                <button type="button" class="erp-profile-chip-btn" @click="reconnectPush()" :disabled="pushBusy" x-text="pushBusy ? 'Reconnecting...' : 'Reconnect'"></button>
                            </div>
                        </template>
                        <template x-if="pushState === 'not_connected'">
                            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                <span class="erp-profile-state-pill" style="background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;">Not connected</span>
                                <button type="button" class="erp-profile-chip-btn" @click="reconnectPush()" :disabled="pushBusy" x-text="pushBusy ? 'Reconnecting...' : 'Reconnect'"></button>
                            </div>
                        </template>
                        <template x-if="pushState === 'off'">
                            <button type="button" class="erp-profile-chip-btn" @click="enablePush()" :disabled="pushBusy" x-text="pushBusy ? 'Enabling...' : 'Turn on'"></button>
                        </template>
                        <template x-if="pushState === 'blocked'">
                            <span class="erp-profile-state-pill is-muted">Blocked</span>
                        </template>
                        <template x-if="pushState === 'not_supported'">
                            <span class="erp-profile-state-pill is-muted">Not supported</span>
                        </template>
                        <template x-if="pushState === 'not_configured'">
                            <span class="erp-profile-state-pill is-muted">Push not configured</span>
                        </template>
                    </div>

                    <div x-show="pushState === 'on'" x-cloak class="erp-push-test-actions">
                        <button type="button" class="erp-profile-chip-btn" @click="sendPushTest(false)" :disabled="pushBusy">
                            Send test notification
                        </button>
                        <button type="button" class="erp-profile-chip-btn" @click="sendPushTest(true)" :disabled="pushBusy">
                            Send test in 15 seconds
                        </button>
                    </div>

                    <div x-show="pushState === 'blocked'" x-cloak class="erp-push-help-box">
                        <strong>How to allow notifications:</strong>
                        Open Phone Settings → Apps → this app (or Chrome) → Notifications → turn <strong>Allow</strong> on, then return here.
                    </div>

                    <p
                        x-show="pushFeedback"
                        x-cloak
                        x-text="pushFeedback"
                        class="erp-profile-row-hint"
                        :style="pushFeedbackIsError ? 'color:#b91c1c;font-weight:600;word-break:break-word;overflow-wrap:anywhere;' : 'color:#047857;font-weight:600;word-break:break-word;overflow-wrap:anywhere;'"
                    ></p>

                    <div style="margin-top:6px;">
                        <button type="button" class="erp-push-help-toggle" @click="phoneSetupOpen = !phoneSetupOpen">
                            <span x-text="phoneSetupOpen ? 'Hide Phone setup guide ▲' : 'Phone setup (Sound & Xiaomi/Redmi) ▼'"></span>
                        </button>
                        <div x-show="phoneSetupOpen" x-cloak class="erp-push-help-box" style="margin-top:6px;">
                            <ul style="margin:0;padding-left:16px;display:flex;flex-direction:column;gap:4px;">
                                <li>Turn <strong>Silent mode</strong> and <strong>Do Not Disturb</strong> off.</li>
                                <li>In App Notifications, enable <strong>Sound</strong>, <strong>Lock screen</strong>, and <strong>Floating notifications</strong>.</li>
                                <li><strong>Xiaomi / Redmi (MIUI / HyperOS):</strong> turn <strong>Autostart</strong> ON, set <strong>Battery saver</strong> to <strong>No restrictions</strong>, and <strong>lock the app in Recent apps</strong>.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                {{-- Notification Sound Preference --}}
                <div class="erp-profile-row">
                    <div class="erp-profile-notif-meta">
                        <span class="erp-profile-row-label is-strong">Notification sound</span>
                        <span class="erp-profile-row-hint">{{ $notificationSoundEnabled ? 'Play a soft sound for new notifications' : 'Muted' }}</span>
                    </div>
                    <button
                        type="button"
                        role="switch"
                        aria-checked="{{ $notificationSoundEnabled ? 'true' : 'false' }}"
                        aria-label="Toggle notification sound"
                        wire:click="toggleNotificationSound"
                        wire:loading.attr="disabled"
                        wire:target="toggleNotificationSound"
                        class="erp-profile-switch {{ $notificationSoundEnabled ? 'is-on' : '' }}"
                    >
                        <span class="erp-profile-switch-thumb" aria-hidden="true"></span>
                    </button>
                </div>

                {{-- Notification Vibration Preference --}}
                <div class="erp-profile-row">
                    <div class="erp-profile-notif-meta">
                        <span class="erp-profile-row-label is-strong">Vibration</span>
                        <span class="erp-profile-row-hint">{{ $notificationVibrateEnabled ? 'Vibrate on Android when alerts arrive' : 'Off' }}</span>
                    </div>
                    <button
                        type="button"
                        role="switch"
                        aria-checked="{{ $notificationVibrateEnabled ? 'true' : 'false' }}"
                        aria-label="Toggle notification vibration"
                        wire:click="toggleNotificationVibrate"
                        wire:loading.attr="disabled"
                        wire:target="toggleNotificationVibrate"
                        class="erp-profile-switch {{ $notificationVibrateEnabled ? 'is-on' : '' }}"
                    >
                        <span class="erp-profile-switch-thumb" aria-hidden="true"></span>
                    </button>
                </div>
            </div>
        </section>

        {{-- 5. SIGN OUT --}}
        <div class="erp-profile-signout-wrap">
            <button
                type="button"
                class="erp-profile-signout-btn"
                @click="confirmSignOutOpen = true"
            >
                Sign out
            </button>

            @if ($meta['role_value'] === 'super_admin' && ! empty($meta['deployed_version']))
                <p style="margin: 10px 0 0; text-align: center; font-size: 12px; color: #9ca3af;">
                    {{ $meta['deployed_version'] }}
                </p>
            @endif
        </div>

        {{-- Sign Out Confirmation Modal --}}
        <div
            x-show="confirmSignOutOpen"
            x-cloak
            class="erp-profile-modal-backdrop"
            @click.self="confirmSignOutOpen = false"
            role="dialog"
            aria-modal="true"
            aria-label="Sign out confirmation"
        >
            <div class="erp-profile-modal">
                <h3 class="erp-profile-modal-title">Sign out of this device?</h3>
                <p class="erp-profile-modal-sub">You will need your email and password to sign back in.</p>
                <div class="erp-profile-modal-actions">
                    <button
                        type="button"
                        class="erp-profile-btn erp-profile-btn--ghost"
                        @click="confirmSignOutOpen = false"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        class="erp-profile-btn erp-profile-btn--danger"
                        wire:click="signOut"
                        wire:loading.attr="disabled"
                        wire:target="signOut"
                    >
                        <span wire:loading.remove wire:target="signOut">Sign out</span>
                        <span wire:loading wire:target="signOut">Signing out...</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>

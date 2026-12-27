<div
    class="erp-pwd-gen-box"
    x-data="{
        generated: '',
        copied: false,
        generate() {
            const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
            let out = '';
            const arr = new Uint32Array(10);
            if (window.crypto && window.crypto.getRandomValues) {
                window.crypto.getRandomValues(arr);
                for (let i = 0; i < 10; i++) out += chars[arr[i] % chars.length];
            } else {
                for (let i = 0; i < 10; i++) out += chars[Math.floor(Math.random() * chars.length)];
            }
            this.generated = out;
            this.copied = false;
            this.$wire.set('data.password', out);
            this.$wire.set('data.password_confirmation', out);
        },
        async copyPwd() {
            if (!this.generated) return;
            try {
                await navigator.clipboard.writeText(this.generated);
                this.copied = true;
                setTimeout(() => { this.copied = false; }, 2200);
            } catch (e) {}
        }
    }"
>
    <div class="erp-pwd-gen-row">
        <button type="button" class="erp-pwd-gen-btn" @click="generate()">
            Generate password
        </button>

        <template x-if="generated">
            <div class="erp-pwd-gen-result">
                <code class="erp-pwd-gen-code" x-text="generated"></code>
                <button type="button" class="erp-pwd-gen-copy" @click="copyPwd()" x-text="copied ? 'Copied ✓' : 'Copy'"></button>
            </div>
        </template>
    </div>

    <p x-show="generated" x-cloak class="erp-pwd-gen-note">
        Share it privately with this staff member. They will be asked to change it on first sign-in.
    </p>
</div>

<div class="erp-login-math-box">
    <div class="erp-login-math-left">
        <div class="erp-login-math-label">Security Check</div>
        <div class="erp-login-math-question">{{ $this->challengeQuestion }}</div>
    </div>
    <button
        type="button"
        wire:click="refreshChallenge"
        wire:loading.attr="disabled"
        wire:target="refreshChallenge"
        class="erp-login-math-refresh"
    >
        New question
    </button>
</div>

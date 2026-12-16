<div class="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 dark:border-stone-700 dark:bg-stone-800/60">
    <div class="flex items-center justify-between gap-2">
        <div>
            <div class="text-xs font-medium text-stone-500 dark:text-stone-400">
                Security Check (Expires in 2 minutes)
            </div>
            <div class="mt-0.5 text-lg font-semibold tracking-tight text-stone-900 dark:text-white">
                {{ $this->challengeQuestion }}
            </div>
        </div>
        <button
            type="button"
            wire:click="refreshChallenge"
            class="text-xs font-medium text-amber-700 hover:underline dark:text-amber-400"
        >
            New question
        </button>
    </div>
</div>

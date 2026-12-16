<x-filament-panels::page>
    <div class="mx-auto max-w-lg rounded-2xl bg-white p-6 sm:p-8 shadow-sm ring-1 ring-stone-950/5 dark:bg-zinc-900 dark:ring-white/10">
        <p class="mb-5 text-sm leading-relaxed text-stone-600 dark:text-stone-400">
            For security, you must set a new strong password before accessing the ERP workspace.
        </p>

        <form wire:submit="submit" class="space-y-4">
            {{ $this->form }}

            <div class="pt-2">
                <x-filament::button type="submit" class="w-full sm:w-auto min-h-[44px]">
                    Save New Password
                </x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>

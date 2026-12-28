@php
    $statusTone = $isBackupStale
        ? ['bg' => '#fef2f2', 'border' => '#fca5a5', 'fg' => '#b91c1c', 'sub' => '#991b1b']
        : ((! empty($showFullBackupReminder))
            ? ['bg' => '#fffbeb', 'border' => '#fde68a', 'fg' => '#92400e', 'sub' => '#b45309']
            : ['bg' => '#f0fdf4', 'border' => '#bbf7d0', 'fg' => '#166534', 'sub' => '#15803d']);
@endphp

<x-filament-panels::page class="erp-backups-page">
    <div style="display:flex;flex-direction:column;gap:14px;" x-data="{ howItWorksOpen: false }">
        {{-- Top Status Card (Green / Amber / Red) --}}
        <div style="padding:14px 16px;border-radius:14px;border:1px solid {{ $statusTone['border'] }};background:{{ $statusTone['bg'] }};">
            <div style="font-size:0.95rem;font-weight:800;color:{{ $statusTone['fg'] }};">
                Last backup: {{ $lastBackupText }}
            </div>
            <div style="font-size:0.8rem;color:{{ $statusTone['sub'] }};margin-top:4px;">
                Backups on server: <strong>{{ $spaceInfo['count'] }} {{ $spaceInfo['count'] === 1 ? 'file' : 'files' }} · {{ $spaceInfo['total_human'] }}</strong>@if (! empty($spaceInfo['free_disk_human'])) · Free: {{ $spaceInfo['free_disk_human'] }}@endif
            </div>
            @if (! empty($isFullBackupPending))
                <div style="font-size:0.82rem;font-weight:700;color:#92400e;margin-top:6px;">
                    Preparing Full Backup… ready in 1–2 minutes.
                </div>
            @elseif (! empty($isBackupPending))
                <div style="font-size:0.82rem;font-weight:700;color:#92400e;margin-top:6px;">
                    Preparing database backup… ready in 1–2 minutes.
                </div>
            @endif
        </div>

        {{-- Two Full-Width Action Buttons with One Short Line Each --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;">
            <button
                type="button"
                wire:click="requestFullBackup"
                wire:loading.attr="disabled"
                style="width:100%;text-align:left;padding:13px 16px;border-radius:12px;border:none;background:#b45309;color:#fff;cursor:pointer;display:flex;flex-direction:column;gap:3px;"
            >
                <span style="font-size:0.94rem;font-weight:800;" wire:loading.remove wire:target="requestFullBackup">Full Backup</span>
                <span style="font-size:0.94rem;font-weight:800;" wire:loading wire:target="requestFullBackup">Scheduling…</span>
                <span style="font-size:0.76rem;opacity:0.92;">Database + all photos &amp; PDFs (for restore)</span>
            </button>

            <button
                type="button"
                wire:click="exportOrdersCustomersCsv"
                wire:loading.attr="disabled"
                style="width:100%;text-align:left;padding:13px 16px;border-radius:12px;border:1px solid #d6d3d1;background:#fff;color:#1c1917;cursor:pointer;display:flex;flex-direction:column;gap:3px;"
            >
                <span style="font-size:0.94rem;font-weight:800;" wire:loading.remove wire:target="exportOrdersCustomersCsv">Orders &amp; Customers (CSV)</span>
                <span style="font-size:0.94rem;font-weight:800;" wire:loading wire:target="exportOrdersCustomersCsv">Exporting…</span>
                <span style="font-size:0.76rem;color:#57534e;">Excel-ready copy for viewing (NOT for restore)</span>
            </button>
        </div>

        {{-- Weekly Full Backup Reminder --}}
        @if (! empty($showFullBackupReminder))
            <div style="display:flex;align-items:center;gap:10px;padding:11px 14px;border-radius:12px;border:1px solid #fde68a;background:#fffbeb;color:#92400e;font-size:0.82rem;font-weight:600;">
                <span>Download a Full Backup this week to keep your data safe on your computer.</span>
            </div>
        @endif

        {{-- Post-Download Prompt (Never auto-deletes) --}}
        @if (! empty($downloadedPromptFilename))
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;padding:12px 14px;border-radius:12px;border:1px solid #fed7aa;background:#fff7ed;color:#7c2d12;font-size:0.84rem;">
                <div>
                    <div style="font-weight:700;">Downloaded successfully? Delete it from the server to free space?</div>
                    <div style="font-size:0.75rem;color:#9a3412;margin-top:2px;font-family:monospace;word-break:break-all;">{{ $downloadedPromptFilename }}</div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;">
                    <button type="button" wire:click="confirmDeleteBackup('{{ $downloadedPromptFilename }}')" wire:loading.attr="disabled" style="padding:7px 12px;border-radius:8px;border:0;background:#dc2626;color:#fff;font-size:0.8rem;font-weight:700;cursor:pointer;">
                        Yes, delete
                    </button>
                    <button type="button" wire:click="keepDownloadedBackup" style="padding:7px 12px;border-radius:8px;border:1px solid #d6d3d1;background:#fff;color:#44403c;font-size:0.8rem;font-weight:600;cursor:pointer;">
                        Keep
                    </button>
                </div>
            </div>
        @endif

        {{-- Delete Confirmation Prompt --}}
        @if (! empty($confirmDeleteFilename))
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;padding:12px 14px;border-radius:12px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b;font-size:0.84rem;" role="alertdialog" aria-label="Confirm backup deletion">
                <div>
                    <div style="font-weight:700;">This backup will be removed from the server. Make sure you saved it on your computer.</div>
                    <div style="font-size:0.75rem;color:#b91c1c;margin-top:2px;font-family:monospace;word-break:break-all;">{{ $confirmDeleteFilename }}</div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;">
                    <button type="button" wire:click="confirmDeleteBackup('{{ $confirmDeleteFilename }}')" wire:loading.attr="disabled" style="padding:7px 12px;border-radius:8px;border:0;background:#dc2626;color:#fff;font-size:0.8rem;font-weight:700;cursor:pointer;">
                        Delete from server
                    </button>
                    <button type="button" wire:click="cancelDeleteBackup" style="padding:7px 12px;border-radius:8px;border:1px solid #d6d3d1;background:#fff;color:#44403c;font-size:0.8rem;font-weight:600;cursor:pointer;">
                        Cancel
                    </button>
                </div>
            </div>
        @endif

        {{-- Backup Files as Mobile-First Cards (never cut off on the right) --}}
        @if (count($backups) === 0)
            <div style="padding:32px 18px;border-radius:14px;border:1px solid #e7e5e4;background:#fff;text-align:center;color:#78716c;font-size:0.88rem;">
                No backup files on the server right now. Tap <strong>Full Backup</strong> or <strong>Orders &amp; Customers (CSV)</strong> above.
            </div>
        @else
            <div style="display:flex;flex-direction:column;gap:10px;" role="list">
                @foreach ($backups as $item)
                    @php
                        $fname = (string) $item['filename'];
                        $displayType = match (true) {
                            $item['kind'] === 'full' => 'Full',
                            $item['kind'] === 'csv' => 'CSV Export',
                            str_contains($fname, 'pre-deploy') || str_contains($fname, 'safety') => 'Before update',
                            $item['kind'] === 'db' => 'Nightly',
                            default => (string) $item['type'],
                        };
                        $badgeStyle = match ($item['kind']) {
                            'full' => 'background:#dcfce7;color:#166534;',
                            'csv' => 'background:#e0f2fe;color:#075985;',
                            'db' => 'background:#fef3c7;color:#92400e;',
                            default => 'background:#f5f5f4;color:#44403c;',
                        };
                    @endphp
                    <article role="listitem" style="background:#fff;border:1px solid #e7e5e4;border-radius:14px;padding:12px 14px;display:flex;flex-direction:column;gap:8px;">
                        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:8px;">
                            <div style="min-width:0;flex:1;">
                                <div style="font-size:0.84rem;font-weight:700;color:#1c1917;font-family:monospace;word-break:break-all;">
                                    {{ $fname }}
                                </div>
                                <div style="font-size:0.78rem;color:#57534e;margin-top:3px;">
                                    {{ $item['modified_dhaka'] }} · <strong>{{ $item['size_human'] }}</strong>
                                </div>
                                @if (! empty($item['download_info']))
                                    <div style="font-size:0.74rem;font-weight:600;color:#15803d;margin-top:3px;">
                                        Downloaded ✓ {{ $item['download_info']['downloaded_dhaka'] }} by {{ $item['download_info']['by'] }}
                                    </div>
                                @endif
                            </div>
                            <span style="flex-shrink:0;padding:3px 9px;border-radius:999px;font-size:0.72rem;font-weight:700;{{ $badgeStyle }}">
                                {{ $displayType }}
                            </span>
                        </div>

                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <a
                                href="{{ route('erp.backups.download', ['filename' => $fname]) }}"
                                wire:click="markDownloadStarted('{{ $fname }}')"
                                style="flex:1 1 120px;text-align:center;padding:8px 12px;border-radius:9px;background:#1c1917;color:#fff;font-size:0.82rem;font-weight:700;text-decoration:none;"
                            >
                                Download
                            </a>
                            <button
                                type="button"
                                wire:click="requestDeleteBackup('{{ $fname }}')"
                                style="flex:0 0 auto;padding:8px 12px;border-radius:9px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;font-size:0.82rem;font-weight:700;cursor:pointer;"
                            >
                                Delete
                            </button>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        {{-- Collapsible How it works --}}
        <div style="border-radius:12px;border:1px solid #e7e5e4;background:#fafaf9;padding:10px 14px;">
            <button
                type="button"
                @click="howItWorksOpen = !howItWorksOpen"
                style="width:100%;display:flex;align-items:center;justify-content:space-between;background:none;border:none;padding:2px 0;font-size:0.84rem;font-weight:700;color:#44403c;cursor:pointer;"
            >
                <span>How it works</span>
                <span x-text="howItWorksOpen ? '▲' : '▼'"></span>
            </button>
            <div x-show="howItWorksOpen" x-cloak style="margin-top:8px;font-size:0.8rem;color:#57534e;line-height:1.5;display:flex;flex-direction:column;gap:6px;">
                <div>• <strong>Nightly backup</strong> runs automatically at 02:00 AM (only {{ $dbRetention }} kept on server).</div>
                <div>• <strong>Full Backup (.zip)</strong> includes the database, all uploaded photos/PDFs, and a manifest for full restore.</div>
                <div>• <strong>Orders &amp; Customers (CSV)</strong> opens directly in Excel with Bangla text (for viewing/safekeeping only, not for restore).</div>
                <div>• Download Full Backups to your computer and delete them from the server to save hosting disk space.</div>
            </div>
        </div>
    </div>
</x-filament-panels::page>

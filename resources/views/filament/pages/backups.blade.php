<x-filament-panels::page>
    <div style="display:flex;flex-direction:column;gap:16px;">
        {{-- Top Status + Space Info + Backup Actions --}}
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px;padding:16px 20px;border-radius:14px;border:1px solid {{ $isBackupStale ? '#fca5a5' : '#bbf7d0' }};background:{{ $isBackupStale ? '#fef2f2' : '#f0fdf4' }};">
            <div style="min-width:240px;flex:1;">
                <div style="font-size:15px;font-weight:700;color:{{ $isBackupStale ? '#b91c1c' : '#166534' }};">
                    Last successful backup: {{ $lastBackupText }}
                </div>
                <div style="font-size:12.5px;color:{{ $isBackupStale ? '#991b1b' : '#15803d' }};margin-top:4px;">
                    Backups on server: <strong>{{ $spaceInfo['count'] }} {{ $spaceInfo['count'] === 1 ? 'file' : 'files' }} &middot; {{ $spaceInfo['total_human'] }}</strong>@if (! empty($spaceInfo['free_disk_human'])) &middot; Free disk: {{ $spaceInfo['free_disk_human'] }}@endif
                </div>
                <div style="font-size:12px;color:{{ $isBackupStale ? '#991b1b' : '#15803d' }};margin-top:3px;opacity:0.9;">
                    Automatic nightly database backup runs at 02:00 AM (only {{ $dbRetention }} kept on server). Download Full Backups to your computer and delete them from the server to save hosting space.
                </div>
                @if (! empty($isFullBackupPending))
                    <div style="font-size:12.5px;font-weight:600;color:#92400e;margin-top:6px;">
                        Preparing Full Backup… ready in 1–2 minutes.
                    </div>
                @elseif (! empty($isBackupPending))
                    <div style="font-size:12.5px;font-weight:600;color:#92400e;margin-top:6px;">
                        Preparing database backup… ready in 1–2 minutes.
                    </div>
                @endif
            </div>

            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                <x-filament::button
                    wire:click="requestFullBackup"
                    wire:loading.attr="disabled"
                    color="primary"
                    icon="heroicon-o-archive-box-arrow-down"
                >
                    <span wire:loading.remove wire:target="requestFullBackup">Full Backup</span>
                    <span wire:loading wire:target="requestFullBackup">Scheduling...</span>
                </x-filament::button>

                <x-filament::button
                    wire:click="exportOrdersCustomersCsv"
                    wire:loading.attr="disabled"
                    color="gray"
                    icon="heroicon-o-table-cells"
                >
                    <span wire:loading.remove wire:target="exportOrdersCustomersCsv">Orders &amp; Customers (CSV)</span>
                    <span wire:loading wire:target="exportOrdersCustomersCsv">Exporting...</span>
                </x-filament::button>
            </div>
        </div>

        {{-- Short Explanation of the Two Backup Types --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;font-size:12.5px;color:#44403c;">
            <div style="padding:11px 14px;border-radius:10px;border:1px solid #e7e5e4;background:#ffffff;">
                <strong style="color:#1c1917;">Full Backup (.zip)</strong> — Database + all uploaded photos/PDFs + manifest. Use this to <strong>restore</strong> the ERP if needed.
            </div>
            <div style="padding:11px 14px;border-radius:10px;border:1px solid #e7e5e4;background:#ffffff;">
                <strong style="color:#1c1917;">Orders &amp; Customers (.zip CSV)</strong> — Excel-ready UTF-8 CSVs with Bangla support. <strong>For viewing/safekeeping only — NOT for restore.</strong>
            </div>
        </div>

        {{-- Weekly Full Backup Reminder --}}
        @if (! empty($showFullBackupReminder))
            <div style="display:flex;align-items:center;gap:10px;padding:12px 16px;border-radius:12px;border:1px solid #fde68a;background:#fffbeb;color:#92400e;font-size:13px;">
                <svg style="width:18px;height:18px;flex-shrink:0;color:#d97706;" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd" />
                </svg>
                <span>Download a Full Backup this week to keep your data safe on your computer.</span>
            </div>
        @endif

        {{-- Post-Download Prompt (Never auto-deletes) --}}
        @if (! empty($downloadedPromptFilename))
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;border-radius:12px;border:1px solid #fed7aa;background:#fff7ed;color:#7c2d12;font-size:13.5px;">
                <div>
                    <div style="font-weight:700;">Downloaded successfully? Delete it from the server to free space?</div>
                    <div style="font-size:12px;color:#9a3412;margin-top:2px;font-family:monospace;">{{ $downloadedPromptFilename }}</div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;">
                    <button
                        type="button"
                        wire:click="confirmDeleteBackup('{{ $downloadedPromptFilename }}')"
                        wire:loading.attr="disabled"
                        style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;border:0;background:#dc2626;color:#ffffff;font-size:12.5px;font-weight:600;cursor:pointer;"
                    >
                        Yes, delete
                    </button>
                    <button
                        type="button"
                        wire:click="keepDownloadedBackup"
                        style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;border:1px solid #d6d3d1;background:#ffffff;color:#44403c;font-size:12.5px;font-weight:600;cursor:pointer;"
                    >
                        Keep
                    </button>
                </div>
            </div>
        @endif

        {{-- Delete Confirmation Prompt --}}
        @if (! empty($confirmDeleteFilename))
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;border-radius:12px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b;font-size:13.5px;" role="alertdialog" aria-label="Confirm backup deletion">
                <div>
                    <div style="font-weight:700;">This backup will be removed from the server. Make sure you saved it on your computer.</div>
                    <div style="font-size:12px;color:#b91c1c;margin-top:2px;font-family:monospace;">{{ $confirmDeleteFilename }}</div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;">
                    <button
                        type="button"
                        wire:click="confirmDeleteBackup('{{ $confirmDeleteFilename }}')"
                        wire:loading.attr="disabled"
                        style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;border:0;background:#dc2626;color:#ffffff;font-size:12.5px;font-weight:600;cursor:pointer;"
                    >
                        Delete from server
                    </button>
                    <button
                        type="button"
                        wire:click="cancelDeleteBackup"
                        style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;border:1px solid #d6d3d1;background:#ffffff;color:#44403c;font-size:12.5px;font-weight:600;cursor:pointer;"
                    >
                        Cancel
                    </button>
                </div>
            </div>
        @endif

        {{-- Backups Table --}}
        <div style="border-radius:14px;border:1px solid #e7e5e4;background:#ffffff;overflow:hidden;">
            @if (count($backups) === 0)
                <div style="padding:36px 20px;text-align:center;color:#78716c;font-size:14px;">
                    No backup files on the server right now. Click <strong>Full Backup</strong> or <strong>Orders &amp; Customers (CSV)</strong> above to generate one.
                </div>
            @else
                <div style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;text-align:left;font-size:13.5px;">
                        <thead>
                            <tr style="background:#fafaf9;border-bottom:1px solid #e7e5e4;color:#78716c;font-size:11.5px;text-transform:uppercase;letter-spacing:0.04em;">
                                <th style="padding:12px 16px;">Backup File</th>
                                <th style="padding:12px 16px;">Type</th>
                                <th style="padding:12px 16px;">Date (Dhaka)</th>
                                <th style="padding:12px 16px;">Size</th>
                                <th style="padding:12px 16px;text-align:right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($backups as $item)
                                @php
                                    $badgeStyle = match ($item['kind']) {
                                        'full' => 'background:#dcfce7;color:#166534;',
                                        'csv' => 'background:#e0f2fe;color:#075985;',
                                        'db' => 'background:#fef3c7;color:#92400e;',
                                        default => 'background:#f5f5f4;color:#44403c;',
                                    };
                                @endphp
                                <tr style="border-bottom:1px solid #f5f5f4;">
                                    <td style="padding:12px 16px;">
                                        <div style="font-weight:600;color:#1c1917;font-family:monospace;">
                                            {{ $item['filename'] }}
                                        </div>
                                        @if (! empty($item['download_info']))
                                            <div style="margin-top:3px;font-size:11.5px;font-weight:500;color:#15803d;">
                                                Downloaded ✓ {{ $item['download_info']['downloaded_dhaka'] }} by {{ $item['download_info']['by'] }}
                                            </div>
                                        @endif
                                    </td>
                                    <td style="padding:12px 16px;">
                                        <span style="display:inline-block;padding:3px 10px;border-radius:9999px;font-size:11.5px;font-weight:600;{{ $badgeStyle }}">
                                            {{ $item['type'] }}
                                        </span>
                                    </td>
                                    <td style="padding:12px 16px;color:#44403c;">
                                        {{ $item['modified_dhaka'] }}
                                    </td>
                                    <td style="padding:12px 16px;color:#44403c;font-variant-numeric:tabular-nums;">
                                        {{ $item['size_human'] }}
                                    </td>
                                    <td style="padding:12px 16px;text-align:right;">
                                        <div style="display:inline-flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap;">
                                            <a
                                                href="{{ route('erp.backups.download', ['filename' => $item['filename']]) }}"
                                                wire:click="markDownloadStarted('{{ $item['filename'] }}')"
                                                style="display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:8px;background:#1c1917;color:#ffffff;font-size:12px;font-weight:600;text-decoration:none;"
                                            >
                                                Download
                                            </a>

                                            <button
                                                type="button"
                                                wire:click="requestDeleteBackup('{{ $item['filename'] }}')"
                                                style="display:inline-flex;align-items:center;gap:5px;padding:7px 11px;border-radius:8px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;font-size:12px;font-weight:600;cursor:pointer;"
                                            >
                                                <svg style="width:15px;height:15px;" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                    <path fill-rule="evenodd" d="M8.75 1A2.75 2.75 0 0 0 6 3.75v.443c-.795.077-1.584.176-2.365.298a.75.75 0 1 0 .23 1.482l.149-.022.841 10.518A2.75 2.75 0 0 0 7.596 19h4.807a2.75 2.75 0 0 0 2.742-2.53l.841-10.52.149.023a.75.75 0 0 0 .23-1.482A41.03 41.03 0 0 0 14 4.193V3.75A2.75 2.75 0 0 0 11.25 1h-2.5ZM10 4c.84 0 1.673.025 2.5.075V3.75c0-.69-.56-1.25-1.25-1.25h-2.5c-.69 0-1.25.56-1.25 1.25v.325C8.327 4.025 9.16 4 10 4ZM8.58 7.72a.75.75 0 0 0-1.5.06l.3 7.5a.75.75 0 1 0 1.5-.06l-.3-7.5Zm4.34.06a.75.75 0 1 0-1.5-.06l-.3 7.5a.75.75 0 1 0 1.5.06l.3-7.5Z" clip-rule="evenodd" />
                                                </svg>
                                                <span>Delete from server</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>

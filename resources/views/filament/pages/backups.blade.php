<x-filament-panels::page>
    <div style="display:flex;flex-direction:column;gap:16px;">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;padding:16px 20px;border-radius:14px;border:1px solid {{ $isBackupStale ? '#fca5a5' : '#bbf7d0' }};background:{{ $isBackupStale ? '#fef2f2' : '#f0fdf4' }};">
            <div>
                <div style="font-size:15px;font-weight:700;color:{{ $isBackupStale ? '#b91c1c' : '#166534' }};">
                    Last successful backup: {{ $lastBackupText }}
                </div>
                <div style="font-size:12.5px;color:{{ $isBackupStale ? '#991b1b' : '#15803d' }};margin-top:4px;">
                    Database runs daily at 02:00 AM (last 7 kept) &middot; Uploaded files run weekly on Friday 03:00 AM (latest 1 kept).
                </div>
                @if (! empty($isBackupPending))
                    <div style="font-size:12.5px;font-weight:600;color:#92400e;margin-top:6px;">
                        Backup started, it will be ready in 1–2 minutes.
                    </div>
                @endif
            </div>

            <x-filament::button
                wire:click="backupNow"
                wire:loading.attr="disabled"
                color="primary"
                icon="heroicon-o-arrow-down-tray"
            >
                <span wire:loading.remove wire:target="backupNow">Backup Now</span>
                <span wire:loading wire:target="backupNow">Creating Backup...</span>
            </x-filament::button>
        </div>

        <div style="border-radius:14px;border:1px solid #e7e5e4;background:#ffffff;overflow:hidden;">
            @if (count($backups) === 0)
                <div style="padding:36px 20px;text-align:center;color:#78716c;font-size:14px;">
                    No backup files found yet. Click <strong>Backup Now</strong> to create your first database backup.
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
                                <th style="padding:12px 16px;text-align:right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($backups as $item)
                                <tr style="border-bottom:1px solid #f5f5f4;">
                                    <td style="padding:12px 16px;font-weight:600;color:#1c1917;font-family:monospace;">
                                        {{ $item['filename'] }}
                                    </td>
                                    <td style="padding:12px 16px;">
                                        <span style="display:inline-block;padding:3px 10px;border-radius:9999px;font-size:11.5px;font-weight:600;background:{{ $item['kind'] === 'db' ? '#fef3c7' : '#e0f2fe' }};color:{{ $item['kind'] === 'db' ? '#92400e' : '#075985' }};">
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
                                        <a
                                            href="{{ route('erp.backups.download', ['filename' => $item['filename']]) }}"
                                            style="display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:8px;background:#1c1917;color:#ffffff;font-size:12px;font-weight:600;text-decoration:none;"
                                        >
                                            Download
                                        </a>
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

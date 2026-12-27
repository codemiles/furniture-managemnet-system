<x-filament-panels::page>
    <div class="space-y-6">
        {{ $this->form }}

        @if (auth()->user()?->isAdminTier())
            @php
                $repPreset = (string) ($this->data['preset'] ?? 'this_month');
                $repFrom = $this->data['start_date'] ?? null;
                $repTo = $this->data['end_date'] ?? null;
                $repKpis = app(\App\Services\AnalyticsService::class)->getKpis($repPreset, $repFrom, $repTo);
                $cancelledHeld = number_format((float) ($repKpis['cancelled_advance_held'] ?? 0), 2);
            @endphp
            <div style="padding:11px 14px;border-radius:11px;background:#fafaf9;border:1px solid #e7e5e4;font-size:0.86rem;color:#44403c;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                <span>Advance held on cancelled orders: <strong class="erp-money">BDT {{ $cancelledHeld }}</strong></span>
                <span style="font-size:0.76rem;color:#78716c;">Excluded from Total Money Collected (informational for cash reconciliation)</span>
            </div>
        @endif

        <div class="erp-report-actions-grid">
            <div class="erp-report-export-card">
                <div>
                    <div class="erp-report-export-title">Executive PDF Report</div>
                    <div class="erp-report-export-desc">
                        Clean print-ready PDF formatted in Asia/Dhaka time with company branding and financial totals.
                    </div>
                </div>
                <div>
                    <x-filament::button wire:click="exportPdf" color="primary" icon="heroicon-o-document-text" class="w-full justify-center min-h-[44px]">
                        Download PDF Report
                    </x-filament::button>
                </div>
            </div>

            <div class="erp-report-export-card">
                <div>
                    <div class="erp-report-export-title">Excel / CSV Spreadsheet</div>
                    <div class="erp-report-export-desc">
                        Structured spreadsheet export ready for Microsoft Excel, Google Sheets, and accounting audits.
                    </div>
                </div>
                <div>
                    <x-filament::button wire:click="exportCsv" color="gray" icon="heroicon-o-table-cells" class="w-full justify-center min-h-[44px]">
                        Download Excel (CSV)
                    </x-filament::button>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>

<x-filament-panels::page>
    <div class="space-y-6">
        {{ $this->form }}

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

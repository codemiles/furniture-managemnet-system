<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\RawMaterial;
use App\Models\ServicingTicket;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Support\ErpDate;

class ReportExportService
{
    public function __construct(
        private readonly AnalyticsService $analytics,
    ) {}

    /**
     * Stream CSV rows directly to an output handle using chunkById (no row limit, constant memory).
     *
     * @param  resource  $out
     */
    public function streamCsv(
        string $type,
        string $preset,
        ?string $from,
        ?string $to,
        array $range,
        $out,
    ): void {
        if ($type === 'orders') {
            fputcsv($out, ['Invoice No', 'Cust ID', 'Customer', 'Source', 'Status', 'Payment', 'Net Sale (Excl. Delivery)', 'Delivery Charge', 'Grand Total', 'Paid', 'Due', 'Expected Date']);
            Order::query()
                ->where('internal_status', '!=', OrderStatus::Cancelled->value)
                ->select([
                    'id', 'invoice_no', 'customer_id', 'sales_manager_id',
                    'fulfillment_source', 'internal_status', 'payment_status',
                    'sub_total', 'discount', 'delivery_charge',
                    'grand_total', 'total_paid', 'due_amount', 'expected_delivery_date',
                ])
                ->with(['customer:id,customer_code,full_name'])
                ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
                ->orderBy('id')
                ->chunkById(250, static function ($chunk) use ($out): void {
                    foreach ($chunk as $o) {
                        $netSale = bcsub((string) $o->sub_total, (string) $o->discount, 2);
                        fputcsv($out, [
                            $o->invoice_no,
                            $o->customer->customer_code,
                            $o->customer->full_name,
                            $o->fulfillment_source->label(),
                            $o->internal_status->label(),
                            $o->payment_status->label(),
                            $netSale,
                            (string) $o->delivery_charge,
                            (string) $o->grand_total,
                            (string) $o->total_paid,
                            (string) $o->due_amount,
                            $o->expected_delivery_date->format('d M Y'),
                        ]);
                    }
                });

            return;
        }

        if ($type === 'expenses') {
            fputcsv($out, ['Date (Dhaka)', 'Source', 'Head / Category', 'Amount (BDT)', 'Notes']);
            ShowroomExpense::query()
                ->whereBetween('expense_date', [$range['from_dhaka'], $range['to_dhaka']])
                ->orderBy('id')
                ->chunkById(250, static function ($chunk) use ($out): void {
                    foreach ($chunk as $e) {
                        fputcsv($out, [$e->expense_date->format('d M Y'), 'Showroom Petty Cash', $e->expense_head, (string) $e->amount, (string) ($e->notes ?? '')]);
                    }
                });
            ServicingTicket::query()
                ->with('order:id,invoice_no')
                ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
                ->orderBy('id')
                ->chunkById(250, static function ($chunk) use ($out): void {
                    foreach ($chunk as $s) {
                        fputcsv($out, [ErpDate::formatDhaka($s->created_at, 'd M Y'), 'Servicing', $s->order?->invoice_no ?? 'Order', (string) $s->servicing_cost, $s->issue_details]);
                    }
                });
            KhataLog::query()
                ->whereNotNull('total_amount')
                ->whereBetween('entry_date', [$range['from_dhaka'], $range['to_dhaka']])
                ->orderBy('id')
                ->chunkById(250, static function ($chunk) use ($out): void {
                    foreach ($chunk as $k) {
                        fputcsv($out, [$k->entry_date->format('d M Y'), 'Daily Khata', $k->category, (string) $k->total_amount, (string) ($k->short_note ?? '')]);
                    }
                });

            return;
        }

        if ($type === 'overdue') {
            $today = ErpDate::nowDhaka()->startOfDay();
            fputcsv($out, ['Invoice No', 'Customer', 'Expected Date', 'Days Overdue', 'Handler', 'Status', 'Due (BDT)']);
            $this->analytics->getOverdueOrdersQuery()
                ->reorder('id')
                ->chunkById(250, static function ($chunk) use ($out, $today): void {
                    foreach ($chunk as $o) {
                        fputcsv($out, [
                            $o->invoice_no,
                            $o->customer->full_name,
                            $o->expected_delivery_date->format('d M Y'),
                            (string) ErpDate::dhakaDaysPast($o->expected_delivery_date, $today),
                            $o->currentHandlerLabel(),
                            $o->internal_status->label(),
                            (string) $o->due_amount,
                        ]);
                    }
                });

            return;
        }

        [, $headers, $rows] = $this->build($type, $preset, $from, $to, $range);
        fputcsv($out, $headers);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
    }

    /**
     * @return array{0: string, 1: array<int, string>, 2: array<int, array<int, string>>}
     */
    public function build(
        string $type,
        string $preset,
        ?string $from,
        ?string $to,
        array $range,
    ): array {
        return match ($type) {
            'financial_summary' => $this->financialSummary($preset, $from, $to),
            'channel_collection' => $this->channelCollection($preset, $from, $to),
            'expenses' => $this->expenses($range),
            'overdue' => $this->overdue(),
            'stock' => $this->stock(),
            'model_wise_sales' => $this->modelWiseSales($preset, $from, $to),
            default => $this->orders($range),
        };
    }

    private function financialSummary(string $preset, ?string $from, ?string $to): array
    {
        $kpis = $this->analytics->getKpis($preset, $from, $to);

        return [
            'Financial Summary Report',
            ['Metric', 'Amount (BDT)'],
            [
                ['Total Order Value (Excl. Delivery Charge & Cancelled)', $kpis['total_order_value']],
                ['Total Delivered Value (Excl. Delivery Charge)', $kpis['total_delivered_value']],
                ['Total Money Collected (Verified Advance + Due)', $kpis['total_money_collected']],
                ['Pending Collection on Delivery', $kpis['pending_collection_on_delivery']],
                ['Advance held on cancelled orders (informational)', $kpis['cancelled_advance_held']],
                ['Recorded Expenses (Petty Cash + Servicing + Khata)', $kpis['recorded_expenses']],
                ['  - Showroom Petty Cash', $kpis['expense_breakdown']['petty_cash']],
                ['  - Servicing Costs', $kpis['expense_breakdown']['servicing']],
                ['  - Khata Amounts', $kpis['expense_breakdown']['khata']],
            ],
        ];
    }

    private function channelCollection(string $preset, ?string $from, ?string $to): array
    {
        $kpis = $this->analytics->getKpis($preset, $from, $to);

        return [
            'Channel-Wise Collection Report',
            ['Payment Channel', 'Collected (BDT)'],
            [
                ['Cash', $kpis['channels']['cash']],
                ['bKash', $kpis['channels']['bkash']],
                ['Nagad', $kpis['channels']['nagad']],
                ['Bank', $kpis['channels']['bank']],
                ['TOTAL COLLECTED', $kpis['total_money_collected']],
            ],
        ];
    }

    private function expenses(array $range): array
    {
        $rows = [];
        ShowroomExpense::query()
            ->whereBetween('expense_date', [$range['from_dhaka'], $range['to_dhaka']])
            ->orderBy('id')
            ->chunkById(250, function ($chunk) use (&$rows): void {
                foreach ($chunk as $e) {
                    $rows[] = [$e->expense_date->format('d M Y'), 'Showroom Petty Cash', $e->expense_head, (string) $e->amount, (string) ($e->notes ?? '')];
                }
            });

        ServicingTicket::query()
            ->with('order:id,invoice_no')
            ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
            ->orderBy('id')
            ->chunkById(250, function ($chunk) use (&$rows): void {
                foreach ($chunk as $s) {
                    $rows[] = [ErpDate::formatDhaka($s->created_at, 'd M Y'), 'Servicing', $s->order?->invoice_no ?? 'Order', (string) $s->servicing_cost, $s->issue_details];
                }
            });

        KhataLog::query()
            ->whereNotNull('total_amount')
            ->whereBetween('entry_date', [$range['from_dhaka'], $range['to_dhaka']])
            ->orderBy('id')
            ->chunkById(250, function ($chunk) use (&$rows): void {
                foreach ($chunk as $k) {
                    $rows[] = [$k->entry_date->format('d M Y'), 'Daily Khata', $k->category, (string) $k->total_amount, (string) ($k->short_note ?? '')];
                }
            });

        return [
            'Recorded Expenses Report',
            ['Date (Dhaka)', 'Source', 'Head / Category', 'Amount (BDT)', 'Notes'],
            $rows,
        ];
    }

    private function overdue(): array
    {
        $today = ErpDate::nowDhaka()->startOfDay();
        $rows = [];
        $this->analytics->getOverdueOrdersQuery()
            ->reorder('id')
            ->chunkById(250, function ($chunk) use (&$rows, $today): void {
                foreach ($chunk as $o) {
                    $rows[] = [
                        $o->invoice_no,
                        $o->customer->full_name,
                        $o->expected_delivery_date->format('d M Y'),
                        (string) ErpDate::dhakaDaysPast($o->expected_delivery_date, $today),
                        $o->currentHandlerLabel(),
                        $o->internal_status->label(),
                        (string) $o->due_amount,
                    ];
                }
            });

        return [
            'Overdue Orders Report',
            ['Invoice No', 'Customer', 'Expected Date', 'Days Overdue', 'Handler', 'Status', 'Due (BDT)'],
            $rows,
        ];
    }

    private function stock(): array
    {
        $rows = [];
        foreach (RawMaterial::query()->orderBy('name')->get() as $rm) {
            $rows[] = ['Raw Material', $rm->name, $rm->category, "{$rm->current_stock} {$rm->unit}", "Threshold: {$rm->low_stock_threshold}"];
        }
        foreach (ShowroomStock::query()->with('product')->get() as $ss) {
            $rows[] = ['Showroom Stock', $ss->product?->model_name ?? 'Model', $ss->product?->model_code ?? '', "{$ss->available_qty} units", "Display: {$ss->display_qty}"];
        }

        return [
            'Inventory & Stock Summary Report',
            ['Store', 'Item', 'Category / Code', 'Available', 'Notes'],
            $rows,
        ];
    }

    private function modelWiseSales(string $preset, ?string $from, ?string $to): array
    {
        $rows = array_map(fn ($r) => [
            $r['model_code'],
            $r['model_name'],
            (string) $r['units'],
            $r['bdt'],
        ], $this->analytics->getTopModels($preset, $from, $to, 100));

        return [
            'Model-Wise Sales Report',
            ['Model Code', 'Model Name', 'Units Sold', 'Total Value (BDT)'],
            $rows,
        ];
    }

    private function orders(array $range): array
    {
        $rows = [];
        Order::query()
            ->where('internal_status', '!=', OrderStatus::Cancelled->value)
            ->select([
                'id', 'invoice_no', 'customer_id', 'sales_manager_id',
                'fulfillment_source', 'internal_status', 'payment_status',
                'sub_total', 'discount', 'delivery_charge',
                'grand_total', 'total_paid', 'due_amount', 'expected_delivery_date',
            ])
            ->with(['customer:id,customer_code,full_name', 'salesManager:id,name'])
            ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
            ->orderByDesc('id')
            ->chunkById(250, function ($chunk) use (&$rows): void {
                foreach ($chunk as $o) {
                    $netSale = bcsub((string) $o->sub_total, (string) $o->discount, 2);
                    $rows[] = [
                        $o->invoice_no,
                        $o->customer->customer_code,
                        $o->customer->full_name,
                        $o->fulfillment_source->label(),
                        $o->internal_status->label(),
                        $o->payment_status->label(),
                        $netSale,
                        (string) $o->delivery_charge,
                        (string) $o->grand_total,
                        (string) $o->total_paid,
                        (string) $o->due_amount,
                        $o->expected_delivery_date->format('d M Y'),
                    ];
                }
            });

        return [
            'Orders Report',
            ['Invoice No', 'Cust ID', 'Customer', 'Source', 'Status', 'Payment', 'Net Sale (Excl. Delivery)', 'Delivery Charge', 'Grand Total', 'Paid', 'Due', 'Expected Date'],
            $rows,
        ];
    }
}

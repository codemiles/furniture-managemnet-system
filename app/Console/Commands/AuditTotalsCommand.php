<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use App\Services\AllInQueryService;
use App\Services\AnalyticsService;
use App\Services\OrderTotalsService;
use App\Services\ReportExportService;
use Illuminate\Console\Command;

class AuditTotalsCommand extends Command
{
    protected $signature = 'erp:audit-totals
        {--preset=this_month : Date preset (today, this_week, this_month, all_time, custom)}
        {--from= : Custom start date (YYYY-MM-DD, Asia/Dhaka)}
        {--to= : Custom end date (YYYY-MM-DD, Asia/Dhaka)}';

    protected $description = 'Read-only audit comparing per-order totals against Dashboard, All in Query, and Reports.';

    public function handle(
        AnalyticsService $analytics,
        OrderTotalsService $totals,
        AllInQueryService $allInQuery,
        ReportExportService $reports,
    ): int {
        $preset = (string) $this->option('preset');
        $from = $this->option('from') ? (string) $this->option('from') : null;
        $to = $this->option('to') ? (string) $this->option('to') : null;

        $range = $analytics->resolveDateRange($preset, $from, $to);
        $this->info("ERP Totals Audit (read-only) — Preset: {$preset} ({$range['from_dhaka']} to {$range['to_dhaka']}, Asia/Dhaka)");
        $this->newLine();

        $orders = Order::withTrashed()
            ->with(['paymentTransactions:id,order_id,transaction_type,amount'])
            ->whereBetween('created_at', [$range['start_utc'], $range['end_utc']])
            ->orderBy('id')
            ->get();

        $orderRows = [];
        $manualTotal = '0.00';
        $manualCollected = '0.00';
        $manualDue = '0.00';

        foreach ($orders as $order) {
            $t = $totals->forOrder($order);
            if ($t['counted']) {
                $manualTotal = bcadd($manualTotal, $t['order_total'], 2);
                $manualCollected = bcadd($manualCollected, $t['collected'], 2);
                $manualDue = bcadd($manualDue, $t['due'], 2);
            }

            $orderRows[] = [
                $order->invoice_no,
                $order->internal_status->value,
                $t['is_deleted'] ? 'yes' : 'no',
                $t['order_total'],
                $t['collected'],
                $t['due'],
                $t['counted'] ? 'yes' : 'no',
            ];
        }

        $this->table(
            ['Invoice No', 'Status', 'Deleted', 'Total', 'Collected', 'Due', 'Counted'],
            $orderRows
        );

        $dashboard = $analytics->getKpis($preset, $from, $to);

        $adminUser = User::query()
            ->whereIn('role', [UserRole::SuperAdmin->value, UserRole::Admin->value])
            ->first();

        if (! $adminUser) {
            $adminUser = new User(['role' => UserRole::SuperAdmin]);
        }

        $allIn = $allInQuery->queryProductSummary($adminUser, null, null, $preset, $from, $to, 1, 1);
        $allInSummary = $allIn['summary'];

        [, , $reportRows] = $reports->build('financial_summary', $preset, $from, $to, $range);
        $reportOrderTotal = $reportRows[0][1] ?? '0.00';
        $reportCollected = $reportRows[2][1] ?? '0.00';
        $reportDue = $reportRows[3][1] ?? '0.00';
        $reportCancelledHeld = $reportRows[4][1] ?? '0.00';

        $allMatch = $dashboard['total_order_value'] === $allInSummary['order_total']
            && $dashboard['total_order_value'] === $reportOrderTotal
            && $dashboard['total_order_value'] === $manualTotal
            && $dashboard['total_money_collected'] === $allInSummary['model_collected']
            && $dashboard['total_money_collected'] === $reportCollected
            && $dashboard['total_money_collected'] === $manualCollected
            && $dashboard['pending_collection_on_delivery'] === $allInSummary['model_due']
            && $dashboard['pending_collection_on_delivery'] === $reportDue
            && $dashboard['pending_collection_on_delivery'] === $manualDue
            && $dashboard['cancelled_advance_held'] === $allInSummary['cancelled_advance_held']
            && $dashboard['cancelled_advance_held'] === $reportCancelledHeld
            && bcsub($dashboard['total_order_value'], $dashboard['total_money_collected'], 2) === $dashboard['pending_collection_on_delivery'];

        $this->newLine();
        $this->table(
            ['Screen', 'Order Total', 'Collected', 'Due', 'Cancelled Advance Held'],
            [
                ['Per-Order Sum', $manualTotal, $manualCollected, $manualDue, $totals->cancelledAdvanceHeld($range)],
                ['Dashboard', $dashboard['total_order_value'], $dashboard['total_money_collected'], $dashboard['pending_collection_on_delivery'], $dashboard['cancelled_advance_held']],
                ['All in Query', $allInSummary['order_total'], $allInSummary['model_collected'], $allInSummary['model_due'], $allInSummary['cancelled_advance_held']],
                ['Reports', $reportOrderTotal, $reportCollected, $reportDue, $reportCancelledHeld],
            ]
        );

        if ($allMatch) {
            $this->info('RESULT: MATCH — Dashboard, All in Query, Reports, and Per-Order Sum reconcile 100%.');

            return self::SUCCESS;
        }

        $this->error('RESULT: MISMATCH — Totals differ between screens.');

        return self::FAILURE;
    }
}

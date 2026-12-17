<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Reports;
use App\Http\Requests\ReportExportRequest;
use App\Services\AnalyticsService;
use App\Services\MpdfService;
use App\Services\ReportExportService;
use App\Support\ErpDate;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public const MAX_PDF_DAYS = 93;

    public const MAX_PDF_ROWS = 2000;

    public function export(
        ReportExportRequest $request,
        AnalyticsService $analytics,
        ReportExportService $reportService,
        MpdfService $mpdf,
    ): Response|StreamedResponse|RedirectResponse {
        $validated = $request->validated();

        $type = (string) ($validated['type'] ?? 'orders');
        $format = strtolower((string) ($validated['format'] ?? 'pdf'));
        $preset = (string) ($validated['preset'] ?? 'this_month');
        $from = $validated['start_date'] ?? null;
        $to = $validated['end_date'] ?? null;

        $range = $analytics->resolveDateRange($preset, $from, $to);
        $fileSlug = $type.'-'.$range['from_dhaka'].'-to-'.$range['to_dhaka'];

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($reportService, $type, $preset, $from, $to, $range): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                $reportService->streamCsv($type, $preset, $from, $to, $range, $out);
                fclose($out);
            }, "{$fileSlug}.csv", [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        $dateRangedTypes = ['orders', 'expenses', 'financial_summary', 'channel_collection', 'model_wise_sales'];
        if (in_array($type, $dateRangedTypes, true)) {
            $days = Carbon::parse($range['from_dhaka'])->diffInDays(Carbon::parse($range['to_dhaka']));
            if ($days > self::MAX_PDF_DAYS) {
                Notification::make()
                    ->warning()
                    ->title('PDF export range is too large')
                    ->body('PDF reports support up to 3 months (93 days). Please use the CSV export for larger date ranges.')
                    ->send();

                return redirect()->to(Reports::getUrl());
            }
        }

        [$title, $headers, $rows] = $reportService->build($type, $preset, $from, $to, $range);

        if (count($rows) > self::MAX_PDF_ROWS) {
            Notification::make()
                ->warning()
                ->title('PDF export has too many rows')
                ->body('PDF reports are limited to 2,000 rows for shared hosting stability. Please use the CSV export instead.')
                ->send();

            return redirect()->to(Reports::getUrl());
        }

        $pdfBytes = $mpdf->renderView('pdf.report', [
            'title' => $title,
            'range' => $range,
            'headers' => $headers,
            'rows' => $rows,
            'generatedAt' => ErpDate::formatDhaka(now(), 'd M Y, h:i A'),
        ], 'A4-L');

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$fileSlug.'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}

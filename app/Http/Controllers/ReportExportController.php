<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportExportRequest;
use App\Services\AnalyticsService;
use App\Services\ReportExportService;
use App\Support\ErpDate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function export(
        ReportExportRequest $request,
        AnalyticsService $analytics,
        ReportExportService $reportService,
    ): Response|StreamedResponse {
        $validated = $request->validated();

        $type = (string) ($validated['type'] ?? 'orders');
        $format = strtolower((string) ($validated['format'] ?? 'pdf'));
        $preset = (string) ($validated['preset'] ?? 'this_month');
        $from = $validated['start_date'] ?? null;
        $to = $validated['end_date'] ?? null;

        $range = $analytics->resolveDateRange($preset, $from, $to);
        [$title, $headers, $rows] = $reportService->build($type, $preset, $from, $to, $range);

        $fileSlug = $type.'-'.$range['from_dhaka'].'-to-'.$range['to_dhaka'];

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($headers, $rows): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $headers);
                foreach ($rows as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }, "{$fileSlug}.csv", [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        return Pdf::loadView('pdf.report', [
            'title' => $title,
            'range' => $range,
            'headers' => $headers,
            'rows' => $rows,
            'generatedAt' => ErpDate::formatDhaka(now(), 'd M Y, h:i A'),
        ])->setPaper('a4', 'landscape')->download("{$fileSlug}.pdf");
    }
}

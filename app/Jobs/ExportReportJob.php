<?php

namespace App\Jobs;

use App\Services\AnalyticsService;
use App\Services\ReportExportService;
use App\Support\ErpDate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

class ExportReportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly string $type,
        public readonly string $format,
        public readonly string $preset,
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly string $outputRelativePath,
    ) {}

    public function handle(AnalyticsService $analytics, ReportExportService $reportService): void
    {
        $range = $analytics->resolveDateRange($this->preset, $this->from, $this->to);
        [$title, $headers, $rows] = $reportService->build($this->type, $this->preset, $this->from, $this->to, $range);

        if (strtolower($this->format) === 'csv') {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, $headers);
            foreach ($rows as $row) {
                fputcsv($stream, $row);
            }
            rewind($stream);
            $contents = stream_get_contents($stream);
            fclose($stream);

            Storage::disk('local')->put($this->outputRelativePath, (string) $contents);

            return;
        }

        $pdf = Pdf::loadView('pdf.report', [
            'title' => $title,
            'range' => $range,
            'headers' => $headers,
            'rows' => $rows,
            'generatedAt' => ErpDate::formatDhaka(now(), 'd M Y, h:i A'),
        ])->setPaper('a4', 'landscape');

        Storage::disk('local')->put($this->outputRelativePath, $pdf->output());
    }
}

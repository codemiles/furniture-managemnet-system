<?php

namespace App\Services;

use App\Support\BengaliLanguageToFont;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class MpdfService
{
    /**
     * Render a Blade view to raw PDF bytes using mPDF:
     * - English/Latin uses DejaVu Sans (Regular + Bold + Oblique) from resources/fonts
     * - Bengali/Bangla automatically uses Noto Sans Bengali (Regular + Bold with full OTL shaping)
     * - Self-contained fontDir so vendor/mpdf/mpdf/ttfonts (~87 MB) is not needed in production
     * - Font subsetting enabled to keep PDFs lightweight (< 250 KB)
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    public function renderView(string $view, array $data = [], string $format = 'A4', array $options = []): string
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $tempDir = storage_path('app/mpdf-temp');
        if (! is_dir($tempDir)) {
            @mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $format,
            'tempDir' => $tempDir,
            'margin_left' => (float) ($options['margin_left'] ?? 14),
            'margin_right' => (float) ($options['margin_right'] ?? 14),
            'margin_top' => (float) ($options['margin_top'] ?? 14),
            'margin_bottom' => (float) ($options['margin_bottom'] ?? 14),
            'fontDir' => [resource_path('fonts')],
            'fontdata' => [
                'dejavusans' => [
                    'R' => 'DejaVuSans.ttf',
                    'B' => 'DejaVuSans-Bold.ttf',
                    'I' => 'DejaVuSans-Oblique.ttf',
                    'BI' => 'DejaVuSans-BoldOblique.ttf',
                    'useOTL' => 0xFF,
                    'useKashida' => 75,
                ],
                'notosansbengali' => [
                    'R' => 'NotoSansBengali-Regular.ttf',
                    'B' => 'NotoSansBengali-Bold.ttf',
                    'useOTL' => 0xFF,
                    'useKashida' => 75,
                ],
            ],
            'default_font' => 'dejavusans',
            'backupSubsFont' => ['dejavusans', 'notosansbengali'],
            'backupSIPFont' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'languageToFont' => new BengaliLanguageToFont,
            'useSubstitutions' => true,
            'percentSubset' => 30,
        ]);

        // Optional very faint logo watermark behind content (only when real logo file exists)
        $wmImage = $options['watermark_image'] ?? null;
        if (is_string($wmImage) && $wmImage !== '' && is_file($wmImage)) {
            $wmAlpha = (float) ($options['watermark_image_alpha'] ?? 0.035);
            $wmSize = $options['watermark_image_size'] ?? [72, 72];
            $mpdf->SetWatermarkImage($wmImage, $wmAlpha, $wmSize, 'F');
            $mpdf->showWatermarkImage = true;
            $mpdf->watermarkImgBehind = true;
        }

        $html = view($view, $data)->render();
        $mpdf->WriteHTML($html);

        return (string) $mpdf->Output('', Destination::STRING_RETURN);
    }
}

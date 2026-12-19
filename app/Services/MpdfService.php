<?php

namespace App\Services;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class MpdfService
{
    /**
     * Render a Blade view to raw PDF bytes using mPDF with Noto Sans Bengali
     * (Regular + Bold, OTL shaping + font subsetting) and optional watermark.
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

        $defaultConfig = (new ConfigVariables)->getDefaults();
        $fontDirs = $defaultConfig['fontDir'];

        $defaultFontConfig = (new FontVariables)->getDefaults();
        $fontData = $defaultFontConfig['fontdata'];

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $format,
            'tempDir' => $tempDir,
            'margin_left' => (float) ($options['margin_left'] ?? 10),
            'margin_right' => (float) ($options['margin_right'] ?? 10),
            'margin_top' => (float) ($options['margin_top'] ?? 10),
            'margin_bottom' => (float) ($options['margin_bottom'] ?? 10),
            'fontDir' => array_merge($fontDirs, [resource_path('fonts')]),
            'fontdata' => $fontData + [
                'notosansbengali' => [
                    'R' => 'NotoSansBengali-Regular.ttf',
                    'B' => 'NotoSansBengali-Bold.ttf',
                    'useOTL' => 0xFF,
                    'useKashida' => 75,
                ],
            ],
            'default_font' => 'notosansbengali',
            // Keep autoScriptToLang / autoLangToFont off so mPDF never swaps bold Bangla to solaimanlipi (which lacks Bold)
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'useSubstitutions' => true,
            'percentSubset' => 30,
        ]);

        // Optional behind-content watermark image (e.g. light company logo)
        $wmImage = $options['watermark_image'] ?? null;
        if (is_string($wmImage) && $wmImage !== '' && is_file($wmImage)) {
            $wmAlpha = (float) ($options['watermark_image_alpha'] ?? 0.06);
            $wmSize = $options['watermark_image_size'] ?? [90, 90];
            $mpdf->SetWatermarkImage($wmImage, $wmAlpha, $wmSize, 'F');
            $mpdf->showWatermarkImage = true;
            $mpdf->watermarkImgBehind = true;
        }

        // Optional behind-content watermark text (e.g. "RAHIMA ENTERPRISE")
        $wmText = $options['watermark_text'] ?? null;
        if (is_string($wmText) && trim($wmText) !== '') {
            $wmTextAlpha = (float) ($options['watermark_text_alpha'] ?? 0.06);
            $mpdf->SetWatermarkText(trim($wmText), $wmTextAlpha);
            $mpdf->showWatermarkText = true;
            $mpdf->watermarkTextAlpha = $wmTextAlpha;
            $mpdf->watermark_font = 'notosansbengali';
        }

        $html = view($view, $data)->render();
        $mpdf->WriteHTML($html);

        return (string) $mpdf->Output('', Destination::STRING_RETURN);
    }
}

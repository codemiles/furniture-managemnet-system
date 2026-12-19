<?php

namespace App\Services;

use App\Enums\AttachmentType;
use App\Enums\TransactionType;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\User;
use App\Support\ErpDate;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class InvoicePdfService
{
    public function __construct(
        private readonly MpdfService $mpdf,
    ) {}

    public function generateAndAttach(Order $order, AttachmentType $type, User $actor): OrderAttachment
    {
        $displayInvoiceNo = $this->formatInvoiceCode($order, $type);
        $pdfBytes = $this->renderInvoiceBytes($order, $type);

        $fileName = strtolower($displayInvoiceNo).'-'.now()->format('YmdHis').'-'.Str::lower(Str::random(4)).'.pdf';
        $relativePath = "invoices/{$order->id}/{$fileName}";

        Storage::disk('local')->put($relativePath, $pdfBytes);

        return OrderAttachment::query()->create([
            'order_id' => $order->id,
            'order_item_id' => null,
            'attachment_type' => $type,
            'file_url' => $relativePath,
            'caption' => $displayInvoiceNo,
            'uploaded_by_id' => $actor->id,
        ]);
    }

    public function renderInvoiceBytes(Order $order, AttachmentType $type): string
    {
        $order->loadMissing(['customer', 'items', 'paymentTransactions', 'salesManager', 'showroomManager']);

        $company = $this->companyDetails();
        $trackingUrl = $this->buildTrackingUrl($order);
        $shortTrackDomain = $this->formatShortTrackDomain();
        $qrSvgDataUri = $this->generateQrDataUri($trackingUrl);
        $logoInfo = $this->resolveLogo();
        $displayInvoiceNo = $this->formatInvoiceCode($order, $type);

        $advanceMethodLabel = $order->paymentTransactions
            ->firstWhere('transaction_type', TransactionType::Advance)
            ?->payment_method?->label();

        $dueCollected = round(max(0.0, (float) $order->total_paid - (float) $order->advance_paid), 2);

        $documentTitle = match ($type) {
            AttachmentType::AllPaidInvoicePdf => 'INVOICE – ALL PAID',
            AttachmentType::RevisedInvoicePdf => $order->revision_no > 0
                ? "REVISED INVOICE – R{$order->revision_no}"
                : 'REVISED INVOICE',
            default => 'INVOICE',
        };

        $mpdfOptions = [
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 8,
            'margin_bottom' => 8,
            'watermark_text' => $company['name'],
            'watermark_text_alpha' => 0.055,
        ];

        if ($logoInfo['file_path'] !== null) {
            $mpdfOptions['watermark_image'] = $logoInfo['file_path'];
            $mpdfOptions['watermark_image_alpha'] = 0.055;
            $mpdfOptions['watermark_image_size'] = [88, 88];
        }

        return $this->mpdf->renderView('pdf.invoice', [
            'order' => $order,
            'isDraft' => false,
            'company' => $company,
            'terms' => $this->resolveTerms($company),
            'documentTitle' => $documentTitle,
            'displayInvoiceNo' => $displayInvoiceNo,
            'attachmentType' => $type,
            'trackingUrl' => $trackingUrl,
            'shortTrackDomain' => $shortTrackDomain,
            'qrDataUri' => $qrSvgDataUri,
            'logoDataUri' => $logoInfo['data_uri'],
            'logoIsPlaceholder' => $logoInfo['is_placeholder'],
            'advanceMethodLabel' => $advanceMethodLabel,
            'dueCollected' => $dueCollected,
            'invoiceDateDhaka' => ErpDate::formatDhaka($order->approved_at ?? $order->created_at ?? now(), 'd M Y'),
            'approvedAtDhaka' => $order->approved_at ? ErpDate::formatDhaka($order->approved_at, 'd M Y, h:i A') : 'Pending',
            'generatedAtDhaka' => ErpDate::formatDhaka(now(), 'd M Y, h:i A'),
        ], 'A4', $mpdfOptions);
    }

    public function renderDraftSlipBytes(Order $order): string
    {
        $order->loadMissing(['customer', 'items', 'paymentTransactions', 'salesManager', 'showroomManager']);

        $company = $this->companyDetails();
        $logoInfo = $this->resolveLogo();
        $advanceMethodLabel = $order->paymentTransactions
            ->firstWhere('transaction_type', TransactionType::Advance)
            ?->payment_method?->label();
        $dueCollected = round(max(0.0, (float) $order->total_paid - (float) $order->advance_paid), 2);

        $mpdfOptions = [
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 8,
            'margin_bottom' => 8,
            'watermark_text' => $company['name'],
            'watermark_text_alpha' => 0.055,
        ];

        if ($logoInfo['file_path'] !== null) {
            $mpdfOptions['watermark_image'] = $logoInfo['file_path'];
            $mpdfOptions['watermark_image_alpha'] = 0.055;
            $mpdfOptions['watermark_image_size'] = [88, 88];
        }

        return $this->mpdf->renderView('pdf.invoice', [
            'order' => $order,
            'isDraft' => true,
            'company' => $company,
            'terms' => $this->resolveTerms($company),
            'documentTitle' => 'ORDER SLIP (DRAFT)',
            'displayInvoiceNo' => $order->invoice_no,
            'attachmentType' => null,
            'trackingUrl' => null,
            'shortTrackDomain' => $this->formatShortTrackDomain(),
            'qrDataUri' => null,
            'logoDataUri' => $logoInfo['data_uri'],
            'logoIsPlaceholder' => $logoInfo['is_placeholder'],
            'advanceMethodLabel' => $advanceMethodLabel,
            'dueCollected' => $dueCollected,
            'invoiceDateDhaka' => ErpDate::formatDhaka($order->created_at ?? now(), 'd M Y'),
            'approvedAtDhaka' => 'Pending Approval',
            'generatedAtDhaka' => ErpDate::formatDhaka(now(), 'd M Y, h:i A'),
        ], 'A4', $mpdfOptions);
    }

    public function formatInvoiceCode(Order $order, AttachmentType $type): string
    {
        $base = $order->invoice_no;

        if ($type === AttachmentType::RevisedInvoicePdf && $order->revision_no > 0) {
            return "{$base}-R{$order->revision_no}";
        }

        if ($type === AttachmentType::AllPaidInvoicePdf) {
            return "{$base}-PAID";
        }

        return $base;
    }

    public function buildTrackingUrl(Order $order): string
    {
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base === '') {
            $base = rtrim(url('/'), '/');
        }

        return $base.'/track-order?t='.$order->tracking_token;
    }

    public function formatShortTrackDomain(): string
    {
        $appUrl = trim((string) config('app.url', ''));
        $host = parse_url($appUrl, PHP_URL_HOST);

        if (is_string($host) && $host !== '') {
            return preg_replace('/^www\./i', '', $host).'/track';
        }

        return 'track-order';
    }

    public function generateQrDataUri(string $content): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(140, 1),
            new SvgImageBackEnd
        );

        $svg = (new Writer($renderer))->writeString($content);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * @return array{name: string, tagline: string, address: string, phones: string, logo: string}
     */
    public function companyDetails(): array
    {
        return [
            'name' => (string) config('company.name', 'RAHIMA ENTERPRISE'),
            'tagline' => (string) config('company.tagline', 'Furniture manufacturer & Interior design Creator'),
            'address' => (string) config('company.address', 'Shop No-24/32 Rupnagar R/A (Main Road), Mirpur, Dhaka-1216'),
            'phones' => (string) config('company.phones', '01901090672, 01777251612'),
            'logo' => (string) config('company.logo', 'public/images/logo.png'),
        ];
    }

    /**
     * @param  array{phones: string, address: string}  $company
     * @return array<int, string>
     */
    public function resolveTerms(array $company): array
    {
        $rawTerms = (array) config('company.terms', []);

        return array_values(array_map(static function ($line) use ($company): string {
            return str_replace(
                ['{COMPANY_PHONES}', '{COMPANY_ADDRESS}'],
                [$company['phones'], $company['address']],
                (string) $line
            );
        }, $rawTerms));
    }

    /**
     * Load high-resolution logo from config('company.logo') (default public/images/logo.png).
     * If missing, returns a crisp inline SVG placeholder so the PDF never looks blurry or broken.
     *
     * @return array{data_uri: string, file_path: ?string, is_placeholder: bool}
     */
    public function resolveLogo(): array
    {
        $configured = (string) config('company.logo', 'public/images/logo.png');
        $absPath = str_starts_with($configured, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\/\\\\]/', $configured)
            ? $configured
            : base_path($configured);

        if (is_file($absPath) && is_readable($absPath)) {
            $mime = mime_content_type($absPath) ?: 'image/png';
            $contents = file_get_contents($absPath);
            if ($contents !== false && $contents !== '') {
                return [
                    'data_uri' => 'data:'.$mime.';base64,'.base64_encode($contents),
                    'file_path' => $absPath,
                    'is_placeholder' => false,
                ];
            }
        }

        // Crisp monochrome vector monogram placeholder until public/images/logo.png is provided
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 96" width="120" height="96">'
            .'<rect x="4" y="4" width="112" height="88" rx="4" fill="none" stroke="#262626" stroke-width="4"/>'
            .'<rect x="10" y="10" width="100" height="76" rx="2" fill="none" stroke="#525252" stroke-width="1.5"/>'
            .'<text x="60" y="61" text-anchor="middle" font-family="sans-serif" font-size="42" font-weight="bold" fill="#1f1f1f" letter-spacing="2">RE</text>'
            .'</svg>';

        return [
            'data_uri' => 'data:image/svg+xml;base64,'.base64_encode($svg),
            'file_path' => null,
            'is_placeholder' => true,
        ];
    }
}

<?php

namespace App\Services;

use App\Enums\AttachmentType;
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
        $order->loadMissing(['customer', 'items', 'paymentTransactions', 'salesManager', 'showroomManager']);

        $trackingUrl = url('/track-order?t='.$order->tracking_token);
        $qrSvgDataUri = $this->generateQrDataUri($trackingUrl);
        $logoDataUri = $this->loadLogoDataUri();

        $displayInvoiceNo = $this->formatInvoiceCode($order, $type);

        $pdfBytes = $this->mpdf->renderView('pdf.invoice', [
            'order' => $order,
            'displayInvoiceNo' => $displayInvoiceNo,
            'attachmentType' => $type,
            'trackingUrl' => $trackingUrl,
            'qrDataUri' => $qrSvgDataUri,
            'logoDataUri' => $logoDataUri,
            'approvedAtDhaka' => ErpDate::formatDhaka($order->approved_at, 'd M Y, h:i A'),
            'generatedAtDhaka' => ErpDate::formatDhaka(now(), 'd M Y, h:i A'),
        ], 'A4');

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

    public function generateQrDataUri(string $content): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(140, 1),
            new SvgImageBackEnd
        );

        $svg = (new Writer($renderer))->writeString($content);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    private function loadLogoDataUri(): ?string
    {
        $path = (string) config('erp.logo_path');
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        $mime = mime_content_type($path) ?: 'image/jpeg';
        $contents = file_get_contents($path);

        return $contents === false ? null : 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}

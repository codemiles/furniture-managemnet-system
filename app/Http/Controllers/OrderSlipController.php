<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Enums\UserRole;
use App\Models\Order;
use App\Services\InvoicePdfService;
use App\Services\MpdfService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderSlipController extends Controller
{
    public function draft(Order $order, InvoicePdfService $invoicePdf): Response
    {
        abort_if(auth()->user()?->isRole(UserRole::FactoryManager), 403);
        Gate::authorize('view', $order);

        $pdfBytes = $invoicePdf->renderDraftSlipBytes($order);

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$order->invoice_no.'-draft-slip.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function invoice(Order $order): StreamedResponse|Response
    {
        abort_if(auth()->user()?->isRole(UserRole::FactoryManager), 403);
        Gate::authorize('view', $order);

        $forPrint = request()->boolean('print');

        if ($forPrint && $order->internal_status->isApprovedOrLater()) {
            $type = $order->all_paid_invoice_generated_at !== null
                ? AttachmentType::AllPaidInvoicePdf
                : ($order->revision_no > 0 ? AttachmentType::RevisedInvoicePdf : AttachmentType::InvoicePdf);

            $invoicePdf = app(InvoicePdfService::class);
            $pdfBytes = $invoicePdf->renderInvoiceBytes($order, $type, forPrint: true);
            $fileName = $invoicePdf->formatInvoiceCode($order, $type).'-print.pdf';

            return response($pdfBytes, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$fileName.'"',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        $attachment = $order->latestInvoiceAttachment();
        if (! $attachment && $order->internal_status->isApprovedOrLater()) {
            $type = $order->all_paid_invoice_generated_at !== null
                ? AttachmentType::AllPaidInvoicePdf
                : ($order->revision_no > 0 ? AttachmentType::RevisedInvoicePdf : AttachmentType::InvoicePdf);

            $attachment = app(InvoicePdfService::class)->generateAndAttach($order, $type, auth()->user());
        }
        abort_if(! $attachment, 404, 'Invoice PDF not generated yet.');

        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->file_url), 404);

        $fileName = ($attachment->caption ?: $order->invoice_no).'.pdf';

        return $disk->response($attachment->file_url, $fileName, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}

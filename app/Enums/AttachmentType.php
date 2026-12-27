<?php

namespace App\Enums;

enum AttachmentType: string
{
    case ReferenceDesign = 'reference_design';
    case ProductSamplePhoto = 'product_sample_photo';
    case ColorSamplePhoto = 'color_sample_photo';
    case RawProductionPhoto = 'raw_production_photo';
    case PolishedConfirmationPhoto = 'polished_confirmation_photo';
    case ServicingIssuePhoto = 'servicing_issue_photo';
    case InvoicePdf = 'invoice_pdf';
    case RevisedInvoicePdf = 'revised_invoice_pdf';
    case AllPaidInvoicePdf = 'all_paid_invoice_pdf';

    public function isInvoice(): bool
    {
        return in_array($this, [
            self::InvoicePdf,
            self::RevisedInvoicePdf,
            self::AllPaidInvoicePdf,
        ], true);
    }
}

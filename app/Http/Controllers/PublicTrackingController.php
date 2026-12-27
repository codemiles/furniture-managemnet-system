<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Enums\OrderStatus;
use App\Enums\TransactionType;
use App\Http\Requests\PublicTrackingRequest;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Services\ImageOptimizationService;
use App\Services\InvoicePdfService;
use App\Services\WhatsappMessageService;
use App\Support\ErpDate;
use App\Support\WhatsappLink;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicTrackingController extends Controller
{
    public function index(PublicTrackingRequest $request): Response
    {
        $token = $request->trackingToken();
        if ($token !== '') {
            return $this->renderTierTwo($token);
        }

        $query = $request->searchQuery();
        if ($query !== '') {
            return $this->renderTierOneSearch($request, $query);
        }

        return response()->view('tracking.index', [
            'mode' => 'search',
            'query' => '',
            'results' => [],
        ]);
    }

    public function shortInvoice(Request $request, string $code): StreamedResponse|Response
    {
        $rateKey = 'public_track_token:'.sha1((string) $request->ip());
        abort_unless(RateLimiter::attempt($rateKey, 30, static fn (): bool => true, 60), 429);

        $order = Order::withTrashed()
            ->where('short_code', $code)
            ->first();

        abort_if(! $order, 404);

        if ($order->trashed()) {
            return $this->renderUnavailableOrderResponse();
        }

        $attachment = $order->latestInvoiceAttachment();
        if (! $attachment && $order->internal_status->isApprovedOrLater() && $order->showroomManager) {
            $type = $order->all_paid_invoice_generated_at !== null
                ? AttachmentType::AllPaidInvoicePdf
                : ($order->revision_no > 0 ? AttachmentType::RevisedInvoicePdf : AttachmentType::InvoicePdf);

            $attachment = app(InvoicePdfService::class)->generateAndAttach($order, $type, $order->showroomManager);
        }
        abort_if(! $attachment, 404, 'Invoice PDF is not available yet.');

        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->file_url), 404);

        $fileName = ($attachment->caption ?: $order->invoice_no).'.pdf';

        return $disk->response($attachment->file_url, $fileName, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function shortTracking(Request $request, string $code): Response
    {
        $rateKey = 'public_track_token:'.sha1((string) $request->ip());
        if (! RateLimiter::attempt($rateKey, 30, static fn (): bool => true, 60)) {
            return response()->view('tracking.index', [
                'mode' => 'rate_limited',
                'query' => '',
                'results' => [],
            ], 429);
        }

        $order = Order::withTrashed()
            ->where('short_code', $code)
            ->first();

        abort_if(! $order || empty($order->tracking_token), 404);

        if ($order->trashed()) {
            return $this->renderUnavailableOrderResponse();
        }

        return $this->renderTierTwo((string) $order->tracking_token, skipRateLimit: true);
    }

    private function renderUnavailableOrderResponse(): Response
    {
        return response()->view('tracking.unavailable', [
            'company' => config('company'),
        ], 410);
    }

    public function downloadInvoice(PublicTrackingRequest $request): StreamedResponse
    {
        $token = $request->trackingToken();
        abort_if(strlen($token) < 32, 404);

        $rateKey = 'public_track_token:'.sha1((string) $request->ip());
        abort_unless(RateLimiter::attempt($rateKey, 30, static fn (): bool => true, 60), 429);

        $order = Order::query()
            ->where('tracking_token', $token)
            ->firstOrFail();

        $attachment = $order->latestInvoiceAttachment();
        if (! $attachment && $order->internal_status->isApprovedOrLater() && $order->showroomManager) {
            $type = $order->all_paid_invoice_generated_at !== null
                ? AttachmentType::AllPaidInvoicePdf
                : ($order->revision_no > 0 ? AttachmentType::RevisedInvoicePdf : AttachmentType::InvoicePdf);

            $attachment = app(InvoicePdfService::class)->generateAndAttach($order, $type, $order->showroomManager);
        }
        abort_if(! $attachment, 404, 'Invoice PDF is not available yet.');

        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->file_url), 404);

        $fileName = ($attachment->caption ?: $order->invoice_no).'.pdf';

        return $disk->response($attachment->file_url, $fileName, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function showPolishedPhoto(PublicTrackingRequest $request, OrderAttachment $attachment): StreamedResponse
    {
        $token = $request->trackingToken();
        abort_if(strlen($token) < 32, 404);

        $rateKey = 'public_track_token:'.sha1((string) $request->ip());
        abort_unless(RateLimiter::attempt($rateKey, 30, static fn (): bool => true, 60), 429);

        abort_unless($attachment->attachment_type === AttachmentType::PolishedConfirmationPhoto, 404);

        $attachment->loadMissing('order:id,tracking_token');
        $orderToken = (string) ($attachment->order?->tracking_token ?? '');
        abort_unless($orderToken !== '' && hash_equals($orderToken, $token), 404);

        $path = ltrim(str_replace('\\', '/', trim((string) $attachment->file_url)), '/');
        abort_if($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'order-attachments/'), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        if ($request->boolean('thumb')) {
            $thumbPath = ImageOptimizationService::thumbnailPathFor($path);
            if ($thumbPath !== '' && $disk->exists($thumbPath)) {
                $path = $thumbPath;
            }
        }

        $mime = (string) ($disk->mimeType($path) ?: '');
        $safeImages = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $headers = [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (! in_array($mime, $safeImages, true)) {
            $headers['Content-Security-Policy'] = 'sandbox';

            return $disk->download($path, basename($path), $headers);
        }

        return $disk->response($path, null, $headers);
    }

    private function renderTierOneSearch(PublicTrackingRequest $request, string $query): Response
    {
        $limit = (int) config('erp.public_tracking.search_rate_limit_per_minute', 10);
        $rateKey = 'public_track_search:'.sha1((string) $request->ip());

        $allowed = RateLimiter::attempt($rateKey, $limit, static fn (): bool => true, 60);

        if (! $allowed) {
            return response()->view('tracking.index', [
                'mode' => 'rate_limited',
                'query' => $query,
                'results' => [],
            ], 429);
        }

        $normalizedUpper = strtoupper($query);

        $matchedCustomerIds = Customer::query()
            ->where('customer_code', $normalizedUpper)
            ->orWhere('primary_phone', $query)
            ->pluck('id');

        $orders = Order::query()
            ->select(['id', 'invoice_no', 'customer_id', 'internal_status', 'expected_delivery_date', 'delivered_at'])
            ->with(['customer:id,customer_code', 'items:id,order_id,model_code_snapshot,model_name_snapshot,quantity'])
            ->where(function ($q) use ($normalizedUpper, $matchedCustomerIds): void {
                $q->where('invoice_no', $normalizedUpper);
                if ($matchedCustomerIds->isNotEmpty()) {
                    $q->orWhereIn('customer_id', $matchedCustomerIds);
                }
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $companyCallTel = $this->companyCallTel();

        // Strictly project ONLY Tier 1 safe fields (never name, phone, address, money, token, or invoice link).
        $results = $orders->map(function (Order $order): array {
            $deliveryInfo = $this->formatDeliveryInfo($order);

            return [
                'invoice_no' => $order->invoice_no,
                'customer_code' => $order->customer->customer_code,
                'public_status' => $order->internal_status->publicLabel(),
                'status_line' => $this->plainStatusLine($order->internal_status),
                'public_step_index' => $order->internal_status->publicStepIndex(),
                'is_delivered' => $order->internal_status === OrderStatus::Delivered,
                'is_cancelled' => $order->internal_status === OrderStatus::Cancelled,
                'is_servicing' => $order->internal_status === OrderStatus::ServicingRequired,
                'expected_delivery_date' => $deliveryInfo['date'],
                'delivery_label' => $deliveryInfo['label'],
                'delivery_hint' => $deliveryInfo['hint'],
                'whatsapp_url' => $this->buildCompanyWhatsappUrl($order->invoice_no),
                'items' => $order->items->map(fn ($item): array => [
                    'model_code' => $item->model_code_snapshot,
                    'model_name' => $item->model_name_snapshot,
                    'quantity' => $item->quantity,
                ])->all(),
            ];
        })->all();

        return response()->view('tracking.index', [
            'mode' => 'tier1',
            'query' => $query,
            'results' => $results,
            'companyCallTel' => $companyCallTel,
        ]);
    }

    private function renderTierTwo(string $token, bool $skipRateLimit = false): Response
    {
        if (! $skipRateLimit) {
            $rateKey = 'public_track_token:'.sha1((string) request()->ip());
            if (! RateLimiter::attempt($rateKey, 30, static fn (): bool => true, 60)) {
                return response()->view('tracking.index', [
                    'mode' => 'rate_limited',
                    'query' => '',
                    'results' => [],
                ], 429);
            }
        }

        if (strlen($token) < 32) {
            return response()->view('tracking.index', [
                'mode' => 'invalid_token',
                'query' => '',
                'results' => [],
            ], 404);
        }

        $order = Order::query()
            ->with(['customer', 'items', 'paymentTransactions', 'attachments'])
            ->where('tracking_token', $token)
            ->first();

        if (! $order) {
            return response()->view('tracking.index', [
                'mode' => 'invalid_token',
                'query' => '',
                'results' => [],
            ], 404);
        }

        $dueTransactions = $order->paymentTransactions
            ->where('transaction_type', TransactionType::DueCollection)
            ->values();

        $duePaid = $dueTransactions->reduce(
            fn (string $carry, $tx): string => bcadd($carry, (string) $tx->amount, 2),
            '0.00'
        );

        $latestInvoice = $order->latestInvoiceAttachment();
        $polishedPhotos = $order->attachments
            ->where('attachment_type', AttachmentType::PolishedConfirmationPhoto)
            ->values();

        $waService = app(WhatsappMessageService::class);
        $waMessage = $waService->renderTemplate('tracking_query', [
            'company_name' => (string) config('erp.company_name'),
            'invoice_no' => (string) $order->invoice_no,
            'customer_code' => (string) $order->customer->customer_code,
        ]);
        $whatsappChatUrl = WhatsappLink::buildUrl((string) config('erp.whatsapp_number'), $waMessage)
            ?? ('https://wa.me/?text='.rawurlencode($waMessage));

        $confirmMessage = $waService->renderTemplate('tracking_confirm', [
            'company_name' => (string) config('erp.company_name'),
            'invoice_no' => (string) $order->invoice_no,
            'customer_code' => (string) $order->customer->customer_code,
        ]);
        $confirmOnWhatsappUrl = WhatsappLink::buildUrl((string) config('erp.whatsapp_number'), $confirmMessage)
            ?? ('https://wa.me/?text='.rawurlencode($confirmMessage));

        $deliveryInfo = $this->formatDeliveryInfo($order);

        return response()->view('tracking.index', [
            'mode' => 'tier2',
            'query' => '',
            'order' => $order,
            'statusLine' => $this->plainStatusLine($order->internal_status),
            'deliveryInfo' => $deliveryInfo,
            'companyCallTel' => $this->companyCallTel(),
            'duePaid' => $duePaid,
            'dueTransactions' => $dueTransactions,
            'latestInvoice' => $latestInvoice,
            'polishedPhotos' => $polishedPhotos,
            'whatsappChatUrl' => $whatsappChatUrl,
            'confirmOnWhatsappUrl' => $confirmOnWhatsappUrl,
        ])->header('Cache-Control', 'no-store, private');
    }

    private function plainStatusLine(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::PolishRunning => 'Your furniture is getting its final finish',
            OrderStatus::ReadyToDelivery => 'Your furniture is ready for delivery',
            OrderStatus::Delivered => 'Delivered — thank you!',
            OrderStatus::Cancelled => 'This order has been cancelled',
            OrderStatus::ServicingRequired => 'Servicing in progress',
            default => 'Your furniture is being made',
        };
    }

    /**
     * @return array{label: string, date: string, hint: ?string}
     */
    private function formatDeliveryInfo(Order $order): array
    {
        if ($order->internal_status === OrderStatus::Delivered) {
            $deliveredDate = $order->delivered_at
                ? ErpDate::formatDhaka($order->delivered_at, 'j M Y')
                : ($order->expected_delivery_date?->format('j M Y') ?? '—');

            return [
                'label' => 'Delivered',
                'date' => $deliveredDate,
                'hint' => null,
            ];
        }

        if (! $order->expected_delivery_date) {
            return [
                'label' => 'Expected delivery',
                'date' => 'To be confirmed',
                'hint' => null,
            ];
        }

        $todayDhaka = ErpDate::nowDhaka()->startOfDay();
        $expected = Carbon::parse($order->expected_delivery_date->toDateString(), ErpDate::displayTimezone())->startOfDay();
        $dateFormatted = $expected->format('j M Y');

        if ($order->internal_status === OrderStatus::Cancelled) {
            return [
                'label' => 'Expected delivery',
                'date' => $dateFormatted,
                'hint' => null,
            ];
        }

        $diffDays = (int) $todayDhaka->diffInDays($expected, false);
        $hint = null;
        if ($diffDays === 0) {
            $hint = 'today';
        } elseif ($diffDays === 1) {
            $hint = 'in 1 day';
        } elseif ($diffDays > 1) {
            $hint = "in {$diffDays} days";
        }
        // If past date and not delivered: show ONLY the date (never "overdue" wording to customers)

        return [
            'label' => 'Expected delivery',
            'date' => $dateFormatted,
            'hint' => $hint,
        ];
    }

    private function companyCallTel(): ?string
    {
        $rawPhones = (string) config('company.phones', config('erp.company_phone', ''));
        $first = trim(explode(',', $rawPhones)[0] ?? '');
        $digits = preg_replace('/\D+/', '', $first) ?? '';

        return $digits !== '' ? 'tel:'.$digits : null;
    }

    private function buildCompanyWhatsappUrl(string $invoiceNo): string
    {
        $text = "Hello, I have a question about my order {$invoiceNo}.";

        return WhatsappLink::buildUrl((string) config('erp.whatsapp_number'), $text)
            ?? ('https://wa.me/?text='.rawurlencode($text));
    }
}

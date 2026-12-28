<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServicingTicketStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Models\WhatsappLog;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use App\Support\InvoiceDeliveryStatus;
use App\Support\WhatsappLink;
use Illuminate\Auth\Access\AuthorizationException;

class WhatsappMessageService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
    ) {}

    public static function canUse(?User $user): bool
    {
        return $user !== null && ($user->isRole(UserRole::ShowroomManager) || $user->isAdminTier());
    }

    /**
     * Render any centralized message template from config/whatsapp_messages.php.
     *
     * @param  array<string, string>  $vars
     */
    public function renderTemplate(string $type, array $vars): string
    {
        $template = (string) config("whatsapp_messages.{$type}", '');
        if ($template === '') {
            return '';
        }

        $replacements = [];
        foreach ($vars as $key => $val) {
            $replacements['{'.$key.'}'] = $val;
        }

        return strtr($template, $replacements);
    }

    public function hasAlternatePhone(Order $order): bool
    {
        $order->loadMissing('customer');

        return WhatsappLink::normalizeBangladeshPhone($order->customer?->alt_phone) !== null;
    }

    /**
     * @return array<string, string>
     */
    public function phoneOptions(Order $order): array
    {
        $order->loadMissing('customer');
        $options = [];

        $primary = trim((string) ($order->customer?->primary_phone ?? ''));
        if (WhatsappLink::normalizeBangladeshPhone($primary) !== null) {
            $options['primary'] = "Primary ({$primary})";
        }

        $alt = trim((string) ($order->customer?->alt_phone ?? ''));
        if (WhatsappLink::normalizeBangladeshPhone($alt) !== null) {
            $options['alt'] = "Alternate ({$alt})";
        }

        return $options;
    }

    public function resolvePhone(Order $order, string $choice = 'primary'): ?string
    {
        $order->loadMissing('customer');

        if ($choice === 'alt') {
            return WhatsappLink::normalizeBangladeshPhone($order->customer?->alt_phone);
        }

        $primary = WhatsappLink::normalizeBangladeshPhone($order->customer?->primary_phone);
        if ($primary !== null) {
            return $primary;
        }

        return WhatsappLink::normalizeBangladeshPhone($order->customer?->alt_phone);
    }

    public function formatMoney(string|float|int|null $amount): string
    {
        return str_replace('৳ ', '৳', ErpMoney::format($amount));
    }

    public function formatItemsSummary(Order $order): string
    {
        $order->loadMissing('items');
        $items = $order->items->values();
        if ($items->isEmpty()) {
            return 'ফার্নিচার';
        }

        $parts = [];
        foreach ($items->take(3) as $item) {
            $name = trim((string) ($item->model_name_snapshot ?? ''));
            $code = trim((string) ($item->model_code_snapshot ?? ''));
            $qty = (int) ($item->quantity ?? 1);

            if ($name !== '' && $code !== '' && strcasecmp($name, $code) !== 0) {
                $parts[] = "{$name} ({$code}) × {$qty}";
            } elseif ($name !== '') {
                $parts[] = "{$name} × {$qty}";
            } elseif ($code !== '') {
                $parts[] = "{$code} × {$qty}";
            }
        }

        $extra = $items->count() - 3;
        $summary = implode(', ', $parts);
        if ($extra > 0) {
            $summary .= $extra === 1 ? ' + 1 more item' : " + {$extra} more items";
        }

        if ($summary === '') {
            $summary = 'ফার্নিচার';
        }

        if (bccomp((string) ($order->mattress_price ?? '0'), '0.00', 2) > 0) {
            $summary .= ' + ম্যাট্রেস';
        }

        return $summary;
    }

    public function companyPrimaryPhone(): string
    {
        $raw = (string) config('company.phones', config('erp.company_phone', ''));
        $first = trim(explode(',', $raw)[0] ?? '');

        return $first !== '' ? $first : '01901090672';
    }

    public function shortInvoiceUrl(Order $order): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $code = $order->ensureShortCode();

        return "{$baseUrl}/i/{$code}";
    }

    public function shortTrackingUrl(Order $order): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $code = $order->ensureShortCode();

        return "{$baseUrl}/t/{$code}";
    }

    public function buildMessageForOrder(Order $order, string $type, ?string $customNote = null): string
    {
        $order->loadMissing(['customer', 'items']);

        $invoiceLink = $this->shortInvoiceUrl($order);
        $trackingLink = $this->shortTrackingUrl($order);
        $polishLink = $trackingLink.'#polished-photos';

        $grandTotalFormatted = $this->formatMoney($order->grand_total);
        $paidFormatted = $this->formatMoney($order->total_paid);
        $dueFormatted = $this->formatMoney($order->due_amount);
        $isDueZero = bccomp((string) ($order->due_amount ?? '0'), '0.00', 2) <= 0;

        $readyDueLine = $isDueZero
            ? '✅ সম্পূর্ণ পেমেন্ট পরিশোধিত'
            : "⏳ ডেলিভারির সময় পরিশোধ করতে হবে: *{$dueFormatted}*";

        $deliveryDate = $order->expected_delivery_date
            ? $order->expected_delivery_date->format('d M Y')
            : '—';

        $noteText = filled($customNote) ? "\n📝 নোট: ".trim((string) $customNote) : '';
        $companyName = strtoupper((string) config('company.name', config('erp.company_name', 'RAHIMA ENTERPRISE')));

        return $this->renderTemplate($type, [
            'customer_name' => (string) ($order->customer?->full_name ?? 'গ্রাহক'),
            'customer_code' => (string) ($order->customer?->customer_code ?? ''),
            'invoice_no' => (string) $order->invoice_no,
            'items' => $this->formatItemsSummary($order),
            'delivery_date' => $deliveryDate,
            'grand_total' => $grandTotalFormatted,
            'total' => $grandTotalFormatted,
            'paid' => $paidFormatted,
            'total_paid' => $paidFormatted,
            'due' => $dueFormatted,
            'ready_due_line' => $readyDueLine,
            'invoice_link' => $invoiceLink,
            'tracking_link' => $trackingLink,
            'polish_link' => $polishLink,
            'link' => $type === 'polish_confirmation' ? $polishLink : $trackingLink,
            'note' => $noteText,
            'company_phone' => $this->companyPrimaryPhone(),
            'company_name' => $companyName,
        ]);
    }

    public function buildUrlForOrder(
        Order $order,
        string $type,
        string $phoneChoice = 'primary',
        ?string $customNote = null,
    ): ?string {
        $phone = $this->resolvePhone($order, $phoneChoice);
        if ($phone === null) {
            return null;
        }

        $message = $this->buildMessageForOrder($order, $type, $customNote);

        return WhatsappLink::buildUrl($phone, $message);
    }

    /**
     * Record that staff opened a WhatsApp link for this order, and return the wa.me URL.
     *
     * @return array{url: ?string, phone: ?string, log: ?WhatsappLog}
     */
    public function openAndLog(
        User $actor,
        Order $order,
        string $type,
        string $phoneChoice = 'primary',
        ?string $customNote = null,
    ): array {
        if (! self::canUse($actor)) {
            throw new AuthorizationException('You are not authorized to open customer WhatsApp actions.');
        }

        $phone = $this->resolvePhone($order, $phoneChoice);
        if ($phone === null) {
            return ['url' => null, 'phone' => null, 'log' => null];
        }

        $message = $this->buildMessageForOrder($order, $type, $customNote);
        $url = WhatsappLink::buildUrl($phone, $message);

        $log = WhatsappLog::query()->create([
            'order_id' => $order->id,
            'message_type' => $type,
            'phone' => $phone,
            'user_id' => $actor->id,
            'opened_at' => now(),
        ]);

        if (in_array($type, ['invoice', 'revised_invoice', 'all_paid_invoice'], true)) {
            $order->forceFill(['whatsapp_sent_at' => now()])->save();
        }

        $this->activityLogger->log(
            'WHATSAPP_OPENED',
            "Opened WhatsApp ({$type}) for [{$order->invoice_no}] to {$phone}.",
            $actor,
            'order',
            $order->id
        );

        return ['url' => $url, 'phone' => $phone, 'log' => $log];
    }

    public function logPdfShare(User $actor, Order $order, string $action = 'pdf_share'): WhatsappLog
    {
        if (! self::canUse($actor)) {
            throw new AuthorizationException('You are not authorized to share invoice PDFs via WhatsApp.');
        }

        $messageType = in_array($action, ['pdf_share', 'pdf_download'], true) ? $action : 'pdf_share';
        $phone = $this->resolvePhone($order, 'primary') ?? '—';

        $log = WhatsappLog::query()->create([
            'order_id' => $order->id,
            'message_type' => $messageType,
            'phone' => $phone,
            'user_id' => $actor->id,
            'opened_at' => now(),
        ]);

        $this->activityLogger->log(
            'WHATSAPP_PDF_SHARED',
            "Used {$messageType} for [{$order->invoice_no}].",
            $actor,
            'order',
            $order->id
        );

        return $log;
    }

    /**
     * Manually mark an approved order's invoice as sent (e.g. printed or handed over in person).
     * Never deletes old log rows; records who and when in whatsapp_logs, order_status_history, and activity_logs.
     */
    public function markInvoiceAsSent(User $actor, Order $order, ?string $note = null): WhatsappLog
    {
        if (! self::canUse($actor)) {
            throw new AuthorizationException('You are not authorized to update invoice sent status.');
        }

        $phone = $this->resolvePhone($order, 'primary') ?? '—';
        $log = WhatsappLog::query()->create([
            'order_id' => $order->id,
            'message_type' => InvoiceDeliveryStatus::INVOICE_SENT_TYPES[4], // invoice_marked_sent
            'phone' => $phone,
            'user_id' => $actor->id,
            'opened_at' => now(),
        ]);

        $order->forceFill(['whatsapp_sent_at' => now()])->save();

        $cleanNote = trim((string) ($note ?? ''));
        $remarks = 'Invoice marked as sent (printed / handed over)'.($cleanNote !== '' ? ": {$cleanNote}" : '.');

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => $order->internal_status->value,
            'to_status' => $order->internal_status->value,
            'changed_by_id' => $actor->id,
            'changed_by_role' => $actor->role->value,
            'remarks' => $remarks,
        ]);

        $this->activityLogger->log(
            'INVOICE_MARKED_SENT',
            "Marked invoice as sent for [{$order->invoice_no}].".($cleanNote !== '' ? " Note: {$cleanNote}" : ''),
            $actor,
            'order',
            $order->id
        );

        return $log;
    }

    /**
     * Manually mark an approved order's invoice as NOT sent (e.g. tapped by mistake).
     * Never deletes old log rows; appends an invoice_marked_not_sent row and records history.
     */
    public function markInvoiceAsNotSent(User $actor, Order $order, ?string $note = null): WhatsappLog
    {
        if (! self::canUse($actor)) {
            throw new AuthorizationException('You are not authorized to update invoice sent status.');
        }

        $phone = $this->resolvePhone($order, 'primary') ?? '—';
        $log = WhatsappLog::query()->create([
            'order_id' => $order->id,
            'message_type' => InvoiceDeliveryStatus::INVOICE_UNSENT_TYPE,
            'phone' => $phone,
            'user_id' => $actor->id,
            'opened_at' => now(),
        ]);

        $cleanNote = trim((string) ($note ?? ''));
        $remarks = 'Invoice marked as not sent'.($cleanNote !== '' ? ": {$cleanNote}" : '.');

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => $order->internal_status->value,
            'to_status' => $order->internal_status->value,
            'changed_by_id' => $actor->id,
            'changed_by_role' => $actor->role->value,
            'remarks' => $remarks,
        ]);

        $this->activityLogger->log(
            'INVOICE_MARKED_NOT_SENT',
            "Marked invoice as not sent for [{$order->invoice_no}].".($cleanNote !== '' ? " Note: {$cleanNote}" : ''),
            $actor,
            'order',
            $order->id
        );

        return $log;
    }

    /**
     * @return array{count: int, last_sent_dhaka: ?string, last_sent_short: ?string, last_by: ?string}
     */
    public function sentStatsFor(Order $order, string $type): array
    {
        if ($order->relationLoaded('whatsappLogs')) {
            $matching = $order->whatsappLogs
                ->where('message_type', $type)
                ->sortByDesc('id')
                ->values();
            $count = $matching->count();
            $latest = $matching->first();
        } else {
            $query = WhatsappLog::query()
                ->where('order_id', $order->id)
                ->where('message_type', $type);
            $count = (clone $query)->count();
            $latest = $count > 0 ? $query->with('user:id,name')->orderByDesc('id')->first() : null;
        }

        if ($count === 0 || ! $latest) {
            return [
                'count' => 0,
                'last_sent_dhaka' => null,
                'last_sent_short' => null,
                'last_by' => null,
            ];
        }

        return [
            'count' => $count,
            'last_sent_dhaka' => ErpDate::formatDhaka($latest->opened_at, 'j M Y, g:i A'),
            'last_sent_short' => ErpDate::formatDhaka($latest->opened_at, 'j M, g:i A'),
            'last_by' => $latest->user?->name ?? 'Staff',
        ];
    }

    public function lastOpenedFor(Order $order, string $type): ?WhatsappLog
    {
        if ($order->relationLoaded('whatsappLogs')) {
            return $order->whatsappLogs
                ->where('message_type', $type)
                ->sortByDesc('id')
                ->first();
        }

        return WhatsappLog::query()
            ->with('user:id,name')
            ->where('order_id', $order->id)
            ->where('message_type', $type)
            ->orderByDesc('id')
            ->first();
    }

    public function lastOpenedLabel(Order $order, string $type): ?string
    {
        $stats = $this->sentStatsFor($order, $type);
        if ($stats['count'] === 0) {
            return null;
        }

        return "{$stats['last_sent_dhaka']} · {$stats['last_by']}";
    }

    public function canShowAllPaidButton(?User $user, Order $order): bool
    {
        return self::canUse($user)
            && $order->internal_status === OrderStatus::Delivered
            && $order->payment_status === PaymentStatus::AllPaid;
    }

    public function canShowRevisedButton(?User $user, Order $order): bool
    {
        return self::canUse($user)
            && $order->internal_status->isApprovedOrLater()
            && (int) $order->revision_no > 0;
    }

    public function canShowCancelledButton(?User $user, Order $order): bool
    {
        return self::canUse($user)
            && $order->internal_status === OrderStatus::Cancelled;
    }

    public function servicingMessageTypeFor(Order $order): ?string
    {
        if ($order->delivered_at === null && $order->internal_status !== OrderStatus::ServicingRequired) {
            return null;
        }

        $order->loadMissing('servicingTickets');

        $openTicket = $order->servicingTickets
            ->first(fn ($t): bool => $t->status === ServicingTicketStatus::Required);

        if ($openTicket !== null || $order->internal_status === OrderStatus::ServicingRequired) {
            return 'servicing_opened';
        }

        $completedTicket = $order->servicingTickets
            ->sortByDesc('id')
            ->first(fn ($t): bool => $t->status === ServicingTicketStatus::Done);

        if ($completedTicket !== null) {
            return 'servicing_completed';
        }

        return null;
    }

    public function canShowServicingButton(?User $user, Order $order): bool
    {
        return self::canUse($user) && $this->servicingMessageTypeFor($order) !== null;
    }
}

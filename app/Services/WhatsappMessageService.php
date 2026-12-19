<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServicingTicketStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsappLog;
use App\Support\ErpDate;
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

    public function buildMessageForOrder(Order $order, string $type, ?string $customNote = null): string
    {
        $order->loadMissing(['customer', 'items']);

        $baseTrackingLink = url('/track-order?t='.$order->tracking_token);
        $link = $type === 'polish_confirmation'
            ? $baseTrackingLink.'#polished-photos'
            : $baseTrackingLink;

        $models = $order->items->pluck('model_code_snapshot')->filter()->unique()->implode(', ');
        $modelsText = $models !== '' ? " — {$models}" : '';
        $noteText = filled($customNote) ? "\nনোট: ".trim((string) $customNote) : '';

        return $this->renderTemplate($type, [
            'customer_name' => (string) ($order->customer?->full_name ?? 'গ্রাহক'),
            'customer_code' => (string) ($order->customer?->customer_code ?? ''),
            'invoice_no' => (string) $order->invoice_no,
            'models' => $modelsText,
            'total' => number_format((float) $order->grand_total, 2),
            'paid' => number_format((float) $order->total_paid, 2),
            'due' => number_format((float) $order->due_amount, 2),
            'note' => $noteText,
            'link' => $link,
            'company_name' => (string) config('erp.company_name', 'Rahima Enterprise'),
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
        $log = $this->lastOpenedFor($order, $type);
        if (! $log) {
            return null;
        }

        $when = ErpDate::formatDhaka($log->opened_at, 'd M Y, h:i A');
        $by = $log->user?->name ?? 'Staff';

        return "Last opened: {$when} by {$by}";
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

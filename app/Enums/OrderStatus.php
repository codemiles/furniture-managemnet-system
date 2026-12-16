<?php

namespace App\Enums;

enum OrderStatus: string
{
    case PendingApproval = 'pending_approval';
    case CorrectionNeeded = 'correction_needed';
    case OrderApproved = 'order_approved';
    case InProduction = 'in_production';
    case ProductionDone = 'production_done';
    case PolishRunning = 'polish_running';
    case ReadyToDelivery = 'ready_to_delivery';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case ServicingRequired = 'servicing_required';

    public function label(): string
    {
        return match ($this) {
            self::PendingApproval => 'Pending Approval',
            self::CorrectionNeeded => 'Correction Needed',
            self::OrderApproved => 'Order Approved',
            self::InProduction => 'In Production',
            self::ProductionDone => 'Production Done',
            self::PolishRunning => 'Polish / Burnish Running',
            self::ReadyToDelivery => 'Ready to Deliver',
            self::Delivered => 'Delivered',
            self::Cancelled => 'Cancelled',
            self::ServicingRequired => 'Servicing Required',
        };
    }

    /**
     * Customer-facing public status label (Section 2B).
     */
    public function publicLabel(): string
    {
        return match ($this) {
            self::PendingApproval,
            self::CorrectionNeeded,
            self::OrderApproved,
            self::InProduction,
            self::ProductionDone => 'Production Processing',
            self::PolishRunning => 'Polish Processing',
            self::ReadyToDelivery => 'Ready to Delivery',
            self::Delivered => 'Delivered',
            self::ServicingRequired => 'Servicing In Progress',
            self::Cancelled => 'Order Cancelled',
        };
    }

    /**
     * 1-based step index on the 4-step customer tracker (0 when cancelled, 5 when servicing).
     */
    public function publicStepIndex(): int
    {
        return match ($this) {
            self::PendingApproval,
            self::CorrectionNeeded,
            self::OrderApproved,
            self::InProduction,
            self::ProductionDone => 1,
            self::PolishRunning => 2,
            self::ReadyToDelivery => 3,
            self::Delivered => 4,
            self::ServicingRequired => 5,
            self::Cancelled => 0,
        };
    }

    public function isEditableBySales(): bool
    {
        return in_array($this, [self::PendingApproval, self::CorrectionNeeded], true);
    }

    public function isApprovedOrLater(): bool
    {
        return ! in_array($this, [self::PendingApproval, self::CorrectionNeeded, self::Cancelled], true);
    }
}

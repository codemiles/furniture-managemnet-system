<?php

namespace App\Policies;

use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SalesManager,
            UserRole::ShowroomManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
            UserRole::FactoryManager,
        ], true);
    }

    public function view(User $user, Order $order): bool
    {
        if ($user->isRole(UserRole::FactoryManager)) {
            return $order->fulfillment_source === FulfillmentSource::Factory
                && $order->approved_at !== null;
        }

        if ($user->isRole(UserRole::SalesManager)) {
            return (int) $order->sales_manager_id === (int) $user->id;
        }

        return in_array($user->role, [
            UserRole::ShowroomManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ], true);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SalesManager,
            UserRole::ShowroomManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ], true);
    }

    public function update(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::SalesManager)
            && (int) $order->sales_manager_id === (int) $user->id
            && $order->approved_at === null
            && $order->internal_status->isEditableBySales();
    }

    public function delete(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::SalesManager)
            && (int) $order->sales_manager_id === (int) $user->id
            && $order->approved_at === null
            && $order->internal_status->isEditableBySales();
    }

    public function softDeleteOrder(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::SuperAdmin);
    }

    public function restore(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::SuperAdmin);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function requestCorrection(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::ShowroomManager)
            && $order->internal_status === OrderStatus::PendingApproval;
    }

    public function resubmit(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::SalesManager)
            && (int) $order->sales_manager_id === (int) $user->id
            && $order->internal_status === OrderStatus::CorrectionNeeded;
    }

    public function verifyPayment(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::ShowroomManager)
            && $order->internal_status === OrderStatus::PendingApproval
            && bccomp((string) $order->advance_paid, '0.00', 2) > 0;
    }

    public function approve(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::ShowroomManager)
            && $order->internal_status === OrderStatus::PendingApproval;
    }

    public function markUnderstood(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::FactoryManager)
            && $order->fulfillment_source === FulfillmentSource::Factory
            && $order->internal_status === OrderStatus::OrderApproved
            && $order->factory_understood_at === null;
    }

    public function confirmProduction(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::FactoryManager)
            && $order->fulfillment_source === FulfillmentSource::Factory
            && $order->internal_status === OrderStatus::OrderApproved
            && $order->factory_understood_at !== null;
    }

    public function markProductionDone(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::FactoryManager)
            && $order->fulfillment_source === FulfillmentSource::Factory
            && $order->internal_status === OrderStatus::InProduction;
    }

    public function verifyFactoryQc(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::FactoryManager)
            && $order->fulfillment_source === FulfillmentSource::Factory
            && $order->internal_status === OrderStatus::ProductionDone
            && $order->factory_qc_verified_at === null;
    }

    public function acknowledgeFactoryAlert(User $user, Order $order): bool
    {
        return $user->isRole(UserRole::FactoryManager)
            && $order->fulfillment_source === FulfillmentSource::Factory
            && $order->approved_at !== null;
    }

    public function startPolish(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::ProductionDone;
    }

    public function verifyShowroomQc(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::PolishRunning
            && $order->showroom_qc_verified_at === null;
    }

    public function sendCustomerConfirmation(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::PolishRunning;
    }

    public function markReadyToDelivery(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::PolishRunning
            && $order->showroom_qc_verified_at !== null;
    }

    public function collectDue(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status->isApprovedOrLater()
            && ! in_array($order->internal_status, [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::ServicingRequired], true)
            && bccomp((string) $order->due_amount, '0.00', 2) > 0;
    }

    public function markDelivered(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::ReadyToDelivery;
    }

    public function cancel(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::Admin, UserRole::SuperAdmin], true)
            && in_array($order->internal_status, [
                OrderStatus::PendingApproval,
                OrderStatus::CorrectionNeeded,
                OrderStatus::OrderApproved,
                OrderStatus::InProduction,
                OrderStatus::ProductionDone,
                OrderStatus::PolishRunning,
                OrderStatus::ReadyToDelivery,
            ], true);
    }

    public function editApproved(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status->isApprovedOrLater()
            && ! in_array($order->internal_status, [
                OrderStatus::Delivered,
                OrderStatus::Cancelled,
                OrderStatus::ServicingRequired,
            ], true);
    }

    public function raiseServicing(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::Delivered;
    }

    public function completeServicing(User $user, Order $order): bool
    {
        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true)
            && $order->internal_status === OrderStatus::ServicingRequired;
    }
}

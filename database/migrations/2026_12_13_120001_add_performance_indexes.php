<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['deleted_at', 'internal_status'], 'idx_orders_deleted_status');
            $table->index(['deleted_at', 'approved_at', 'internal_status'], 'idx_orders_deleted_approved_status');
            $table->index(['deleted_at', 'delivered_at', 'internal_status'], 'idx_orders_deleted_delivered_status');
            $table->index(['deleted_at', 'fulfillment_source', 'approved_at', 'internal_status'], 'idx_orders_deleted_source_approved');
            $table->index(['deleted_at', 'expected_delivery_date'], 'idx_orders_deleted_expected_date');
            $table->index(['deleted_at', 'created_at'], 'idx_orders_deleted_created_at');
            $table->index(['factory_understood_at'], 'idx_orders_factory_understood_at');
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->index(['paid_at', 'transaction_type', 'payment_method'], 'idx_pay_trx_paid_type_method');
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->index(['recipient_user_id', 'is_read', 'id'], 'idx_notif_user_read_id');
            $table->index(['recipient_role', 'is_read', 'id'], 'idx_notif_role_read_id');
        });

        Schema::table('servicing_tickets', function (Blueprint $table): void {
            $table->index(['created_at'], 'idx_servicing_created_at');
        });

        Schema::table('order_change_requests', function (Blueprint $table): void {
            $table->index(['order_id', 'factory_acknowledged_at'], 'idx_change_req_order_ack');
        });

        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->index(['user_role', 'id'], 'idx_activity_role_id');
            $table->index(['created_at'], 'idx_activity_created_at');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->index(['full_name'], 'idx_customers_full_name');
        });

        Schema::table('raw_materials', function (Blueprint $table): void {
            $table->index(['name'], 'idx_raw_materials_name');
        });
    }

    public function down(): void
    {
        Schema::table('raw_materials', function (Blueprint $table): void {
            $table->dropIndex('idx_raw_materials_name');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropIndex('idx_customers_full_name');
        });

        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->dropIndex('idx_activity_role_id');
            $table->dropIndex('idx_activity_created_at');
        });

        Schema::table('order_change_requests', function (Blueprint $table): void {
            $table->dropIndex('idx_change_req_order_ack');
        });

        Schema::table('servicing_tickets', function (Blueprint $table): void {
            $table->dropIndex('idx_servicing_created_at');
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('idx_notif_user_read_id');
            $table->dropIndex('idx_notif_role_read_id');
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->dropIndex('idx_pay_trx_paid_type_method');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('idx_orders_deleted_status');
            $table->dropIndex('idx_orders_deleted_approved_status');
            $table->dropIndex('idx_orders_deleted_delivered_status');
            $table->dropIndex('idx_orders_deleted_source_approved');
            $table->dropIndex('idx_orders_deleted_expected_date');
            $table->dropIndex('idx_orders_deleted_created_at');
            $table->dropIndex('idx_orders_factory_understood_at');
        });
    }
};

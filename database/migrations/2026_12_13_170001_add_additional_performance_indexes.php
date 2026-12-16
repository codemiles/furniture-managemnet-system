<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('order_attachments', 'idx_order_att_order_type_created')) {
            Schema::table('order_attachments', function (Blueprint $table): void {
                $table->index(['order_id', 'attachment_type', 'created_at', 'id'], 'idx_order_att_order_type_created');
            });
        }

        if (! Schema::hasIndex('orders', 'idx_orders_overdue_composite')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->index(
                    ['deleted_at', 'approved_at', 'delivered_at', 'internal_status', 'expected_delivery_date'],
                    'idx_orders_overdue_composite'
                );
            });
        }

        if (! Schema::hasIndex('orders', 'idx_orders_sales_approved')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->index(['deleted_at', 'sales_manager_id', 'approved_at'], 'idx_orders_sales_approved');
            });
        }

        if (! Schema::hasIndex('orders', 'idx_orders_deleted_token')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->index(['deleted_at', 'tracking_token'], 'idx_orders_deleted_token');
            });
        }

        if (! Schema::hasIndex('products_catalog', 'idx_catalog_active_cat_code')) {
            Schema::table('products_catalog', function (Blueprint $table): void {
                $table->index(['is_active', 'category', 'model_code'], 'idx_catalog_active_cat_code');
            });
        }

        if (! Schema::hasIndex('payment_transactions', 'idx_pay_tx_order_type')) {
            Schema::table('payment_transactions', function (Blueprint $table): void {
                $table->index(['order_id', 'transaction_type'], 'idx_pay_tx_order_type');
            });
        }

        if (! Schema::hasIndex('activity_logs', 'idx_activity_user_id')) {
            Schema::table('activity_logs', function (Blueprint $table): void {
                $table->index(['user_id', 'id'], 'idx_activity_user_id');
            });
        }

        if (! Schema::hasIndex('activity_logs', 'idx_activity_action')) {
            Schema::table('activity_logs', function (Blueprint $table): void {
                $table->index('action_code', 'idx_activity_action');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('activity_logs', 'idx_activity_action')) {
            Schema::table('activity_logs', fn (Blueprint $t) => $t->dropIndex('idx_activity_action'));
        }
        if (Schema::hasIndex('activity_logs', 'idx_activity_user_id')) {
            Schema::table('activity_logs', fn (Blueprint $t) => $t->dropIndex('idx_activity_user_id'));
        }
        if (Schema::hasIndex('payment_transactions', 'idx_pay_tx_order_type')) {
            Schema::table('payment_transactions', fn (Blueprint $t) => $t->dropIndex('idx_pay_tx_order_type'));
        }
        if (Schema::hasIndex('products_catalog', 'idx_catalog_active_cat_code')) {
            Schema::table('products_catalog', fn (Blueprint $t) => $t->dropIndex('idx_catalog_active_cat_code'));
        }
        if (Schema::hasIndex('orders', 'idx_orders_deleted_token')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropIndex('idx_orders_deleted_token'));
        }
        if (Schema::hasIndex('orders', 'idx_orders_sales_approved')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropIndex('idx_orders_sales_approved'));
        }
        if (Schema::hasIndex('orders', 'idx_orders_overdue_composite')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropIndex('idx_orders_overdue_composite'));
        }
        if (Schema::hasIndex('order_attachments', 'idx_order_att_order_type_created')) {
            Schema::table('order_attachments', fn (Blueprint $t) => $t->dropIndex('idx_order_att_order_type_created'));
        }
    }
};

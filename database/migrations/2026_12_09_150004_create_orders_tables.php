<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_no', 32)->unique();
            $table->unsignedInteger('revision_no')->default(0);
            $table->string('tracking_token', 64)->unique();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('sales_manager_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('showroom_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('fulfillment_source', 32);
            $table->decimal('sub_total', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('delivery_charge', 12, 2)->default(0);
            $table->decimal('grand_total', 12, 2);
            $table->decimal('advance_paid', 12, 2)->default(0);
            $table->decimal('total_paid', 12, 2)->default(0);
            $table->decimal('due_amount', 12, 2);
            $table->string('payment_status', 32)->default('unpaid')->index();
            $table->boolean('is_payment_verified')->default(false);
            $table->date('expected_delivery_date')->index();
            $table->string('internal_status', 40)->default('pending_approval')->index();
            $table->string('karigor_name')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('whatsapp_sent_at')->nullable();
            $table->timestamp('approved_at')->nullable()->index();
            $table->timestamp('all_paid_invoice_generated_at')->nullable();
            $table->timestamp('delivered_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products_catalog')->restrictOnDelete();
            $table->string('model_code_snapshot', 64);
            $table->string('model_name_snapshot');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->string('wood_type', 100)->nullable();
            $table->string('polish_color', 100)->nullable();
            $table->text('custom_notes')->nullable();
        });

        Schema::create('order_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->string('attachment_type', 40)->index();
            $table->string('file_url');
            $table->string('caption')->nullable();
            $table->foreignId('uploaded_by_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('order_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->foreignId('changed_by_id')->constrained('users')->restrictOnDelete();
            $table->string('changed_by_role', 32);
            $table->text('remarks')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('order_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->string('sender_role', 32);
            $table->text('message');
            $table->string('action_type', 20);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('order_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('requested_by_id')->constrained('users')->restrictOnDelete();
            $table->string('change_type', 40);
            $table->text('change_reason');
            $table->text('change_summary');
            $table->json('old_payload');
            $table->json('new_payload');
            $table->decimal('price_delta', 12, 2)->default(0);
            $table->date('new_delivery_date')->nullable();
            $table->foreignId('factory_acknowledged_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('factory_acknowledged_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_change_requests');
        Schema::dropIfExists('order_revisions');
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('order_attachments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('collected_by_id')->constrained('users')->restrictOnDelete();
            $table->string('transaction_type', 32)->index();
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 32);
            $table->string('reference_note')->nullable();
            $table->timestamp('paid_at')->useCurrent()->index();
        });

        Schema::create('delivery_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('recorded_by_id')->constrained('users')->restrictOnDelete();
            $table->string('delivery_method', 32);
            $table->string('driver_name')->nullable();
            $table->string('driver_phone', 20)->nullable();
            $table->string('vehicle_no', 64)->nullable();
            $table->string('receiver_name')->nullable();
            $table->string('receiver_phone', 20)->nullable();
            $table->decimal('due_collected_on_delivery', 12, 2)->default(0);
            $table->string('due_payment_method', 32)->default('none');
            $table->text('delivery_notes')->nullable();
            $table->timestamp('delivered_at')->useCurrent();
        });

        Schema::create('servicing_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->text('issue_details');
            $table->decimal('servicing_cost', 12, 2)->default(0);
            $table->string('status', 32)->default('required')->index();
            $table->foreignId('resolved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('showroom_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('showroom_manager_id')->constrained('users')->restrictOnDelete();
            $table->date('expense_date')->index();
            $table->string('expense_head');
            $table->decimal('amount', 12, 2);
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('visitor_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('showroom_manager_id')->constrained('users')->restrictOnDelete();
            $table->string('visitor_name');
            $table->string('phone', 20);
            $table->string('interested_model')->nullable();
            $table->text('notes')->nullable();
            $table->date('follow_up_date')->nullable()->index();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_leads');
        Schema::dropIfExists('showroom_expenses');
        Schema::dropIfExists('servicing_tickets');
        Schema::dropIfExists('delivery_records');
        Schema::dropIfExists('payment_transactions');
    }
};

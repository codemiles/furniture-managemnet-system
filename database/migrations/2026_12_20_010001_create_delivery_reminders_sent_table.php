<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_reminders_sent', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('reminder_type', 20);
            $table->date('expected_delivery_date');
            $table->timestamp('sent_at')->useCurrent();

            $table->unique(
                ['order_id', 'reminder_type', 'expected_delivery_date'],
                'delivery_reminders_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_reminders_sent');
    }
};

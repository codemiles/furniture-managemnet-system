<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('production_started_at')->nullable()->after('approved_at');
            $table->timestamp('production_done_at')->nullable()->after('production_started_at');
            $table->string('cancelled_from_status', 40)->nullable()->after('cancellation_reason');
            $table->timestamp('stop_work_acknowledged_at')->nullable()->after('cancelled_from_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'production_started_at',
                'production_done_at',
                'cancelled_from_status',
                'stop_work_acknowledged_at',
            ]);
        });
    }
};

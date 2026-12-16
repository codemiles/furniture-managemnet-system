<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('factory_qc_verified_at')->nullable()->after('production_done_at');
            $table->foreignId('factory_qc_verified_by_id')
                ->nullable()
                ->after('factory_qc_verified_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('showroom_qc_verified_at')->nullable()->after('factory_qc_verified_by_id');
            $table->foreignId('showroom_qc_verified_by_id')
                ->nullable()
                ->after('showroom_qc_verified_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('customer_confirmation_sent_at')->nullable()->after('showroom_qc_verified_by_id');
            $table->foreignId('customer_confirmation_sent_by_id')
                ->nullable()
                ->after('customer_confirmation_sent_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_confirmation_sent_by_id');
            $table->dropConstrainedForeignId('showroom_qc_verified_by_id');
            $table->dropConstrainedForeignId('factory_qc_verified_by_id');
            $table->dropColumn([
                'factory_qc_verified_at',
                'showroom_qc_verified_at',
                'customer_confirmation_sent_at',
            ]);
        });
    }
};

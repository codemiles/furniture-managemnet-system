<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'is_free_delivery')) {
                $table->boolean('is_free_delivery')->default(false)->after('delivery_charge');
            }
            if (! Schema::hasColumn('orders', 'quick_fill_extra_notes')) {
                $table->text('quick_fill_extra_notes')->nullable()->after('delivery_location');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (Schema::hasColumn('orders', 'quick_fill_extra_notes')) {
                $table->dropColumn('quick_fill_extra_notes');
            }
            if (Schema::hasColumn('orders', 'is_free_delivery')) {
                $table->dropColumn('is_free_delivery');
            }
        });
    }
};

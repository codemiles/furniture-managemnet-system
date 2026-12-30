<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'order_date')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->date('order_date')->nullable()->after('expected_delivery_date')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'order_date')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropIndex(['order_date']);
                $table->dropColumn('order_date');
            });
        }
    }
};

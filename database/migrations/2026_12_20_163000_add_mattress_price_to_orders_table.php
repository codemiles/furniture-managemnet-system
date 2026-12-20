<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'mattress_price')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->decimal('mattress_price', 12, 2)->default(0)->after('discount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'mattress_price')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropColumn('mattress_price');
            });
        }
    }
};

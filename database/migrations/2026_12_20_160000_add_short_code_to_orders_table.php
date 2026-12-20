<?php

use App\Models\Order;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'short_code')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->string('short_code', 16)->nullable()->unique()->after('tracking_token');
            });
        }

        // Backfill existing orders with unique 11-char random base62 short codes
        DB::table('orders')
            ->whereNull('short_code')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('orders')
                        ->where('id', $row->id)
                        ->update(['short_code' => Order::generateUniqueShortCode()]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'short_code')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropUnique(['short_code']);
                $table->dropColumn('short_code');
            });
        }
    }
};

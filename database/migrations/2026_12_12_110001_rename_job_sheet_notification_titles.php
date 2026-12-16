<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('notifications')
            ->where('title', 'like', 'New Job Sheet%')
            ->update(['title' => 'New Production Order']);

        DB::table('notifications')
            ->where('title', 'like', 'Job Sheet Removed:%')
            ->update([
                'title' => DB::raw("REPLACE(title, 'Job Sheet Removed:', 'Order Cancelled:')"),
            ]);
    }

    public function down(): void
    {
        // Non-destructive label update
    }
};

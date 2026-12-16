<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('factory_understood_at')->nullable()->after('approved_at');
            $table->foreignId('factory_understood_by_id')
                ->nullable()
                ->after('factory_understood_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('factory_understood_by_id');
            $table->dropColumn('factory_understood_at');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            if (! Schema::hasColumn('customers', 'edit_count')) {
                $table->unsignedInteger('edit_count')->default(0)->after('created_by_id');
            }
            if (! Schema::hasColumn('customers', 'last_edited_at')) {
                $table->timestamp('last_edited_at')->nullable()->after('edit_count');
            }
            if (! Schema::hasColumn('customers', 'last_edited_by_id')) {
                $table->foreignId('last_edited_by_id')->nullable()->after('last_edited_at')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            if (Schema::hasColumn('customers', 'last_edited_by_id')) {
                $table->dropConstrainedForeignId('last_edited_by_id');
            }
            if (Schema::hasColumn('customers', 'last_edited_at')) {
                $table->dropColumn('last_edited_at');
            }
            if (Schema::hasColumn('customers', 'edit_count')) {
                $table->dropColumn('edit_count');
            }
        });
    }
};

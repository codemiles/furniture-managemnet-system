<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'factory_qc_photo_path')) {
                $table->string('factory_qc_photo_path', 255)->nullable()->after('factory_qc_verified_by_id');
            }
            if (! Schema::hasColumn('orders', 'factory_qc_note')) {
                $table->text('factory_qc_note')->nullable()->after('factory_qc_photo_path');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (Schema::hasColumn('orders', 'factory_qc_note')) {
                $table->dropColumn('factory_qc_note');
            }
            if (Schema::hasColumn('orders', 'factory_qc_photo_path')) {
                $table->dropColumn('factory_qc_photo_path');
            }
        });
    }
};

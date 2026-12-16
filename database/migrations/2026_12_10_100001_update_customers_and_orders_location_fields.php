<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('email')->nullable()->after('alt_phone');
            $table->text('street_address')->nullable()->change();
            $table->string('area_thana', 120)->nullable()->change();
            $table->string('district', 120)->nullable()->change();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->text('delivery_location')->nullable()->after('expected_delivery_date');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('delivery_location');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('email');
        });
    }
};

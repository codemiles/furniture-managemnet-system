<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products_catalog', function (Blueprint $table) {
            $table->id();
            $table->string('model_code', 64)->unique();
            $table->string('model_name');
            $table->string('category', 100)->index();
            $table->decimal('standard_price', 12, 2);
            $table->string('default_wood_type', 100)->nullable();
            $table->string('default_polish_color', 100)->nullable();
            $table->string('thumbnail_url')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('showroom_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products_catalog')->cascadeOnDelete();
            $table->unsignedInteger('available_qty')->default(0);
            $table->unsignedInteger('display_qty')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('raw_materials', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category', 100)->index();
            $table->string('unit', 32);
            $table->decimal('current_stock', 12, 2)->default(0);
            $table->decimal('low_stock_threshold', 12, 2)->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 32)->index();
            $table->unsignedBigInteger('item_id')->index();
            $table->string('movement_type', 32)->index();
            $table->decimal('quantity', 12, 2);
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('performed_by_id')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('khata_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_manager_id')->constrained('users')->restrictOnDelete();
            $table->date('entry_date')->index();
            $table->string('category', 100);
            $table->text('short_note')->nullable();
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->json('photo_urls')->nullable();
            $table->boolean('is_verified_by_admin')->default(false);
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('khata_logs');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('raw_materials');
        Schema::dropIfExists('showroom_stock');
        Schema::dropIfExists('products_catalog');
    }
};

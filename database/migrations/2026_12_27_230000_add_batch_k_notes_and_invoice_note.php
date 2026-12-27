<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_internal_notes')) {
            Schema::create('order_internal_notes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
                $table->string('author_role', 40)->nullable();
                $table->text('body')->nullable();
                $table->string('voice_path', 255)->nullable();
                $table->string('voice_mime', 64)->nullable();
                $table->unsignedSmallInteger('voice_duration_seconds')->nullable();
                $table->timestamp('hidden_at')->nullable()->index();
                $table->foreignId('hidden_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['order_id', 'hidden_at', 'created_at']);
            });
        }

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'invoice_note')) {
                $table->text('invoice_note')->nullable()->after('delivery_location');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (Schema::hasColumn('orders', 'invoice_note')) {
                $table->dropColumn('invoice_note');
            }
        });

        Schema::dropIfExists('order_internal_notes');
    }
};

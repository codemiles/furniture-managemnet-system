<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_internal_note_reactions')) {
            return;
        }

        Schema::create('order_internal_note_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('note_id')->constrained('order_internal_notes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reaction', 16);
            $table->timestamps();

            $table->unique(['note_id', 'user_id']);
            $table->index(['note_id', 'reaction']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_internal_note_reactions');
    }
};

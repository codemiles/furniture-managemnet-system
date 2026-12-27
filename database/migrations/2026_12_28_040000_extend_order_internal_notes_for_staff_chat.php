<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_internal_notes', function (Blueprint $table): void {
            if (! Schema::hasColumn('order_internal_notes', 'parent_note_id')) {
                $table->foreignId('parent_note_id')
                    ->nullable()
                    ->after('order_id')
                    ->constrained('order_internal_notes')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('order_internal_notes', 'recipient_scope')) {
                $table->string('recipient_scope', 20)->default('everyone')->after('author_role');
            }
        });

        if (! Schema::hasTable('order_internal_note_recipients')) {
            Schema::create('order_internal_note_recipients', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('note_id')->constrained('order_internal_notes')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('seen_at')->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->timestamps();

                $table->unique(['note_id', 'user_id']);
                $table->index(['user_id', 'acknowledged_at']);
                $table->index(['user_id', 'seen_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_internal_note_recipients');

        Schema::table('order_internal_notes', function (Blueprint $table): void {
            if (Schema::hasColumn('order_internal_notes', 'parent_note_id')) {
                $table->dropConstrainedForeignId('parent_note_id');
            }
            if (Schema::hasColumn('order_internal_notes', 'recipient_scope')) {
                $table->dropColumn('recipient_scope');
            }
        });
    }
};

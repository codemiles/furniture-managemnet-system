<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->text('internal_note')->nullable()->after('delivery_location');
            $table->string('internal_voice_note_path', 255)->nullable()->after('internal_note');
            $table->string('internal_voice_note_mime', 100)->nullable()->after('internal_voice_note_path');
            $table->unsignedSmallInteger('internal_voice_note_duration_seconds')->nullable()->after('internal_voice_note_mime');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn([
                'internal_note',
                'internal_voice_note_path',
                'internal_voice_note_mime',
                'internal_voice_note_duration_seconds',
            ]);
        });
    }
};

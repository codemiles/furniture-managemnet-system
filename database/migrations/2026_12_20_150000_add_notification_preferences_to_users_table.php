<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'notification_sound_enabled')) {
                $table->boolean('notification_sound_enabled')->default(true)->after('last_login_at');
            }
            if (! Schema::hasColumn('users', 'notification_vibrate_enabled')) {
                $table->boolean('notification_vibrate_enabled')->default(true)->after('notification_sound_enabled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $cols = [];
            if (Schema::hasColumn('users', 'notification_sound_enabled')) {
                $cols[] = 'notification_sound_enabled';
            }
            if (Schema::hasColumn('users', 'notification_vibrate_enabled')) {
                $cols[] = 'notification_vibrate_enabled';
            }
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};

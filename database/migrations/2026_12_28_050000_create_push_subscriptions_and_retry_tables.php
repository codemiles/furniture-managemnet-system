<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('push_subscriptions')) {
            Schema::create('push_subscriptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->text('endpoint');
                $table->char('endpoint_hash', 64)->unique();
                $table->string('public_key', 255);
                $table->string('auth_token', 255);
                $table->string('content_encoding', 32)->default('aes128gcm');
                $table->string('device_name', 120)->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->timestamps();

                $table->index('user_id');
            });
        }

        if (! Schema::hasTable('push_retry_queue')) {
            Schema::create('push_retry_queue', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('subscription_id')->constrained('push_subscriptions')->cascadeOnDelete();
                $table->text('payload_json');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('available_at')->index();
                $table->string('last_error', 500)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('push_retry_queue');
        Schema::dropIfExists('push_subscriptions');
    }
};

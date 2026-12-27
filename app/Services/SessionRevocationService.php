<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SessionRevocationService
{
    public function revokeAllForUser(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();

        if (Schema::hasTable('push_subscriptions')) {
            DB::table('push_subscriptions')->where('user_id', $user->id)->delete();
        }

        $user->forceFill([
            'remember_token' => Str::random(60),
        ])->save();
    }
}

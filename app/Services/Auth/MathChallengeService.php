<?php

namespace App\Services\Auth;

use App\Models\LoginChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MathChallengeService
{
    public function issue(?User $user = null, ?string $ipAddress = null): LoginChallenge
    {
        if ($user !== null) {
            LoginChallenge::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->delete();
        }

        [$question, $answer] = $this->generateArithmetic();
        $ttlSeconds = (int) config('erp.security.math_challenge_ttl_seconds', 120);

        return LoginChallenge::query()->create([
            'id' => Str::random(48),
            'user_id' => $user?->id,
            'question' => $question,
            'answer_hash' => $this->hashAnswer((string) $answer),
            'ip_address' => $ipAddress,
            'expires_at' => now()->addSeconds($ttlSeconds),
        ]);
    }

    /**
     * Verify a single-use, 2-minute expiring math challenge server-side.
     */
    public function verify(string $challengeId, ?User $user, string $submittedAnswer, ?string $ipAddress = null): bool
    {
        return DB::transaction(function () use ($challengeId, $user, $submittedAnswer, $ipAddress): bool {
            $challenge = LoginChallenge::query()
                ->where('id', $challengeId)
                ->lockForUpdate()
                ->first();

            if (! $challenge) {
                return false;
            }

            if ($ipAddress !== null && $challenge->ip_address !== null && $challenge->ip_address !== $ipAddress) {
                return false;
            }

            if ($challenge->user_id !== null && ($user === null || $challenge->user_id !== $user->id)) {
                return false;
            }

            if ($challenge->used_at !== null || $challenge->expires_at->isPast()) {
                return false;
            }

            $challenge->update(['used_at' => now()]);

            $normalized = trim($submittedAnswer);
            if (! preg_match('/^-?\d+$/', $normalized)) {
                return false;
            }

            return hash_equals($challenge->answer_hash, $this->hashAnswer($normalized));
        });
    }

    private function hashAnswer(string $answer): string
    {
        return hash_hmac('sha256', $answer, (string) config('app.key'));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function generateArithmetic(): array
    {
        $operator = random_int(1, 3);

        return match ($operator) {
            1 => (function (): array {
                $a = random_int(2, 15);
                $b = random_int(2, 15);

                return ["{$a} + {$b} = ?", $a + $b];
            })(),
            2 => (function (): array {
                $a = random_int(8, 20);
                $b = random_int(1, $a - 1);

                return ["{$a} - {$b} = ?", $a - $b];
            })(),
            default => (function (): array {
                $a = random_int(2, 9);
                $b = random_int(2, 9);

                return ["{$a} × {$b} = ?", $a * $b];
            })(),
        };
    }
}

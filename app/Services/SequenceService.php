<?php

namespace App\Services;

use App\Models\IdSequence;
use Illuminate\Support\Facades\DB;

class SequenceService
{
    public function nextCustomerCode(): string
    {
        $number = $this->nextValue('customer_code');

        return sprintf('CUST-%04d', $number);
    }

    public function nextInvoiceNumber(): string
    {
        $number = $this->nextValue('invoice_no');

        return sprintf('INV-%04d', $number);
    }

    /**
     * Atomically increment and return the next sequence number using row locking.
     */
    public function nextValue(string $sequenceName): int
    {
        return DB::transaction(function () use ($sequenceName): int {
            $sequence = IdSequence::query()
                ->where('name', $sequenceName)
                ->lockForUpdate()
                ->first();

            if (! $sequence) {
                IdSequence::query()->insertOrIgnore([
                    'name' => $sequenceName,
                    'current_value' => 0,
                    'updated_at' => now(),
                ]);

                $sequence = IdSequence::query()
                    ->where('name', $sequenceName)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $next = $sequence->current_value + 1;
            $sequence->update(['current_value' => $next]);

            return $next;
        });
    }
}

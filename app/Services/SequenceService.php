<?php

namespace App\Services;

use App\Models\IdSequence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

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
     * Increase-only invoice start setter using the same transaction + row lock as nextValue().
     * Setting start=5214 sets current_value=5213 so the next issued invoice is INV-5214.
     *
     * @return array{
     *     applied: bool,
     *     current_counter: int,
     *     highest_used: int,
     *     new_counter: int,
     *     next_invoice: string
     * }
     */
    public function setInvoiceStart(int $nextStart, bool $dryRun = false): array
    {
        if ($nextStart < 1) {
            throw new InvalidArgumentException('Requested invoice start number must be at least 1.');
        }

        return DB::transaction(function () use ($nextStart, $dryRun): array {
            $sequence = IdSequence::query()
                ->where('name', 'invoice_no')
                ->lockForUpdate()
                ->first();

            $currentCounter = (int) ($sequence?->current_value ?? 0);

            // Scan ALL orders (including soft-deleted & cancelled) so no invoice number is ever reused
            $highestUsed = 0;
            foreach (DB::table('orders')->pluck('invoice_no') as $inv) {
                if (preg_match('/(\d+)$/', (string) $inv, $m)) {
                    $highestUsed = max($highestUsed, (int) $m[1]);
                }
            }

            $effectiveFloor = max($currentCounter, $highestUsed);

            if ($nextStart <= $effectiveFloor) {
                throw new InvalidArgumentException(
                    "Refused: requested start ({$nextStart}) must be greater than both the current counter ({$currentCounter}) and the highest used invoice number ({$highestUsed})."
                );
            }

            $newCounter = $nextStart - 1;
            $nextInvoice = sprintf('INV-%04d', $nextStart);

            if (! $dryRun) {
                if (! $sequence) {
                    IdSequence::query()->create([
                        'name' => 'invoice_no',
                        'current_value' => $newCounter,
                    ]);
                } else {
                    $sequence->update(['current_value' => $newCounter]);
                }
            }

            return [
                'applied' => ! $dryRun,
                'current_counter' => $currentCounter,
                'highest_used' => $highestUsed,
                'new_counter' => $newCounter,
                'next_invoice' => $nextInvoice,
            ];
        });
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

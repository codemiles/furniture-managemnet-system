<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use InvalidArgumentException;

class OrderCalculationService
{
    /**
     * Compute exact DECIMAL(12,2) order totals using bcmath.
     *
     * @param  array<int, array{quantity: int|string, unit_price: int|float|string}>  $items
     * @return array{
     *     items: array<int, array{quantity: int, unit_price: string, line_total: string}>,
     *     sub_total: string,
     *     discount: string,
     *     delivery_charge: string,
     *     grand_total: string,
     *     advance_paid: string,
     *     total_paid: string,
     *     due_amount: string,
     *     payment_status: PaymentStatus
     * }
     */
    public function calculate(
        array $items,
        int|float|string $discount = '0',
        int|float|string $deliveryCharge = '0',
        int|float|string $advancePaid = '0',
        int|float|string $extraDuePaid = '0',
        bool $isForfeited = false,
        int|float|string $mattressPrice = '0',
    ): array {
        if (count($items) === 0) {
            throw new InvalidArgumentException('An order must contain at least one item.');
        }

        $subTotal = '0.00';
        $normalizedItems = [];

        foreach ($items as $index => $item) {
            $rawQty = $item['quantity'] ?? 0;
            if (is_bool($rawQty) || ! preg_match('/^\d+$/', trim((string) $rawQty))) {
                throw new InvalidArgumentException('Item quantity must be a whole integer of at least 1.');
            }

            $qty = (int) $rawQty;
            if ($qty < 1) {
                throw new InvalidArgumentException('Item quantity must be at least 1.');
            }

            $unitPrice = $this->toMoney($item['unit_price'] ?? '0', 'Unit price');
            $lineTotal = bcmul($unitPrice, (string) $qty, 2);
            if (bccomp($lineTotal, '9999999999.99', 2) > 0) {
                throw new InvalidArgumentException('Line total exceeds the maximum allowed amount (9,999,999,999.99).');
            }
            $subTotal = bcadd($subTotal, $lineTotal, 2);
            if (bccomp($subTotal, '9999999999.99', 2) > 0) {
                throw new InvalidArgumentException('Sub-total exceeds the maximum allowed amount (9,999,999,999.99).');
            }

            $normalizedItems[$index] = [
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        $discountDec = $this->toMoney($discount, 'Discount');
        $mattressDec = $this->toMoney($mattressPrice, 'Mattress price');
        $deliveryDec = $this->toMoney($deliveryCharge, 'Delivery charge');
        $advanceDec = $this->toMoney($advancePaid, 'Advance paid');
        $extraDueDec = $this->toMoney($extraDuePaid, 'Due paid');

        if (bccomp($discountDec, $subTotal, 2) > 0) {
            throw new InvalidArgumentException('Discount cannot exceed the sub-total.');
        }

        $grandTotal = bcadd(bcadd(bcsub($subTotal, $discountDec, 2), $mattressDec, 2), $deliveryDec, 2);
        if (bccomp($grandTotal, '9999999999.99', 2) > 0) {
            throw new InvalidArgumentException('Grand total exceeds the maximum allowed amount (9,999,999,999.99).');
        }
        $totalPaid = bcadd($advanceDec, $extraDueDec, 2);

        if (bccomp($totalPaid, $grandTotal, 2) > 0) {
            throw new InvalidArgumentException('Total paid cannot exceed the grand total.');
        }

        $dueAmount = bcsub($grandTotal, $totalPaid, 2);
        $paymentStatus = $this->derivePaymentStatus($grandTotal, $totalPaid, $isForfeited);

        return [
            'items' => $normalizedItems,
            'sub_total' => $subTotal,
            'discount' => $discountDec,
            'mattress_price' => $mattressDec,
            'delivery_charge' => $deliveryDec,
            'grand_total' => $grandTotal,
            'advance_paid' => $advanceDec,
            'total_paid' => $totalPaid,
            'due_amount' => $dueAmount,
            'payment_status' => $paymentStatus,
        ];
    }

    public function derivePaymentStatus(string $grandTotal, string $totalPaid, bool $isForfeited = false): PaymentStatus
    {
        if ($isForfeited) {
            return PaymentStatus::Forfeited;
        }

        if (bccomp($totalPaid, '0.00', 2) <= 0) {
            return PaymentStatus::Unpaid;
        }

        if (bccomp($totalPaid, $grandTotal, 2) >= 0) {
            return PaymentStatus::AllPaid;
        }

        return PaymentStatus::PartialPaid;
    }

    public function toMoney(int|float|string $value, string $label = 'Amount'): string
    {
        if (is_float($value)) {
            $raw = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        } else {
            $raw = trim((string) $value);
        }

        if ($raw === '') {
            $raw = '0';
        }

        if (! preg_match('/^-?(?:\d+|\d*\.\d+)$/', $raw)) {
            throw new InvalidArgumentException("{$label} must be a valid number.");
        }

        if (str_starts_with($raw, '-')) {
            $normalizedNegative = bcsub('0', ltrim($raw, '-'), 6);
            if (bccomp($normalizedNegative, '0.000000', 6) < 0) {
                throw new InvalidArgumentException("{$label} cannot be negative.");
            }
            $raw = '0';
        }

        $rounded = bcadd(bcadd($raw, '0.005000', 6), '0.00', 2);

        if (bccomp($rounded, '9999999999.99', 2) > 0) {
            throw new InvalidArgumentException("{$label} exceeds the maximum allowed amount (9,999,999,999.99).");
        }

        return $rounded;
    }
}

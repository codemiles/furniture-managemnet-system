<?php

namespace App\Support;

class ErpMoney
{
    /**
     * Format currency in Bangladeshi grouping: "৳ 1,08,000" (omit .00 unless paisa exists).
     */
    public static function format(float|int|string|null $amount): string
    {
        $numeric = round((float) ($amount ?? 0), 2);
        $negative = $numeric < 0;
        $abs = abs($numeric);

        $whole = (int) floor($abs + 0.000001);
        $paisa = (int) round(($abs - $whole) * 100);
        if ($paisa >= 100) {
            $whole++;
            $paisa = 0;
        }

        $wholeStr = (string) $whole;
        if (strlen($wholeStr) > 3) {
            $lastThree = substr($wholeStr, -3);
            $rest = substr($wholeStr, 0, -3);
            $restGrouped = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $formattedWhole = $restGrouped.','.$lastThree;
        } else {
            $formattedWhole = $wholeStr;
        }

        $decimalPart = $paisa > 0 ? '.'.str_pad((string) $paisa, 2, '0', STR_PAD_LEFT) : '';

        return ($negative ? '-৳ ' : '৳ ').$formattedWhole.$decimalPart;
    }
}

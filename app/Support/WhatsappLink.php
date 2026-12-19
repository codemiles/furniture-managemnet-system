<?php

namespace App\Support;

class WhatsappLink
{
    /**
     * Normalize any Bangladesh phone input (017..., +88017..., 0088017..., 17..., spaces/dashes, Bangla digits)
     * into the international WhatsApp format: 8801XXXXXXXXX (13 digits).
     */
    public static function normalizeBangladeshPhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        // Convert Bangla numerals (০-৯) to ASCII (0-9)
        $ascii = strtr($phone, [
            '০' => '0',
            '১' => '1',
            '২' => '2',
            '৩' => '3',
            '৪' => '4',
            '৫' => '5',
            '৬' => '6',
            '৭' => '7',
            '৮' => '8',
            '৯' => '9',
        ]);

        $digits = preg_replace('/\D+/', '', $ascii) ?? '';
        if ($digits === '') {
            return null;
        }

        // Strip international prefix 00
        if (str_starts_with($digits, '00880')) {
            $digits = substr($digits, 2);
        }

        // Fix accidental double zero after country code (880017... -> 88017...)
        if (str_starts_with($digits, '88001') && strlen($digits) === 14) {
            $digits = '880'.substr($digits, 4);
        }

        // 11-digit local BD mobile (01XXXXXXXXX -> 8801XXXXXXXXX)
        if (str_starts_with($digits, '01') && strlen($digits) === 11) {
            return '88'.$digits;
        }

        // 10-digit local BD mobile missing leading 0 (1XXXXXXXXX -> 8801XXXXXXXXX)
        if (str_starts_with($digits, '1') && strlen($digits) === 10) {
            return '880'.$digits;
        }

        // Already 13-digit BD mobile (8801XXXXXXXXX)
        if (str_starts_with($digits, '8801') && strlen($digits) === 13) {
            return $digits;
        }

        // Fallback for valid non-BD international numbers (10-15 digits)
        if (strlen($digits) >= 10 && strlen($digits) <= 15) {
            return $digits;
        }

        return null;
    }

    /**
     * Build an official wa.me link targeting the normalized phone number.
     */
    public static function buildUrl(?string $phone, ?string $message = null): ?string
    {
        $normalized = self::normalizeBangladeshPhone($phone);
        if ($normalized === null) {
            return null;
        }

        $url = 'https://wa.me/'.$normalized;

        if ($message !== null && $message !== '') {
            $url .= '?text='.rawurlencode($message);
        }

        return $url;
    }
}

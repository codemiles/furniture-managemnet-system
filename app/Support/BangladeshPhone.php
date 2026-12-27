<?php

namespace App\Support;

class BangladeshPhone
{
    private const BANGLA_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

    private const ENGLISH_DIGITS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    /**
     * Strip hidden WhatsApp/Unicode control characters, convert Bangla digits to English,
     * remove spaces/dashes/brackets/dots/+, and normalize +88 / 88 / 0088 country prefixes
     * to the standard 11-digit format (01XXXXXXXXX).
     */
    public static function clean(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        // Remove invisible Unicode format/control characters (LTR/RTL marks, zero-width spaces, NBSP, etc.)
        $text = preg_replace('/[\p{Cf}\p{Cc}\x{00A0}]+/u', '', $raw) ?? $raw;
        $text = str_replace(self::BANGLA_DIGITS, self::ENGLISH_DIGITS, $text);

        $digits = preg_replace('/\D+/', '', $text) ?? '';

        if (str_starts_with($digits, '008801') && strlen($digits) === 15) {
            return substr($digits, 4);
        }

        if (str_starts_with($digits, '00881') && strlen($digits) === 14) {
            return '0'.substr($digits, 4);
        }

        if (str_starts_with($digits, '8801') && strlen($digits) === 13) {
            return substr($digits, 2);
        }

        if (str_starts_with($digits, '88001') && strlen($digits) === 14) {
            return substr($digits, 3);
        }

        if (str_starts_with($digits, '881') && strlen($digits) === 12) {
            return '0'.substr($digits, 2);
        }

        return $digits;
    }

    public static function isValid(?string $raw): bool
    {
        return preg_match('/^01[0-9]{9}$/', self::clean($raw)) === 1;
    }

    /**
     * Extract all valid 11-digit Bangladesh mobile numbers from a pasted string
     * (handles two numbers separated by /, comma, space, "or", newline, etc.).
     *
     * @return array<int, string>
     */
    public static function extractAll(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $text = preg_replace('/[\p{Cf}\p{Cc}\x{00A0}]+/u', ' ', $raw) ?? $raw;
        $text = str_replace(self::BANGLA_DIGITS, self::ENGLISH_DIGITS, $text);

        // First try splitting on common multi-number separators (/, comma, semicolon, newline, "or", "এবং", "|")
        $chunks = preg_split('/[\/,;\r\n|]+|\b(?:or|and)\b|এবং|অথবা/iu', $text) ?: [$text];
        $found = [];

        foreach ($chunks as $chunk) {
            $cleaned = self::clean($chunk);
            if (preg_match('/^01[0-9]{9}$/', $cleaned)) {
                $found[] = $cleaned;

                continue;
            }

            // Fallback: scan for embedded Bangladesh phone patterns inside a single chunk
            if (preg_match_all('/(?:\+?\s*00\s*88|\+?\s*88)?[\s\-\.\(\)]*0?1[3-9][\d\s\-\.\(\)]{8,15}/', $chunk, $matches)) {
                foreach ($matches[0] as $candidate) {
                    $c = self::clean($candidate);
                    if (preg_match('/^01[0-9]{9}$/', $c)) {
                        $found[] = $c;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Dehydrate a form input: return clean 01XXXXXXXXX if valid, otherwise keep trimmed raw text
     * so validation shows a clear error without silently dropping user input.
     */
    public static function dehydrate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        return self::isValid($trimmed) ? self::clean($trimmed) : $trimmed;
    }
}

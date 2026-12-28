<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

class ErpDate
{
    public static function displayTimezone(): string
    {
        return (string) config('erp.display_timezone', 'Asia/Dhaka');
    }

    public static function nowDhaka(): Carbon
    {
        return Carbon::now(self::displayTimezone());
    }

    public static function toDhaka(CarbonInterface|string|null $dt): ?Carbon
    {
        if (! $dt) {
            return null;
        }

        if (is_string($dt)) {
            $trimmed = trim($dt);
            if ($trimmed === '') {
                return null;
            }

            return Carbon::parse($trimmed)->setTimezone(self::displayTimezone());
        }

        return Carbon::instance($dt)->setTimezone(self::displayTimezone());
    }

    public static function formatDhaka(CarbonInterface|string|null $dt, string $format = 'd M Y, h:i A'): string
    {
        $dhaka = self::toDhaka($dt);

        return $dhaka ? $dhaka->format($format) : '—';
    }

    /**
     * Convert a Dhaka calendar date (YYYY-MM-DD) into a UTC [start, end] window.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function dhakaDateRangeToUtc(string $fromDate, ?string $toDate = null): array
    {
        $tz = self::displayTimezone();
        $start = Carbon::parse($fromDate, $tz)->startOfDay()->utc();
        $end = Carbon::parse($toDate ?? $fromDate, $tz)->endOfDay()->utc();

        return [$start, $end];
    }

    /**
     * Calendar days elapsed between a stored DATE column and Dhaka today (or reference date).
     */
    public static function dhakaDaysPast(CarbonInterface $date, ?CarbonInterface $reference = null): int
    {
        $tz = self::displayTimezone();
        $targetDhaka = Carbon::parse($date->toDateString(), $tz)->startOfDay();
        $refDhaka = ($reference ? self::toDhaka($reference) : self::nowDhaka())->startOfDay();

        if ($targetDhaka->gte($refDhaka)) {
            return 0;
        }

        return (int) $targetDhaka->diffInDays($refDhaka);
    }
}

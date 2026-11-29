<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Comparing what a customer typed with what a BVN or NIN record says.
 */
class IdentityMatch
{
    /**
     * Keyed hash of a BVN or NIN, for "is this already used?" checks.
     */
    public static function hash(string $number): string
    {
        return hash_hmac('sha256', preg_replace('/\D/', '', $number), (string) config('app.key'));
    }

    /**
     * Parses the date formats VFD and the app use. Returns Y-m-d or null.
     */
    public static function parseDate(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        foreach (['!Y-m-d', '!d-M-Y', '!d/m/Y', '!d-m-Y', '!j-M-Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value);

                if ($date !== false && $date->format(ltrim($format, '!')) === $value) {
                    return $date->format('Y-m-d');
                }
            } catch (\Throwable) {
                // try the next format
            }
        }

        // Last resort for case differences like "15-FEB-1994".
        try {
            return Carbon::createFromFormat('!d-M-Y', ucwords(strtolower($value), '-'))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 0-100 similarity between the typed first + last name and the record.
     * Accepts the first name matching the record's first OR middle name, and
     * first/last typed the other way round.
     */
    public static function nameScore(string $first, string $last, ?string $recordFirst, ?string $recordMiddle, ?string $recordLast): float
    {
        $first = self::normalise($first);
        $last = self::normalise($last);
        $recordLast = self::normalise($recordLast);
        $givenNames = array_values(array_filter([self::normalise($recordFirst), self::normalise($recordMiddle)]));

        if ($first === '' || $last === '' || $recordLast === '' || empty($givenNames)) {
            return 0.0;
        }

        $bestGiven = fn (string $name) => max(array_map(fn ($g) => self::similarity($name, $g), $givenNames));

        $direct = min($bestGiven($first), self::similarity($last, $recordLast));
        $swapped = min(self::similarity($first, $recordLast), $bestGiven($last));

        return round(max($direct, $swapped), 1);
    }

    private static function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        similar_text($a, $b, $percent);

        return (float) $percent;
    }

    private static function normalise(?string $value): string
    {
        $value = strtolower(Str::ascii((string) $value));
        $value = preg_replace('/[^a-z ]/', '', $value);

        return trim(preg_replace('/\s+/', ' ', $value));
    }
}
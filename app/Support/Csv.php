<?php

namespace App\Support;

/**
 * Makes a value safe for a CSV cell opened in Excel or Google Sheets.
 * Cells starting with = + - @ are prefixed with ' so they are shown as
 * text and never run as formulas (CSV injection).
 */
class Csv
{
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $value = (string) $value;

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    public static function row(array $values): array
    {
        return array_map([self::class, 'cell'], $values);
    }
}
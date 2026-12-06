<?php

namespace App\Support;

/**
 * Database SUM() returns ints, floats or decimal strings depending on the driver.
 * Everything sent to the frontend or API is normalized to a two-decimal string.
 */
class Money
{
    public static function format(int|float|string|null $value): string
    {
        return number_format((float) ($value ?? 0), 2, '.', '');
    }

    /**
     * Round a decimal string to centavos, half away from zero, without going through floats.
     */
    public static function round(string $value, int $scale = 2): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return str_starts_with(ltrim($value), '-')
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }
}

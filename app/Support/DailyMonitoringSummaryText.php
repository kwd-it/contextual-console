<?php

namespace App\Support;

/**
 * Small wording helpers shared by the daily digest report, its sections and templates.
 */
final class DailyMonitoringSummaryText
{
    public static function plural(int $count, string $singular, ?string $plural = null): string
    {
        return sprintf('%d %s', $count, $count === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    /**
     * Join phrases as "a, b and c".
     *
     * @param  list<string>  $parts
     */
    public static function joinList(array $parts): string
    {
        $parts = array_values(array_filter($parts, fn (string $p) => $p !== ''));

        if (count($parts) <= 1) {
            return $parts[0] ?? '';
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' and '.$last;
    }
}

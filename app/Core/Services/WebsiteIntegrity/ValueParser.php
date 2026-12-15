<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * Normalises the values the checks compare: money (to whole pence, with currency when stated) and
 * UK postcodes (to "OUTWARD INWARD"). Formatting differences such as "410000", "410,000.00" and
 * "GBP 410,000" therefore compare equal.
 */
final class ValueParser
{
    private const POSTCODE_PATTERN = '/\b([A-Z]{1,2}[0-9][A-Z0-9]?)\s*([0-9][A-Z]{2})\b/i';

    /**
     * A structured-data or feed price: a number, or a string holding one number with optional
     * currency marks. Returns null for anything else (ranges, words, negative values).
     *
     * @return array{pence: int, currency: string|null}|null
     */
    public static function money(mixed $value): ?array
    {
        if (is_int($value) || is_float($value)) {
            return $value >= 0 && is_finite((float) $value)
                ? ['pence' => (int) round(((float) $value) * 100), 'currency' => null]
                : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim(str_replace(["\u{00A0}", '&pound;'], [' ', "\u{00A3}"], $value));
        if ($text === '') {
            return null;
        }

        $currency = null;
        if (preg_match('/^(?:\x{00A3}|GBP)\s*/iu', $text, $m) === 1) {
            $currency = 'GBP';
            $text = substr($text, strlen($m[0]));
        }
        $text = trim($text);

        if (preg_match('/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/', $text, $m) !== 1) {
            return null;
        }

        $whole = (int) str_replace(',', '', $m[1]);
        $fraction = isset($m[2]) && $m[2] !== '' ? (int) str_pad($m[2], 2, '0') : 0;

        return ['pence' => $whole * 100 + $fraction, 'currency' => $currency];
    }

    /**
     * Distinct amounts written with a pound sign or GBP in visible text, in order of appearance.
     * "From £410,000" gives one amount; "£410k" is read as 410,000.
     *
     * @return list<array{pence: int, currency: string, raw: string}>
     */
    public static function moneyInText(string $text): array
    {
        $text = str_replace(["\u{00A0}", '&pound;'], [' ', "\u{00A3}"], $text);
        $pattern = '/(?:\x{00A3}|\bGBP)\s?(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?(\s?(?:k|m|million)\b)?/iu';

        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        $amounts = [];
        foreach ($matches as $m) {
            $whole = (int) str_replace(',', '', $m[1]);
            $fraction = isset($m[2]) && $m[2] !== '' ? (int) str_pad($m[2], 2, '0') : 0;
            $pence = $whole * 100 + $fraction;

            $suffix = strtolower(trim($m[3] ?? ''));
            if ($suffix === 'k') {
                $pence *= 1000;
            } elseif ($suffix === 'm' || $suffix === 'million') {
                $pence *= 1000000;
            }

            $amounts[] = ['pence' => $pence, 'currency' => 'GBP', 'raw' => trim($m[0])];
        }

        return $amounts;
    }

    public static function formatMoney(?int $pence, ?string $currency = 'GBP'): ?string
    {
        if ($pence === null) {
            return null;
        }

        $amount = $pence % 100 === 0
            ? number_format(intdiv($pence, 100))
            : number_format($pence / 100, 2);

        return ($currency ?? 'GBP').' '.$amount;
    }

    public static function postcode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $compact = strtoupper(preg_replace('/\s+/', '', $value) ?? '');
        if (preg_match('/^([A-Z]{1,2}[0-9][A-Z0-9]?)([0-9][A-Z]{2})$/', $compact, $m) !== 1) {
            return null;
        }

        return $m[1].' '.$m[2];
    }

    /**
     * Distinct full postcodes found in text, in order of appearance.
     *
     * @return list<string>
     */
    public static function postcodesInText(string $text): array
    {
        if (preg_match_all(self::POSTCODE_PATTERN, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        $found = [];
        foreach ($matches as $m) {
            $postcode = self::postcode($m[1].$m[2]);
            if ($postcode !== null && ! in_array($postcode, $found, true)) {
                $found[] = $postcode;
            }
        }

        return $found;
    }
}

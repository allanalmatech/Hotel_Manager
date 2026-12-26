<?php
declare(strict_types=1);

namespace Hms;

/** Exact money: integers in the currency's minor unit, never floats. */
final class Money
{
    public const MAX_PRICE = 10000000000;
    private const NO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public static function decimals(string $currency): int
    {
        return in_array($currency, self::NO_DECIMALS, true) ? 0 : (in_array($currency, self::THREE_DECIMALS, true) ? 3 : 2);
    }

    public static function input(string $key, string $currency, int $max = 1000000000000): int
    {
        $value = str_replace([',', ' '], '', input($key, 24));
        $decimals = self::decimals($currency);
        if (!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,3}))?$/D', $value, $match) || strlen($match[2] ?? '') > $decimals) {
            throw new Rejected('Enter a valid amount in ' . $currency . '.');
        }
        $minor = (int)($match[1] . str_pad($match[2] ?? '', $decimals, '0'));
        if ($minor > $max) {
            throw new Rejected('That amount is too large.');
        }
        return $minor;
    }

    public static function plain(int $minor, string $currency): string
    {
        $decimals = self::decimals($currency);
        $digits = str_pad((string)abs($minor), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = $decimals ? substr($digits, 0, -$decimals) : $digits;
        return ($minor < 0 ? '-' : '') . $whole . ($decimals ? '.' . substr($digits, -$decimals) : '');
    }

    public static function format(int $minor, string $currency): string
    {
        return $currency . ' ' . preg_replace('/\B(?=(\d{3})+(?!\d))(?<!\.\d)(?<!\.\d\d)/', ',', self::plain($minor, $currency));
    }
}

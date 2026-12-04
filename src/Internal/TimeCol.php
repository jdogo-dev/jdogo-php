<?php

declare(strict_types=1);

namespace JDogo\Internal;

/**
 * Time columns (spec 2.2, '+t' and '+t3'): canonical UTC timestamps stored as differences in seconds or
 * milliseconds. Integer calendar arithmetic (proleptic Gregorian, UTC), identical in every SDK, so a
 * timestamp always comes back as the exact same string.
 *
 * @internal
 */
final class TimeCol
{
    public const SECONDS = 0; // '+t':  YYYY-MM-DDTHH:MM:SSZ
    public const MILLIS = 3;  // '+t3': YYYY-MM-DDTHH:MM:SS.sssZ

    private const DAYS_IN_MONTH = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

    private static function floorDiv(int $a, int $b): int
    {
        return intdiv($a, $b) - (($a % $b !== 0 && (($a < 0) !== ($b < 0))) ? 1 : 0);
    }

    public static function daysFromCivil(int $y, int $m, int $d): int
    {
        if ($m <= 2) {
            $y--;
        }
        $era = self::floorDiv($y, 400);
        $yoe = $y - $era * 400;
        $mp = $m > 2 ? $m - 3 : $m + 9;
        $doy = intdiv(153 * $mp + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return $era * 146097 + $doe - 719468;
    }

    /** @return array{int, int, int} */
    public static function civilFromDays(int $z): array
    {
        $z += 719468;
        $era = self::floorDiv($z, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $d = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $m = $mp < 10 ? $mp + 3 : $mp - 9;
        $y = $yoe + $era * 400;
        if ($m <= 2) {
            $y++;
        }
        return [$y, $m, $d];
    }

    /**
     * A canonical UTC timestamp: [unit, seconds] for 'YYYY-MM-DDTHH:MM:SSZ', [unit, milliseconds] for
     * 'YYYY-MM-DDTHH:MM:SS.sssZ'; null for anything else, including dates that do not exist, leap
     * seconds and the year 0000.
     *
     * @return array{int, int}|null
     */
    public static function parse(string $s): ?array
    {
        $len = strlen($s);
        if ($len === 20) {
            $unit = self::SECONDS;
            $re = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})Z\z/';
        } elseif ($len === 24) {
            $unit = self::MILLIS;
            $re = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})\.([0-9]{3})Z\z/';
        } else {
            return null;
        }
        if (preg_match($re, $s, $m) !== 1) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        $h = (int) $m[4];
        $mi = (int) $m[5];
        $sec = (int) $m[6];
        if ($y < 1 || $mo < 1 || $mo > 12 || $h > 23 || $mi > 59 || $sec > 59) {
            return null;
        }
        $dim = self::DAYS_IN_MONTH[$mo - 1];
        if ($mo === 2 && $y % 4 === 0 && ($y % 100 !== 0 || $y % 400 === 0)) {
            $dim = 29;
        }
        if ($d < 1 || $d > $dim) {
            return null;
        }
        $seconds = self::daysFromCivil($y, $mo, $d) * 86400 + $h * 3600 + $mi * 60 + $sec;
        return $unit === self::SECONDS ? [$unit, $seconds] : [$unit, $seconds * 1000 + (int) ($m[7] ?? 0)];
    }

    /** A '+t' (unit 0) or '+t3' (unit 3) value as its canonical string; null outside the years 0001 to 9999. */
    public static function format(int $unit, int $value): ?string
    {
        static $min = null, $max = null;
        $min ??= self::daysFromCivil(1, 1, 1) * 86400;
        $max ??= self::daysFromCivil(9999, 12, 31) * 86400 + 86399;
        $seconds = $value;
        $millis = 0;
        if ($unit === self::MILLIS) {
            $seconds = self::floorDiv($value, 1000);
            $millis = $value - $seconds * 1000;
        }
        if ($seconds < $min || $seconds > $max) {
            return null;
        }
        $days = self::floorDiv($seconds, 86400);
        $rem = $seconds - $days * 86400;
        [$y, $m, $d] = self::civilFromDays($days);
        $out = sprintf('%04d-%02d-%02dT%02d:%02d:%02d', $y, $m, $d, intdiv($rem, 3600), intdiv($rem, 60) % 60, $rem % 60);
        return $unit === self::MILLIS ? $out . sprintf('.%03dZ', $millis) : $out . 'Z';
    }

    /**
     * [unit, values] when every value is a canonical timestamp of the same precision, else null.
     *
     * @param list<mixed> $vals
     * @return array{int, list<int>}|null
     */
    public static function column(array $vals): ?array
    {
        $unit = 0;
        $values = [];
        foreach ($vals as $i => $v) {
            if (!is_string($v)) {
                return null;
            }
            $t = self::parse($v);
            if ($t === null || ($i > 0 && $t[0] !== $unit)) {
                return null;
            }
            $unit = $t[0];
            $values[] = $t[1];
        }
        return $vals === [] ? null : [$unit, $values];
    }
}

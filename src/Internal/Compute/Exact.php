<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;
use JDogo\Internal\Number;

/**
 * Exact decimal arithmetic on digit strings, in pure PHP (no bcmath or gmp needed).
 *
 * A decimal is [negative, coefficient digits, scale]: the value is ±coefficient × 10^-scale. A float counts as the
 * decimal it prints as (its shortest round-trip digits), so 0.1 is exactly 0.1 and 1e308 is exactly 10^308.
 *
 * @internal
 * @phpstan-type Dec array{bool, string, int}
 */
final class Exact
{
    private const CHUNK = 18;

    /**
     * A finite number as the decimal it is written as.
     *
     * @return Dec
     */
    public static function of(int|float|BigInt $x): array
    {
        if ($x instanceof BigInt) {
            $d = $x->digits;
            return $d[0] === '-' ? [true, substr($d, 1), 0] : [false, $d, 0];
        }
        if (is_int($x)) {
            $d = (string) $x;
            return $d[0] === '-' ? [true, substr($d, 1), 0] : [false, $d, 0];
        }
        if ($x == 0) {
            return [false, '0', 0];
        }
        [$ds, $n] = Number::shortestDigits($x);
        return [$x < 0, $ds, strlen($ds) - $n];
    }

    /** @return Dec */
    public static function zero(): array
    {
        return [false, '0', 0];
    }

    /**
     * @param Dec $a
     * @param Dec $b
     * @return Dec
     */
    public static function add(array $a, array $b): array
    {
        if ($a[1] === '0') {
            return $b;
        }
        if ($b[1] === '0') {
            return $a;
        }
        $s = max($a[2], $b[2]);
        $ca = $a[1] . str_repeat('0', $s - $a[2]);
        $cb = $b[1] . str_repeat('0', $s - $b[2]);
        if ($a[0] === $b[0]) {
            return [$a[0], self::addAbs($ca, $cb), $s];
        }
        $c = self::cmpAbs($ca, $cb);
        if ($c === 0) {
            return [false, '0', 0];
        }
        return $c > 0 ? [$a[0], self::subAbs($ca, $cb), $s] : [$b[0], self::subAbs($cb, $ca), $s];
    }

    /**
     * Trailing zeros moved into the scale; zero as [false, '0', 0].
     *
     * @param Dec $a
     * @return Dec
     */
    public static function norm(array $a): array
    {
        $c = ltrim($a[1], '0');
        if ($c === '') {
            return [false, '0', 0];
        }
        $t = rtrim($c, '0');
        return [$a[0], $t, $a[2] - (strlen($c) - strlen($t))];
    }

    /**
     * Plain digits without exponent or trailing zeros: 2E+2 is "200", 0.30 is "0.3".
     *
     * @param Dec $a
     */
    public static function plain(array $a): string
    {
        [$neg, $c, $s] = self::norm($a);
        if ($c === '0') {
            return '0';
        }
        if ($s <= 0) {
            $t = $c . str_repeat('0', -$s);
        } else {
            if (strlen($c) <= $s) {
                $c = str_repeat('0', $s - strlen($c) + 1) . $c;
            }
            $t = substr($c, 0, strlen($c) - $s) . '.' . substr($c, -$s);
        }
        return ($neg ? '-' : '') . $t;
    }

    /** @param Dec $a */
    public static function isWhole(array $a): bool
    {
        return self::norm($a)[2] <= 0;
    }

    /**
     * The nearest float (infinite past the double range).
     *
     * @param Dec $a
     */
    public static function toFloat(array $a): float
    {
        [$neg, $c, $s] = self::norm($a);
        if ($c === '0') {
            return 0.0;
        }
        return (float) (($neg ? '-' : '') . $c . 'e' . (-$s));
    }

    /**
     * @param Dec $a
     * @param Dec $b
     */
    public static function equal(array $a, array $b): bool
    {
        return self::norm($a) === self::norm($b);
    }

    /**
     * Signed comparison: -1, 0 or 1.
     *
     * @param Dec $a
     * @param Dec $b
     */
    public static function cmp(array $a, array $b): int
    {
        $a = self::norm($a);
        $b = self::norm($b);
        $za = $a[1] === '0';
        $zb = $b[1] === '0';
        if ($za || $zb) {
            if ($za && $zb) {
                return 0;
            }
            return $za ? ($b[0] ? 1 : -1) : ($a[0] ? -1 : 1);
        }
        if ($a[0] !== $b[0]) {
            return $a[0] ? -1 : 1;
        }
        $s = max($a[2], $b[2]);
        $c = self::cmpAbs($a[1] . str_repeat('0', $s - $a[2]), $b[1] . str_repeat('0', $s - $b[2]));
        return $a[0] ? -$c : $c;
    }

    /**
     * $a / $n rounded once to the nearest float ($n > 0, at most about 10^12).
     *
     * @param Dec $a
     */
    public static function divToFloat(array $a, int $n): float
    {
        [$neg, $c, $s] = self::norm($a);
        if ($c === '0') {
            return 0.0;
        }
        $pad = max(0, 40 + strlen((string) $n) - strlen($c));
        $c .= str_repeat('0', $pad);
        $q = '';
        $r = 0;
        $len = strlen($c);
        for ($i = 0; $i < $len; $i++) {
            $r = $r * 10 + (ord($c[$i]) - 48);
            $d = intdiv($r, $n);
            $r -= $d * $n;
            if ($q !== '' || $d !== 0) {
                $q .= chr(48 + $d);
            }
        }
        if ($q === '') {
            $q = '0';
        }
        if ($r !== 0) {
            $q .= '1'; // a sticky digit: an inexact quotient never reads as a tie
            $pad++;
        }
        return self::toFloat([$neg, $q, $s + $pad]);
    }

    /** $a + $b, or null when the sum does not fit a PHP int. */
    public static function addInt(int $a, int $b): ?int
    {
        if ($b > 0 ? $a > PHP_INT_MAX - $b : $a < PHP_INT_MIN - $b) {
            return null;
        }
        return $a + $b;
    }

    /**
     * Whether canonical whole digits (optional '-') fit a PHP int.
     */
    public static function fitsInt(string $digits): bool
    {
        return BigInt::fitsInt($digits);
    }

    private static function cmpAbs(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }
        return strcmp($a, $b) <=> 0;
    }

    private static function addAbs(string $a, string $b): string
    {
        $n = max(strlen($a), strlen($b));
        $n += (self::CHUNK - $n % self::CHUNK) % self::CHUNK;
        $a = str_pad($a, $n, '0', STR_PAD_LEFT);
        $b = str_pad($b, $n, '0', STR_PAD_LEFT);
        $out = '';
        $carry = 0;
        $base = 10 ** self::CHUNK;
        for ($i = $n - self::CHUNK; $i >= 0; $i -= self::CHUNK) {
            $t = (int) substr($a, $i, self::CHUNK) + (int) substr($b, $i, self::CHUNK) + $carry;
            $carry = $t >= $base ? 1 : 0;
            $out = str_pad((string) ($t - $carry * $base), self::CHUNK, '0', STR_PAD_LEFT) . $out;
        }
        $out = ltrim(($carry ? '1' : '') . $out, '0');
        return $out === '' ? '0' : $out;
    }

    /** $a - $b for $a >= $b. */
    private static function subAbs(string $a, string $b): string
    {
        $n = max(strlen($a), strlen($b));
        $n += (self::CHUNK - $n % self::CHUNK) % self::CHUNK;
        $a = str_pad($a, $n, '0', STR_PAD_LEFT);
        $b = str_pad($b, $n, '0', STR_PAD_LEFT);
        $out = '';
        $borrow = 0;
        $base = 10 ** self::CHUNK;
        for ($i = $n - self::CHUNK; $i >= 0; $i -= self::CHUNK) {
            $t = (int) substr($a, $i, self::CHUNK) - (int) substr($b, $i, self::CHUNK) - $borrow;
            $borrow = $t < 0 ? 1 : 0;
            $out = str_pad((string) ($t + $borrow * $base), self::CHUNK, '0', STR_PAD_LEFT) . $out;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    /**
     * The exact total of finite numbers, adding small coefficients as PHP ints and spilling into digit strings
     * only when an int would overflow.
     *
     * @param list<int|float|BigInt> $values
     * @return Dec
     */
    public static function sum(array $values): array
    {
        $total = self::zero();
        /** @var array<int, int> $acc running int totals per scale */
        $acc = [];
        foreach ($values as $v) {
            $d = self::of($v);
            if (strlen($d[1]) <= 17) {
                $iv = $d[0] ? -(int) $d[1] : (int) $d[1];
                $s = $d[2];
                $cur = $acc[$s] ?? 0;
                $next = self::addInt($cur, $iv);
                if ($next !== null) {
                    $acc[$s] = $next;
                } else {
                    $total = self::fixScale($total, $cur, $s); // spill before the int overflows
                    $acc[$s] = $iv;
                }
            } else {
                $total = self::add($total, $d);
            }
        }
        foreach ($acc as $s => $cur) {
            $total = self::fixScale($total, $cur, $s);
        }
        return $total;
    }

    /**
     * $total + $int × 10^-$scale.
     *
     * @param Dec $total
     * @return Dec
     */
    private static function fixScale(array $total, int $int, int $scale): array
    {
        $d = self::of($int);
        return self::add($total, [$d[0], $d[1], $scale]);
    }
}

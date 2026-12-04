<?php

declare(strict_types=1);

namespace JDogo\Internal;

/**
 * Number spellings shared by the encoders.
 *
 * @internal
 */
final class Number
{
    public static function signbit(float $x): bool
    {
        return $x < 0 || ($x == 0 && fdiv(1, $x) < 0);
    }

    /**
     * The shortest decimal digits that read back as |$x|, and the exponent n with |x| = 0.d1d2... × 10^n.
     * $x must be finite and not zero.
     *
     * @return array{string, int}
     */
    public static function shortestDigits(float $x): array
    {
        $a = abs($x);
        if (ini_get('serialize_precision') === '-1') {
            $s = var_export($a, true); // the shortest round-trip repr: '0.1', '1.0E+21', '5.0E-324'
        } else {
            for ($p = 0; $p < 17; $p++) { // correctly rounded to p+1 digits: the first that reads back is the shortest
                $s = sprintf('%.' . $p . 'e', $a);
                if ((float) $s === $a) {
                    break;
                }
            }
        }
        $e = 0;
        $at = strpos($s, 'E');
        if ($at === false) {
            $at = strpos($s, 'e');
        }
        if ($at !== false) {
            $e = (int) substr($s, $at + 1);
            $s = substr($s, 0, $at);
        }
        $dot = strpos($s, '.');
        if ($dot === false) {
            $dot = strlen($s);
        } else {
            $s = substr($s, 0, $dot) . substr($s, $dot + 1);
        }
        $n = $dot + $e;
        $trimmed = ltrim($s, '0');
        $n -= strlen($s) - strlen($trimmed);
        $digits = rtrim($trimmed, '0');
        return [$digits === '' ? '0' : $digits, $n];
    }

    /**
     * A finite float as ECMAScript's Number.prototype.toString spells it: a plain decimal when
     * 1e-7 <= |x| < 1e21, otherwise d.ddde+N / d.ddde-N (spec 2.3 rule 1.3).
     */
    public static function esNumber(float $x): string
    {
        if ($x == 0) {
            return '0';
        }
        [$ds, $n] = self::shortestDigits($x);
        $k = strlen($ds);
        $sign = $x < 0 ? '-' : '';
        if ($k <= $n && $n <= 21) {
            return $sign . $ds . str_repeat('0', $n - $k);
        }
        if (0 < $n && $n <= 21) {
            return $sign . substr($ds, 0, $n) . '.' . substr($ds, $n);
        }
        if (-6 < $n && $n <= 0) {
            return $sign . '0.' . str_repeat('0', -$n) . $ds;
        }
        $e = $n - 1;
        $out = $sign . $ds[0];
        if ($k > 1) {
            $out .= '.' . substr($ds, 1);
        }
        return $out . ($e >= 0 ? 'e+' . $e : 'e-' . (-$e));
    }

    /**
     * A float as Java's Double.toString spells it: a plain decimal with at least one fraction digit when
     * 1e-3 <= |x| < 1e7, otherwise d.dddE<exp>. The readable encoder writes floats this way.
     */
    public static function javaDouble(float $x): string
    {
        if (is_nan($x) || is_infinite($x)) {
            return 'null';
        }
        if ($x == 0) {
            return self::signbit($x) ? '-0.0' : '0.0';
        }
        [$ds, $n] = self::shortestDigits($x);
        $sign = $x < 0 ? '-' : '';
        $a = abs($x);
        if ($a >= 1e-3 && $a < 1e7) {
            if ($n <= 0) {
                return $sign . '0.' . str_repeat('0', -$n) . $ds;
            }
            if ($n >= strlen($ds)) {
                return $sign . $ds . str_repeat('0', $n - strlen($ds)) . '.0';
            }
            return $sign . substr($ds, 0, $n) . '.' . substr($ds, $n);
        }
        $frac = substr($ds, 1);
        return $sign . $ds[0] . '.' . ($frac === '' ? '0' : $frac) . 'E' . ($n - 1);
    }

    /** A float with no fraction and magnitude below 10^15, which writers spell as an integer (spec 2.3 rule 1.1). */
    public static function wholeUnder1e15(float $x): bool
    {
        return abs($x) < 1e15 && $x == floor($x);
    }

    /** '0.5' as '.5' and '-0.5' as '-.5' (spec 2.1 rule 5.6). */
    public static function dropLeadingZero(string $s): string
    {
        if (str_starts_with($s, '0.')) {
            return substr($s, 1);
        }
        if (str_starts_with($s, '-0.')) {
            return '-' . substr($s, 2);
        }
        return $s;
    }

    /**
     * A float in a compact document: NaN and infinities as null (spec 2.1 rule 5.4), whole numbers below
     * 10^15 as integers with -0 as 0, anything else in ECMAScript spelling without the leading zero.
     */
    public static function compactFloat(float $x): string
    {
        if (is_nan($x) || is_infinite($x)) {
            return 'null';
        }
        if (self::wholeUnder1e15($x)) {
            return (string) (int) $x;
        }
        return self::dropLeadingZero(self::esNumber($x));
    }

    /**
     * Reads a number token that passed Text::looksNumeric: an int, a BigInt beyond 64 bits, or a float.
     * Returns null when the float is too large for 64 bits (the callers raise their own error).
     */
    public static function parse(string $tok): int|float|\JDogo\BigInt|null
    {
        if (Text::isIntegerToken($tok)) {
            return self::integer($tok);
        }
        $f = (float) $tok;
        return is_infinite($f) ? null : $f;
    }

    /** '-?[0-9]+' (already checked) as an int, or a BigInt when it does not fit. */
    public static function integer(string $tok): int|\JDogo\BigInt
    {
        $n = strlen($tok);
        if ($n < 19 && ($n < 2 || $tok[0] !== '0') && ($n < 3 || $tok[0] !== '-' || $tok[1] !== '0')) {
            return (int) $tok;
        }
        return \JDogo\BigInt::of($tok);
    }
}

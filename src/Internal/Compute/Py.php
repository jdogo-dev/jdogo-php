<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;
use JDogo\Internal\Number;

/**
 * Spellings shared with the Python reference, so schema cards and messages match byte for byte.
 *
 * @internal
 */
final class Py
{
    public static function typeName(mixed $v): string
    {
        return match (true) {
            $v === null => 'NoneType',
            is_bool($v) => 'bool',
            is_int($v), $v instanceof BigInt => 'int',
            is_float($v) => 'float',
            is_string($v) => 'str',
            Rows::isList($v) => 'list',
            Rows::isRec($v) => 'dict',
            is_object($v) => (new \ReflectionClass($v))->getShortName(),
            default => get_debug_type($v),
        };
    }

    /** A float as Python's repr writes it: 0.1, 2.0, 1e+16, 1e-05, inf. */
    public static function floatRepr(float $f): string
    {
        if (is_nan($f)) {
            return 'nan';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'inf' : '-inf';
        }
        if ($f == 0) {
            return Number::signbit($f) ? '-0.0' : '0.0';
        }
        [$ds, $n] = Number::shortestDigits($f);
        $sign = $f < 0 ? '-' : '';
        $e = $n - 1;
        $k = strlen($ds);
        if ($e >= -4 && $e < 16) {
            if ($n <= 0) {
                return $sign . '0.' . str_repeat('0', -$n) . $ds;
            }
            if ($n >= $k) {
                return $sign . $ds . str_repeat('0', $n - $k) . '.0';
            }
            return $sign . substr($ds, 0, $n) . '.' . substr($ds, $n);
        }
        $m = $ds[0] . ($k > 1 ? '.' . substr($ds, 1) : '');
        return $sign . $m . 'e' . ($e < 0 ? '-' : '+') . str_pad((string) abs($e), 2, '0', STR_PAD_LEFT);
    }

    /** The exact integer a whole finite float holds (its binary value). */
    public static function floatInt(float $f): string
    {
        $s = sprintf('%.0f', $f);
        return $s === '-0' ? '0' : $s;
    }

    /** Python's str(): None, True, 1.5, text as is. */
    public static function str(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        return self::repr($v);
    }

    /** Python's repr(). */
    public static function repr(mixed $v): string
    {
        if ($v === null) {
            return 'None';
        }
        if (is_bool($v)) {
            return $v ? 'True' : 'False';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if ($v instanceof BigInt) {
            return $v->digits;
        }
        if (is_float($v)) {
            return self::floatRepr($v);
        }
        if (is_string($v)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $v) . "'";
        }
        if (Rows::isList($v)) {
            return '[' . implode(', ', array_map([self::class, 'repr'], $v)) . ']';
        }
        if (Rows::isRec($v) || is_array($v)) {
            $parts = [];
            foreach (Rows::items($v) as $k => $x) {
                $parts[] = self::repr((string) $k) . ': ' . self::repr($x);
            }
            return '{' . implode(', ', $parts) . '}';
        }
        return get_debug_type($v);
    }

    /** A string as Python's json.dumps writes it (ASCII only, \uXXXX escapes). */
    public static function json(string $s): string
    {
        $out = '"';
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            $chars = str_split($s);
        }
        foreach ($chars as $c) {
            switch ($c) {
                case '"':
                    $out .= '\\"';
                    continue 2;
                case '\\':
                    $out .= '\\\\';
                    continue 2;
                case "\n":
                    $out .= '\\n';
                    continue 2;
                case "\r":
                    $out .= '\\r';
                    continue 2;
                case "\t":
                    $out .= '\\t';
                    continue 2;
                case "\x08":
                    $out .= '\\b';
                    continue 2;
                case "\x0c":
                    $out .= '\\f';
                    continue 2;
            }
            $o = self::codePoint($c);
            if ($o >= 0x20 && $o < 0x7f) {
                $out .= $c;
            } elseif ($o < 0x10000) {
                $out .= sprintf('\\u%04x', $o);
            } else {
                $o -= 0x10000;
                $out .= sprintf('\\u%04x\\u%04x', 0xd800 | ($o >> 10), 0xdc00 | ($o & 0x3ff));
            }
        }
        return $out . '"';
    }

    /**
     * json.dumps of a list of strings: ["a", "b"].
     *
     * @param list<string> $items
     */
    public static function jsonList(array $items): string
    {
        return '[' . implode(', ', array_map([self::class, 'json'], $items)) . ']';
    }

    /** One UTF-8 character's code point. */
    public static function codePoint(string $c): int
    {
        $b = ord($c[0]);
        $n = strlen($c);
        if ($n === 1) {
            return $b;
        }
        $cp = $b & (0xff >> ($n + 1));
        for ($i = 1; $i < $n; $i++) {
            $cp = ($cp << 6) | (ord($c[$i]) & 0x3f);
        }
        return $cp;
    }
}

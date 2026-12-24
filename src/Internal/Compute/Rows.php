<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;
use JDogo\JsonObject;

/**
 * Reading records and lists, whatever PHP shape they come in: a JsonObject (what JDogo::decode and
 * JDogo::fromJson return), a stdClass (json_decode without $associative), or an array with string keys.
 * A PHP list is a list; an empty array is a list too (use JsonObject to keep `{}` apart from `[]`).
 *
 * @internal
 */
final class Rows
{
    public static function isRec(mixed $v): bool
    {
        return $v instanceof JsonObject || $v instanceof \stdClass || (is_array($v) && $v !== [] && !array_is_list($v));
    }

    /** @phpstan-assert-if-true list<mixed> $v */
    public static function isList(mixed $v): bool
    {
        return is_array($v) && array_is_list($v);
    }

    public static function isNum(mixed $v): bool
    {
        return is_int($v) || is_float($v) || $v instanceof BigInt;
    }

    public static function has(mixed $r, string $k): bool
    {
        if (is_array($r)) {
            return array_key_exists($k, $r);
        }
        if ($r instanceof JsonObject) {
            return $r->has($k);
        }
        if ($r instanceof \stdClass) {
            return property_exists($r, $k);
        }
        return false;
    }

    /** The field's value, or null when it is absent. */
    public static function get(mixed $r, string $k): mixed
    {
        if (is_array($r)) {
            return $r[$k] ?? null;
        }
        if ($r instanceof JsonObject) {
            return $r->get($k);
        }
        if ($r instanceof \stdClass) {
            return $r->{$k} ?? null;
        }
        return null;
    }

    /**
     * A record's fields in order (keys as PHP stores them: "1" may come back as int 1).
     *
     * @return array<array-key, mixed>
     */
    public static function items(mixed $r): array
    {
        if (is_array($r)) {
            return $r;
        }
        if ($r instanceof JsonObject) {
            return $r->toArray();
        }
        if ($r instanceof \stdClass) {
            return get_object_vars($r);
        }
        return [];
    }

    /** A one-field record: {$k: $v}. */
    public static function one(string $k, mixed $v): JsonObject
    {
        $o = new JsonObject();
        $o->set($k, $v);
        return $o;
    }

    /** A number as a float (BigInt by its digits). */
    public static function toFloat(int|float|BigInt $v): float
    {
        return $v instanceof BigInt ? (float) $v->digits : (float) $v;
    }

    /**
     * Numeric order: -1, 0 or 1 (exact when a BigInt is involved).
     */
    public static function numCmp(int|float|BigInt $a, int|float|BigInt $b): int
    {
        if ($a instanceof BigInt || $b instanceof BigInt
            || (is_int($a) !== is_int($b) && (abs(self::toFloat($a)) > 9007199254740992 || abs(self::toFloat($b)) > 9007199254740992))) {
            // past 2^53 an int and a float compare exactly (by the float's binary value), not through a float
            if ((is_float($a) && !is_finite($a)) || (is_float($b) && !is_finite($b))) {
                return self::toFloat($a) <=> self::toFloat($b);
            }
            return Exact::cmp(self::exactValue($a), self::exactValue($b));
        }
        return $a <=> $b;
    }

    /**
     * A finite number's exact value: a whole float by its binary value (1e23 is 99999999999999991611392).
     *
     * @return array{bool, string, int}
     */
    private static function exactValue(int|float|BigInt $v): array
    {
        if (is_float($v) && floor($v) == $v && $v != 0) {
            $d = Py::floatInt($v);
            return $d[0] === '-' ? [true, substr($d, 1), 0] : [false, $d, 0];
        }
        return Exact::of($v);
    }
}

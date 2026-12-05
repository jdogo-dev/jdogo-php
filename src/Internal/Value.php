<?php

declare(strict_types=1);

namespace JDogo\Internal;

use JDogo\BigInt;
use JDogo\JsonObject;
use JDogo\LimitError;
use JDogo\SyntaxError;

/**
 * The value model, the JSON bridge and equality.
 *
 *   null, bool, string (UTF-8), int, BigInt (beyond 64 bits), float, list (a PHP list), JsonObject
 *
 * The encoders also accept associative arrays and stdClass (objects, keys in their order), any other
 * object by its public properties, JsonSerializable through jsonSerialize(), and GMP numbers.
 *
 * @internal
 */
final class Value
{
    public const MAX_JSON_DEPTH = 1000;

    /** Converts an encoder input to the value model. */
    public static function normalize(mixed $v, int $depth, int $limit): mixed
    {
        $changed = false;
        return self::norm($v, $depth, $limit, $changed);
    }

    /**
     * $changed is set when the result differs from $v; values already in the model come back as they are,
     * without a copy.
     */
    private static function norm(mixed $v, int $depth, int $limit, bool &$changed): mixed
    {
        if ($v === null || is_bool($v) || is_int($v) || is_float($v) || $v instanceof BigInt) {
            return $v;
        }
        if (is_string($v)) {
            if (preg_match('//u', $v) === 1) {
                return $v;
            }
            $changed = true;
            return Text::valid($v);
        }
        if (is_array($v) || $v instanceof JsonObject || $v instanceof \stdClass) {
            if ($depth >= $limit) { // the encoders never write text that a reader would reject
                throw new LimitError(sprintf('Maximum recursion depth exceeded: %d > %d', $depth + 1, $limit));
            }
            $list = is_array($v) && array_is_list($v);
            $entries = $v instanceof JsonObject ? $v->toArray() : (is_array($v) ? $v : get_object_vars($v));
            $mine = !$list && !$v instanceof JsonObject; // associative arrays and stdClass become JsonObject
            $out = $entries;
            foreach ($entries as $k => $e) {
                if (is_string($k) && preg_match('//u', $k) !== 1) {
                    $mine = true;
                    $out = self::rebuild($entries, $depth, $limit);
                    break;
                }
                $c = false;
                $n = self::norm($e, $depth + 1, $limit, $c);
                if ($c) {
                    $out[$k] = $n;
                    $mine = true;
                }
            }
            if (!$mine) {
                return $v;
            }
            $changed = true;
            return $list ? $out : new JsonObject($out);
        }
        // Every branch below returns a new value, so a list or object holding $v must take the result: without
        // $changed, an object, enum or JsonSerializable inside an array reached the encoder as it was (3.0.0).
        if ($v instanceof \GMP) {
            $changed = true;
            return BigInt::of(gmp_strval($v));
        }
        if ($v instanceof \JsonSerializable) {
            $changed = true;
            return self::normalize($v->jsonSerialize(), $depth, $limit);
        }
        if ($v instanceof \UnitEnum) {
            if ($v instanceof \BackedEnum) {
                $changed = true;
                return self::normalize($v->value, $depth, $limit);
            }
            throw new \InvalidArgumentException('JDogo cannot encode a non-backed enum: ' . $v::class);
        }
        if ($v instanceof \DateTimeInterface) { // ISO 8601 with milliseconds, as most JSON APIs write dates
            $changed = true;
            return $v->format('Y-m-d\\TH:i:s.vP');
        }
        if (is_object($v)) { // public properties, in declaration order, as json_encode writes them
            if ($depth >= $limit) {
                throw new LimitError(sprintf('Maximum recursion depth exceeded: %d > %d', $depth + 1, $limit));
            }
            $changed = true;
            $out = new JsonObject();
            foreach (get_object_vars($v) as $k => $e) {
                if (self::isPublic($v, (string) $k)) {
                    $out->set(Text::valid((string) $k), self::normalize($e, $depth + 1, $limit));
                }
            }
            return $out;
        }
        throw new \InvalidArgumentException('JDogo cannot encode a value of type ' . get_debug_type($v));
    }

    /**
     * @param array<array-key, mixed> $entries
     * @return array<array-key, mixed>
     */
    private static function rebuild(array $entries, int $depth, int $limit): array
    {
        $out = [];
        foreach ($entries as $k => $e) {
            $out[is_string($k) ? Text::valid($k) : $k] = self::normalize($e, $depth + 1, $limit);
        }
        return $out;
    }

    private static function isPublic(object $o, string $k): bool
    {
        return array_key_exists($k, (array) $o); // private and protected names are mangled in the cast
    }

    // ------------------------------------------------------------------ JSON bridge

    /**
     * Reads JSON text into the value model: object keys in order, objects as JsonObject (also '{}'),
     * integers of any size exact, '88.0' a float. Throws SyntaxError on anything that is not one JSON value.
     */
    public static function fromJson(string $text): mixed
    {
        $p = new JsonReader($text);
        return $p->document();
    }

    /** Compact JSON, keys in order, big integers as bare digits, NaN and infinities as null. */
    public static function toJson(mixed $v): string
    {
        return self::writeJson(self::normalize($v, 0, self::MAX_JSON_DEPTH));
    }

    private static function writeJson(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return is_nan($v) || is_infinite($v) ? 'null' : Number::esNumber($v);
        }
        if (is_string($v)) {
            return self::jsonString($v);
        }
        if ($v instanceof BigInt) {
            return $v->digits;
        }
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $e) {
                $parts[] = self::writeJson($e);
            }
            return '[' . implode(',', $parts) . ']';
        }
        /** @var JsonObject $v */
        $parts = [];
        foreach ($v->toArray() as $k => $e) {
            $parts[] = self::jsonString((string) $k) . ':' . self::writeJson($e);
        }
        return '{' . implode(',', $parts) . '}';
    }

    public static function jsonString(string $s): string
    {
        return (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    // ------------------------------------------------------------------ equality

    /**
     * Whether $a and $b are the same JSON value: numbers by value (5 and 5.0 are equal, spec 2.1 rule
     * 5.2), objects by their keys in order and their values.
     */
    public static function equal(mixed $a, mixed $b): bool
    {
        try {
            return self::equalValues(self::normalize($a, 0, self::MAX_JSON_DEPTH), self::normalize($b, 0, self::MAX_JSON_DEPTH));
        } catch (\Throwable) {
            return false;
        }
    }

    private static function equalValues(mixed $a, mixed $b): bool
    {
        if (is_array($a)) {
            if (!is_array($b) || count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $x) {
                if (!self::equalValues($x, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof JsonObject) {
            if (!$b instanceof JsonObject || count($a) !== count($b)) {
                return false;
            }
            $bk = $b->keys();
            $i = 0;
            foreach ($a as $k => $x) {
                if ($bk[$i++] !== $k || !self::equalValues($x, $b->get($k))) {
                    return false;
                }
            }
            return true;
        }
        if (self::isNumber($a)) {
            return self::isNumber($b) && self::compareNumbers($a, $b) === 0;
        }
        return $a === $b;
    }

    public static function isNumber(mixed $v): bool
    {
        return is_int($v) || is_float($v) || $v instanceof BigInt;
    }

    /**
     * Orders two numbers exactly: -1, 0 or 1; 2 when one is NaN.
     */
    public static function compareNumbers(int|float|BigInt $a, int|float|BigInt $b): int
    {
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return 2;
        }
        if (is_int($a) && is_int($b)) {
            return $a <=> $b;
        }
        if (is_float($a) && is_float($b)) {
            return $a <=> $b;
        }
        if (is_float($a)) {
            return -self::compareIntFloat($b, $a);
        }
        if (is_float($b)) {
            return self::compareIntFloat($a, $b);
        }
        return self::compareDigits(self::digits($a), self::digits($b));
    }

    private static function compareIntFloat(int|BigInt $n, float $f): int
    {
        if (is_infinite($f)) {
            return $f > 0 ? -1 : 1;
        }
        $fl = floor($f);
        $c = self::compareDigits(self::digits($n), sprintf('%.0f', $fl)); // a whole float's digits are exact
        if ($fl == $f || $c !== 0) {
            return $c === 0 ? 0 : ($fl == $f ? $c : ($c > 0 ? 1 : -1));
        }
        return -1; // n == floor(f) < f
    }

    private static function digits(int|BigInt $n): string
    {
        return is_int($n) ? (string) $n : $n->digits;
    }

    /** Compares two canonical integer strings. */
    private static function compareDigits(string $a, string $b): int
    {
        if ($a === '-0') {
            $a = '0';
        }
        if ($b === '-0') {
            $b = '0';
        }
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        if ($na !== $nb) {
            return $na ? -1 : 1;
        }
        $c = strlen($a) <=> strlen($b);
        if ($c === 0) {
            $c = strcmp($a, $b) <=> 0;
        }
        return $na ? -$c : $c;
    }
}

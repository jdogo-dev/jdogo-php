<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;

/**
 * The schema card: a short description of a table's columns that a model reads instead of the rows. Byte for
 * byte the same in every SDK.
 *
 * @internal
 */
final class SchemaCard
{
    private const ISO_TS = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    public static function generate(mixed $data): string
    {
        $rows = Rows::isList($data) ? Evaluator::rows($data) : null;
        if ($rows === null || $rows === []) {
            return "Table: 0 rows\nColumns:";
        }
        $lines = ['Table: ' . count($rows) . ' rows', 'Columns:'];

        $cols = [];
        foreach (array_slice($rows, 0, 50) as $r) {
            foreach (self::explore($r, '') as $p) {
                $cols[$p] = true;
            }
        }

        foreach (array_keys($cols) as $col) {
            $col = (string) $col;
            $missing = 0;
            if (str_ends_with($col, '[]')) {
                $baseParts = explode('.', substr($col, 0, -2));
                $lens = [];
                $nulls = 0;
                foreach ($rows as $r) {
                    $v = self::single($r, $baseParts);
                    if (Rows::isList($v)) {
                        $lens[] = count($v);
                    } else {
                        $nulls++;
                    }
                }
                $type = 'list of ' . ($lens ? min($lens) : 0) . '..' . ($lens ? max($lens) : 0);
                if ($nulls > 0) {
                    $type .= ", nulls: $nulls";
                }
                $lines[] = "- $col ($type)";
                continue;
            }

            $parts = explode('.', $col);
            $vals = [];
            foreach ($rows as $r) {
                array_push($vals, ...self::values($r, $parts));
            }

            $nulls = 0;
            $at = strpos($col, '[]');
            if ($at !== false) {
                $listParts = explode('.', substr($col, 0, $at));
                $subParts = $at + 3 < strlen($col) ? explode('.', substr($col, $at + 3)) : [];
                foreach ($rows as $r) {
                    $objs = [$r];
                    foreach ($listParts as $p) {
                        $next = [];
                        foreach ($objs as $o) {
                            if (Rows::isRec($o) && Rows::has($o, $p)) {
                                $next[] = Rows::get($o, $p);
                            }
                        }
                        $objs = $next;
                    }
                    foreach ($objs as $o) {
                        if (Rows::isList($o)) {
                            foreach ($o as $item) {
                                $iv = self::values($item, $subParts);
                                if ($iv === [] || in_array(null, $iv, true)) {
                                    $nulls++;
                                }
                            }
                        }
                    }
                }
            } else {
                foreach ($rows as $r) {
                    if (!in_array(true, Evaluator::fieldPresent($r, $parts), true)) {
                        $missing++; // the field is not there at all
                        continue;
                    }
                    $rv = self::values($r, $parts);
                    if ($rv === [] || in_array(null, $rv, true)) {
                        $nulls++;
                    }
                }
            }

            $nonNull = array_values(array_filter($vals, fn ($v) => $v !== null));
            if ($nonNull === []) {
                $type = 'null';
                $desc = 'null [all null]';
            } elseif (count(array_filter($nonNull, 'is_bool')) === count($nonNull)) {
                $type = 'boolean';
                $seen = [];
                foreach ($nonNull as $v) {
                    $seen[$v ? 1 : 0] = true;
                }
                ksort($seen);
                $desc = '[' . implode(', ', array_map(fn ($b) => $b ? 'true' : 'false', array_keys($seen))) . ']';
            } elseif (count(array_filter($nonNull, [Rows::class, 'isNum'])) === count($nonNull)) {
                /** @var list<int|float|BigInt> $nonNull */
                $type = 'number';
                $min = $nonNull[0];
                $max = $nonNull[0];
                foreach ($nonNull as $v) {
                    if (Rows::numCmp($v, $min) < 0) {
                        $min = $v;
                    }
                    if (Rows::numCmp($v, $max) > 0) {
                        $max = $v;
                    }
                }
                $examples = [];
                foreach ($nonNull as $v) {
                    $examples[self::fmt($v)] = true;
                    if (count($examples) === 3) {
                        break;
                    }
                }
                $desc = self::fmt($min) . '..' . self::fmt($max) . ' [e.g. ' . implode(', ', array_map('strval', array_keys($examples))) . ']';
            } else {
                $type = 'string';
                $distinct = [];
                foreach ($nonNull as $v) {
                    $distinct[Py::str($v)] = true;
                }
                $distinct = array_map('strval', array_keys($distinct));
                if (count($distinct) <= 30) {
                    $sorted = $distinct;
                    usort($sorted, 'strcmp');
                    $desc = Py::jsonList($sorted);
                } elseif (count(array_filter($distinct, fn ($s) => preg_match(self::ISO_TS, $s) === 1)) === count($distinct)) {
                    $sorted = $distinct;
                    usort($sorted, 'strcmp');
                    $desc = count($distinct) . ' timestamps, ' . $sorted[0] . '..' . $sorted[count($sorted) - 1];
                } else {
                    $desc = count($distinct) . ' values [e.g. ' . implode(', ', array_map([Py::class, 'json'], array_slice($distinct, 0, 3))) . ']';
                }
            }

            if ($nulls > 0) {
                $type .= ", nulls: $nulls";
            }
            if ($missing > 0) {
                $type .= ", missing: $missing";
            }
            $lines[] = "- $col ($type): $desc";
        }
        return implode("\n", $lines);
    }

    /** @return list<string> */
    private static function explore(mixed $obj, string $prefix): array
    {
        $paths = [];
        if (!Rows::isRec($obj)) {
            return $paths;
        }
        foreach (Rows::items($obj) as $k => $v) {
            $p = $prefix !== '' ? "$prefix.$k" : (string) $k;
            if (Rows::isRec($v)) {
                array_push($paths, ...self::explore($v, $p));
            } elseif (Rows::isList($v)) {
                $paths[] = "{$p}[]";
                if ($v !== [] && Rows::isRec($v[0])) {
                    array_push($paths, ...self::explore($v[0], "{$p}[]"));
                }
            } else {
                $paths[] = $p;
            }
        }
        return $paths;
    }

    /** @param list<string> $parts */
    private static function single(mixed $r, array $parts): mixed
    {
        if ($r === null || $parts === []) {
            return $r;
        }
        $cur = $parts[0];
        if (str_ends_with($cur, '[]')) {
            $cur = substr($cur, 0, -2);
        }
        return Rows::isRec($r) ? self::single(Rows::get($r, $cur), array_slice($parts, 1)) : null;
    }

    /**
     * @param list<string> $parts
     * @return list<mixed>
     */
    private static function values(mixed $r, array $parts): array
    {
        if ($r === null || $parts === []) {
            return [];
        }
        $cur = $parts[0];
        $rest = array_slice($parts, 1);
        if (str_ends_with($cur, '[]')) {
            if (Rows::isRec($r)) {
                $v = Rows::get($r, substr($cur, 0, -2));
                if (Rows::isList($v)) {
                    $res = [];
                    foreach ($v as $item) {
                        if ($rest !== []) {
                            array_push($res, ...self::values($item, $rest));
                        } else {
                            $res[] = $item;
                        }
                    }
                    return $res;
                }
            }
            return [];
        }
        if (Rows::isRec($r)) {
            $val = Rows::get($r, $cur);
            if ($rest === []) {
                return $val !== null ? [$val] : [];
            }
            return self::values($val, $rest);
        }
        return [];
    }

    /** A number as Python's schema card writes it: whole numbers without a fraction. */
    private static function fmt(int|float|BigInt $n): string
    {
        if (is_float($n)) {
            if (is_finite($n) && floor($n) == $n) {
                return Py::floatInt($n);
            }
            return Py::floatRepr($n);
        }
        return $n instanceof BigInt ? $n->digits : (string) $n;
    }
}

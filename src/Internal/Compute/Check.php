<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;

/**
 * The independent check: a second, deliberately simple evaluator that shares only the parser with the
 * evaluator. Conditions and aggregates are recomputed with plain loops over plain top-level fields. Anything it
 * cannot recompute exactly (nested paths, list fields, group-by, values of mixed types) is "not checked",
 * never "passed".
 *
 * @internal
 */
final class Check
{
    public static function verify(string $expr, mixed $data, mixed $value): string
    {
        try {
            $rows = Evaluator::rows($data);
            if ($rows === null) {
                return 'not checked: data is not a list of records';
            }
            $q = Parser::parse($expr);
            Evaluator::resolve($q, $rows);
            $expected = self::recompute($q, $rows);
        } catch (NotCheckable $e) {
            return 'not checked: ' . $e->getMessage();
        } catch (\Throwable $e) { // the check must never break the caller
            return 'not checked: ' . (new \ReflectionClass($e))->getShortName();
        }
        if (is_bool($value) || ($value !== null && !Rows::isNum($value) && !is_string($value))) {
            return 'not checked: non-numeric result';
        }
        return self::close($value, $expected)
            ? 'passed'
            : 'mismatch: compute=' . Py::repr($value) . ', recount=' . Py::repr($expected);
    }

    /** @param list<string> $path */
    private static function flat(mixed $row, array $path): mixed
    {
        if (count($path) !== 1 || !Rows::isRec($row)) {
            throw new NotCheckable('nested path');
        }
        $v = Rows::get($row, $path[0]);
        if (is_array($v) || is_object($v) && !$v instanceof BigInt) {
            throw new NotCheckable('list or object field');
        }
        return $v;
    }

    private static function sameKind(mixed $a, mixed $b): bool
    {
        return (Rows::isNum($a) && Rows::isNum($b)) || get_debug_type($a) === get_debug_type($b);
    }

    private static function eq(mixed $a, mixed $b): bool
    {
        if (Rows::isNum($a) && Rows::isNum($b)) {
            /** @var int|float|BigInt $a */
            /** @var int|float|BigInt $b */
            return Rows::numCmp($a, $b) === 0;
        }
        return $a === $b;
    }

    private static function holds(Node $c, mixed $row): bool
    {
        switch ($c->kind) {
            case 'and':
                return self::holds($c->l(), $row) && self::holds($c->r(), $row);
            case 'or':
                return self::holds($c->l(), $row) || self::holds($c->r(), $row);
            case 'not':
                return !self::holds($c->l(), $row);
            case 'is_null':
                return self::flat($row, $c->p()) === null;
            case 'is_not_null':
                return self::flat($row, $c->p()) !== null;
            case 'is_missing':
            case 'is_present':
                if (count($c->p()) !== 1 || !Rows::isRec($row)) {
                    throw new NotCheckable('nested path');
                }
                return Rows::has($row, $c->p()[0]) === ($c->kind === 'is_present');
            case 'in':
                $v = self::flat($row, $c->p());
                if ($v === null) {
                    return false;
                }
                foreach ($c->values as $t) {
                    if ($t !== null && !self::sameKind($v, $t)) {
                        throw new NotCheckable('mixed types');
                    }
                    if (self::eq($v, $t)) {
                        return true;
                    }
                }
                return false;
            case 'compare':
                $v = self::flat($row, $c->p());
                $t = $c->value;
                if ($v === null || $t === null) {
                    $both = $v === null && $t === null;
                    return $c->op === '=' ? $both : ($c->op === '!=' ? !$both : false);
                }
                if (!self::sameKind($v, $t) || (is_bool($v) && $c->op !== '=' && $c->op !== '!=')) {
                    throw new NotCheckable('mixed types');
                }
                if (is_bool($v)) {
                    $o = $v === $t ? 0 : 1;
                } elseif (is_string($v) && is_string($t)) {
                    $o = strcmp($v, $t);
                } else {
                    /** @var int|float|BigInt $v */
                    /** @var int|float|BigInt $t */
                    $o = Rows::numCmp($v, $t);
                }
                return match ($c->op) {
                    '=' => $o === 0,
                    '!=' => $o !== 0,
                    '<' => $o < 0,
                    '<=' => $o <= 0,
                    '>' => $o > 0,
                    '>=' => $o >= 0,
                    default => throw new NotCheckable("operator $c->op"),
                };
        }
        throw new NotCheckable($c->kind);
    }

    /** @param list<mixed> $data */
    private static function recompute(Node $q, array $data): mixed
    {
        $agg = $q->a();
        if ($agg->kind === 'ratio' || $agg->kind === 'percent') {
            $num = self::recompute($agg->l(), $data);
            $den = $agg->den !== null ? self::recompute($agg->den, $data) : count($data);
            if (!Rows::isNum($num) || !Rows::isNum($den) || $den == 0) {
                throw new NotCheckable('ratio part is not a number');
            }
            /** @var int|float|BigInt $num */
            /** @var int|float|BigInt $den */
            return Rows::toFloat($num) / Rows::toFloat($den) * ($agg->kind === 'percent' ? 100 : 1);
        }
        if ($agg->kind !== 'agg') {
            throw new NotCheckable('group-by');
        }
        $rows = [];
        foreach ($data as $r) {
            if ($q->cond === null || self::holds($q->cond, $r)) {
                $rows[] = $r;
            }
        }
        if ($agg->name === 'count') {
            return count($rows);
        }
        $values = [];
        foreach ($rows as $r) {
            $v = self::flat($r, $agg->p());
            if ($v !== null) {
                $values[] = $v;
            }
        }
        if ($agg->name === 'count_distinct') {
            $hasBool = false;
            $hasNum = false;
            $keys = [];
            foreach ($values as $v) {
                $hasBool = $hasBool || is_bool($v);
                $hasNum = $hasNum || Rows::isNum($v);
                $keys[is_int($v) || is_float($v) || $v instanceof BigInt ? 'n:' . Py::floatRepr(Rows::toFloat($v)) : get_debug_type($v) . ':' . var_export($v, true)] = true;
            }
            if ($hasBool && $hasNum) {
                throw new NotCheckable('mixed types');
            }
            return count($keys);
        }
        if (in_array($agg->name, ['min', 'max'], true) && $values !== [] && count(array_filter($values, 'is_string')) === count($values)) {
            /** @var list<string> $values */
            usort($values, 'strcmp');
            return $agg->name === 'min' ? $values[0] : $values[count($values) - 1];
        }
        $nums = [];
        foreach ($values as $v) {
            if (!Rows::isNum($v)) {
                throw new NotCheckable('non-numeric values');
            }
            if (is_float($v) && !is_finite($v)) {
                throw new NotCheckable('value out of range');
            }
            /** @var int|float|BigInt $v */
            $nums[] = $v;
        }
        if ($agg->name === 'sum') {
            // whole numbers are recounted exactly (a float whole number as the integer it prints as), so a total
            // past 2^53 cannot agree with a rounded one
            $whole = true;
            foreach ($nums as $v) {
                if (is_float($v) && floor($v) != $v) {
                    $whole = false;
                    break;
                }
            }
            if ($whole) {
                $acc = [false, '0', 0];
                foreach ($nums as $v) {
                    $acc = Exact::add($acc, is_float($v) ? Exact::norm(Exact::of($v)) : Exact::of($v));
                }
                $total = Exact::plain($acc);
                return Exact::fitsInt($total) ? (int) $total : $total;
            }
            return self::decimalTotalAsWritten($nums) ?? self::fsum(array_map([Rows::class, 'toFloat'], $nums));
        }
        if ($nums === []) {
            return null;
        }
        $n = count($nums);
        if ($agg->name === 'avg') {
            $exact = self::decimalTotalAsWritten($nums);
            $total = $exact === null ? NAN : (float) $exact;
            if (is_finite($total)) {
                return $total / $n;
            }
            return self::fsum(array_map(fn ($v) => Rows::toFloat($v) / $n, $nums)); // divide first: no overflow
        }
        if ($agg->name === 'min' || $agg->name === 'max') {
            $best = $nums[0];
            foreach ($nums as $v) {
                $c = Rows::numCmp($v, $best);
                if (($agg->name === 'min' && $c < 0) || ($agg->name === 'max' && $c > 0)) {
                    $best = $v;
                }
            }
            return $best;
        }
        if ($agg->name === 'median') {
            usort($nums, [Rows::class, 'numCmp']);
            $m = intdiv($n, 2);
            return $n % 2 === 1 ? $nums[$m] : (Rows::toFloat($nums[$m - 1]) + Rows::toFloat($nums[$m])) / 2;
        }
        throw new NotCheckable($agg->name);
    }

    /**
     * The decimal total of numbers as written, as plain digits (1e14 + 0.001 - 1e14 is "0.001"); null when a value
     * is too small to scale (more than 40 decimal places).
     *
     * @param list<int|float|BigInt> $nums
     */
    private static function decimalTotalAsWritten(array $nums): ?string
    {
        $acc = [false, '0', 0];
        foreach ($nums as $v) {
            $text = is_float($v) ? Py::floatRepr($v) : (string) $v;
            if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?\z/', $text, $m) !== 1) {
                return null;
            }
            $frac = $m[3] ?? '';
            $digits = $m[2] . $frac;
            $scale = strlen($frac) - (int) ($m[4] ?? '0');
            if ($scale > 40) {
                return null;
            }
            if ($scale < 0) {
                $digits .= str_repeat('0', -$scale);
                $scale = 0;
            }
            $acc = Exact::add($acc, [$m[1] === '-', ltrim($digits, '0') ?: '0', $scale]);
        }
        return Exact::plain($acc);
    }

    /**
     * A compensated float sum (Neumaier), close to a correctly rounded one.
     *
     * @param list<float> $xs
     */
    private static function fsum(array $xs): float
    {
        $s = 0.0;
        $c = 0.0;
        foreach ($xs as $x) {
            $t = $s + $x;
            if (abs($s) >= abs($x)) {
                $c += ($s - $t) + $x;
            } else {
                $c += ($x - $t) + $s;
            }
            $s = $t;
        }
        return $s + $c;
    }

    private static function close(mixed $a, mixed $b): bool
    {
        if ($a instanceof BigInt) {
            $a = $a->digits;
        }
        if ($b instanceof BigInt) {
            $b = $b->digits;
        }
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }
        if (is_string($a) || is_string($b)) {
            // an exact total given as digits against a number: whole numbers must match exactly, decimals within
            // tolerance
            [$text, $num] = is_string($a) ? [$a, $b] : [$b, $a];
            if (preg_match('/^-?\d+\z/', $text) === 1) {
                if (is_int($num)) {
                    return BigInt::canonical($text) === (string) $num;
                }
                return is_float($num) && is_finite($num) && floor($num) == $num && BigInt::canonical($text) === Py::floatInt($num);
            }
            if (preg_match('/^-?\d+(\.\d+)?\z/', $text) !== 1 || !(is_int($num) || is_float($num))) {
                return false;
            }
            [$a, $b] = [(float) $text, $num];
        }
        if (is_int($a) && is_int($b)) {
            return $a === $b; // whole numbers: exact, so a rounded total is a mismatch
        }
        if (!(is_int($a) || is_float($a)) || !(is_int($b) || is_float($b))) {
            return false;
        }
        $big = 9007199254740992;
        if (is_int($a) !== is_int($b) && (abs($a) > $big || abs($b) > $big)) {
            [$x, $y] = is_int($a) ? [$a, $b] : [$b, $a];
            return is_finite($y) && floor($y) == $y && (string) $x === Py::floatInt($y);
        }
        $fa = (float) $a;
        $fb = (float) $b;
        return abs($fa - $fb) <= 1e-9 * max(1.0, abs($fa), abs($fb));
    }
}

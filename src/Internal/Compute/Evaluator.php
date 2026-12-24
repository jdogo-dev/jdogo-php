<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;
use JDogo\ComputeResult;
use JDogo\JsonObject;

/**
 * Evaluates a parsed expression over rows. Ported from the Python reference (jdogo/_compute.py).
 *
 * @internal
 */
final class Evaluator
{
    public const MAX_ROWS = 1_000_000;
    public const ROW_REFS_CAP = 1000;

    /**
     * Rows as a list; a single record becomes one row, and an empty array row an empty record.
     *
     * @return list<mixed>|null null when the data is not records
     */
    public static function rows(mixed $data): ?array
    {
        if (Rows::isRec($data)) {
            return [$data];
        }
        if (!Rows::isList($data)) {
            return null;
        }
        foreach ($data as $i => $r) {
            if ($r === []) {
                $data[$i] = new JsonObject();
            }
        }
        return $data;
    }

    // ----------------------------------------------------------------------------------------------------------
    // Path completion and validation
    // ----------------------------------------------------------------------------------------------------------

    /**
     * A leaf name that is not a top-level column but sits under exactly one nested object or list
     * (city for customer.city) gets its parent prepended.
     *
     * @param list<string>|null $path
     * @param list<mixed> $rows
     * @return list<string>|null
     */
    private static function resolvePath(?array $path, array $rows): ?array
    {
        if ($path === null || $path === [] || $rows === []) {
            return $path;
        }
        $head = $path[0];
        $sample = [];
        foreach (array_slice($rows, 0, 200) as $r) {
            if (Rows::isRec($r)) {
                $sample[] = $r;
            }
        }
        if (in_array(strtolower($head), ['length', 'size'], true)) {
            return $path;
        }
        foreach ($sample as $r) {
            if (Rows::has($r, $head)) {
                return $path;
            }
        }
        $parents = [];
        foreach ($sample as $r) {
            foreach (Rows::items($r) as $k => $v) {
                if (Rows::isRec($v) && Rows::has($v, $head)) {
                    $parents[(string) $k] = true;
                } elseif (Rows::isList($v)) {
                    foreach ($v as $item) {
                        if (Rows::isRec($item) && Rows::has($item, $head)) {
                            $parents[(string) $k] = true;
                            break;
                        }
                    }
                }
            }
        }
        if (count($parents) === 1) {
            array_unshift($path, (string) array_key_first($parents));
        }
        return $path;
    }

    /** @param list<mixed> $rows */
    public static function resolve(Node $n, array $rows): void
    {
        switch ($n->kind) {
            case 'query':
                self::resolve($n->a(), $rows);
                if ($n->cond !== null) {
                    self::resolveCond($n->cond, $rows);
                }
                break;
            case 'ratio':
            case 'percent':
                self::resolve($n->l(), $rows);
                if ($n->den !== null) {
                    self::resolve($n->den, $rows);
                }
                break;
            case 'group_by':
                $n->groupPath = self::resolvePath($n->groupPath, $rows) ?? [];
                self::resolve($n->l(), $rows);
                break;
            case 'agg':
                $n->path = self::resolvePath($n->path, $rows);
                break;
        }
    }

    /** @param list<mixed> $rows */
    private static function resolveCond(Node $c, array $rows): void
    {
        foreach (self::condNodes($c) as $t) {
            $t->path = self::resolvePath($t->path, $rows);
        }
    }

    /**
     * The tests (compare, in, is ...) in a condition, left to right.
     *
     * @return list<Node>
     */
    public static function condNodes(Node $c): array
    {
        if ($c->kind === 'and' || $c->kind === 'or') {
            return array_merge(self::condNodes($c->l()), self::condNodes($c->r()));
        }
        if ($c->kind === 'not') {
            return self::condNodes($c->l());
        }
        return [$c];
    }

    /**
     * @param list<string> $path
     * @param list<mixed> $rows
     */
    private static function validatePath(array $path, array $rows): void
    {
        if ($path === [] || $rows === []) {
            return;
        }
        $level = $rows;
        foreach ($path as $cur) {
            $next = [];
            $found = false;
            foreach ($level as $obj) {
                if ($obj === null) {
                    continue;
                }
                if (Rows::isRec($obj)) {
                    if (Rows::has($obj, $cur)) {
                        $found = true;
                        $next[] = Rows::get($obj, $cur);
                    }
                } elseif (Rows::isList($obj)) {
                    if (in_array(strtolower($cur), ['length', 'size'], true)) {
                        $found = true;
                    }
                    foreach ($obj as $item) {
                        if (Rows::isRec($item) && Rows::has($item, $cur)) {
                            $found = true;
                            $next[] = Rows::get($item, $cur);
                        }
                    }
                }
            }
            if (!$found) {
                throw new EvalError("Unknown column '$cur'");
            }
            $level = $next;
        }
    }

    // ----------------------------------------------------------------------------------------------------------
    // Conditions
    // ----------------------------------------------------------------------------------------------------------

    /**
     * The values a path leads to; a missing key gives [null].
     *
     * @param list<string> $path
     * @return list<mixed>
     */
    public static function pathValues(mixed $obj, array $path): array
    {
        if ($obj === null) {
            return [null];
        }
        if ($path === []) {
            return [$obj];
        }
        $cur = $path[0];
        if (Rows::isRec($obj)) {
            if (!Rows::has($obj, $cur)) {
                return [null];
            }
            $val = Rows::get($obj, $cur);
            return count($path) === 1 ? [$val] : self::pathValues($val, array_slice($path, 1));
        }
        if (Rows::isList($obj)) {
            if (count($path) === 1 && in_array(strtolower($cur), ['length', 'size'], true)
                && !($obj !== [] && Rows::isRec($obj[0]) && Rows::has($obj[0], $cur))) {
                return [count($obj)];
            }
            $res = [];
            foreach ($obj as $item) {
                array_push($res, ...self::pathValues($item, $path));
            }
            return $res;
        }
        throw new EvalError("Cannot traverse path '$cur' on non-object " . Py::typeName($obj));
    }

    /**
     * For each place the path leads to, whether its last field is there (null counts as there).
     *
     * @param list<string> $path
     * @return list<bool>
     */
    public static function fieldPresent(mixed $obj, array $path): array
    {
        if ($path === []) {
            return [true];
        }
        if (Rows::isList($obj)) {
            $res = [];
            foreach ($obj as $item) {
                array_push($res, ...self::fieldPresent($item, $path));
            }
            return $res;
        }
        if (!Rows::isRec($obj) || !Rows::has($obj, $path[0])) {
            return [false];
        }
        if (count($path) === 1) {
            return [true];
        }
        $next = Rows::get($obj, $path[0]);
        if ($next === null) {
            return [false];
        }
        return self::fieldPresent($next, array_slice($path, 1));
    }

    public static function compare(mixed $a, string $op, mixed $b): bool
    {
        if ($a === null || $b === null) {
            if ($op === '=') {
                return $a === $b;
            }
            if ($op === '!=') {
                return $a !== $b;
            }
            return false;
        }
        $aNum = Rows::isNum($a);
        $bNum = Rows::isNum($b);
        if ($aNum !== $bNum) {
            throw new EvalError('Type mismatch: cannot compare ' . Py::typeName($a) . ' with ' . Py::typeName($b));
        }
        if (is_bool($a) || is_bool($b)) {
            if (!(is_bool($a) && is_bool($b))) {
                throw new EvalError('Type mismatch: cannot compare boolean with ' . Py::typeName($b));
            }
            if ($op === '=') {
                return $a === $b;
            }
            if ($op === '!=') {
                return $a !== $b;
            }
            throw new EvalError("Unsupported operator '$op' for booleans");
        }
        if (is_string($a) && is_string($b)) {
            $c = strcmp($a, $b);
        } elseif ($aNum && $bNum) {
            /** @var int|float|BigInt $a */
            /** @var int|float|BigInt $b */
            if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
                return $op === '!=';
            }
            $c = Rows::numCmp($a, $b);
        } else {
            throw new EvalError('Unsupported comparison between ' . Py::typeName($a) . ' and ' . Py::typeName($b));
        }
        return match ($op) {
            '=' => $c === 0,
            '!=' => $c !== 0,
            '<' => $c < 0,
            '<=' => $c <= 0,
            '>' => $c > 0,
            '>=' => $c >= 0,
            default => throw new EvalError("Unsupported operator '$op'"),
        };
    }

    /** @return list<Node> */
    private static function flattenAnd(Node $c): array
    {
        return $c->kind === 'and' ? array_merge(self::flattenAnd($c->l()), self::flattenAnd($c->r())) : [$c];
    }

    private static function isItemCond(Node $c, string $list): bool
    {
        $tests = self::condNodes($c);
        foreach ($tests as $t) {
            $p = $t->p();
            if ($p === [] || $p[0] !== $list || count($p) < 2) {
                return false;
            }
            if (count($p) === 2 && ($p[1] === 'length' || $p[1] === 'size')) {
                return false;
            }
        }
        return $tests !== [];
    }

    public static function holds(Node $c, mixed $row): bool
    {
        switch ($c->kind) {
            case 'or':
                return self::holds($c->l(), $row) || self::holds($c->r(), $row);
            case 'and':
                $conj = self::flattenAnd($c);
                $handled = [];
                if (Rows::isRec($row)) {
                    foreach (Rows::items($row) as $k => $items) {
                        if (!Rows::isList($items)) {
                            continue;
                        }
                        $lk = (string) $k;
                        $itemConds = array_values(array_filter($conj, fn (Node $x) => self::isItemCond($x, $lk)));
                        if (count($itemConds) > 1) {
                            $matched = false;
                            foreach ($items as $item) {
                                $env = Rows::one($lk, [$item]);
                                $all = true;
                                foreach ($itemConds as $ic) {
                                    if (!self::holds($ic, $env)) {
                                        $all = false;
                                        break;
                                    }
                                }
                                if ($all) {
                                    $matched = true;
                                    break;
                                }
                            }
                            if (!$matched) {
                                return false;
                            }
                            foreach ($itemConds as $ic) {
                                $handled[spl_object_id($ic)] = true;
                            }
                        }
                    }
                }
                foreach ($conj as $x) {
                    if (!isset($handled[spl_object_id($x)]) && !self::holds($x, $row)) {
                        return false;
                    }
                }
                return true;
            case 'not':
                return !self::holds($c->l(), $row);
            case 'compare':
                foreach (self::pathValues($row, $c->p()) as $v) {
                    if (self::compare($v, $c->op, $c->value)) {
                        return true;
                    }
                }
                return false;
            case 'in':
                foreach (self::pathValues($row, $c->p()) as $v) {
                    if ($v !== null) {
                        foreach ($c->values as $t) {
                            if (self::compare($v, '=', $t)) {
                                return true;
                            }
                        }
                    }
                }
                return false;
            case 'is_null':
                return in_array(null, self::pathValues($row, $c->p()), true);
            case 'is_not_null':
                foreach (self::pathValues($row, $c->p()) as $v) {
                    if ($v !== null) {
                        return true;
                    }
                }
                return false;
            case 'is_missing':
                return !in_array(true, self::fieldPresent($row, $c->p()), true);
            case 'is_present':
                return in_array(true, self::fieldPresent($row, $c->p()), true);
        }
        throw new EvalError("Unknown condition type: $c->kind");
    }

    /**
     * The values an aggregate reads from a row; through a list of objects, only the items that pass the
     * item-level conditions count.
     *
     * @param list<string> $path
     * @return list<mixed>
     */
    private static function aggValues(mixed $row, array $path, ?Node $cond): array
    {
        $top = $path[0];
        if (Rows::isRec($row)) {
            $items = Rows::get($row, $top);
            if (Rows::isList($items)) {
                $sub = array_slice($path, 1);
                $res = [];
                foreach ($items as $item) {
                    $ok = true;
                    if ($cond !== null) {
                        try {
                            $ok = self::holds($cond, Rows::one($top, [$item]));
                        } catch (EvalError) {
                            $ok = true;
                        }
                    }
                    if ($ok) {
                        array_push($res, ...self::pathValues($item, $sub));
                    }
                }
                return $res;
            }
        }
        return self::pathValues($row, $path);
    }

    /** The top-level ID column used for row references: given, or the first unique id-like column. */
    public static function findIdColumn(mixed $data, ?string $idColumn = null): ?string
    {
        if (!Rows::isList($data) || $data === [] || !Rows::isRec($data[0])) {
            if ($idColumn !== null) {
                throw new \InvalidArgumentException("id_column '$idColumn' not found in data");
            }
            return null;
        }
        $cols = array_map('strval', array_keys(Rows::items($data[0])));
        if ($idColumn !== null) {
            if (!in_array($idColumn, $cols, true)) {
                throw new \InvalidArgumentException("id_column '$idColumn' not found in data");
            }
            return $idColumn;
        }
        foreach ($cols as $c) {
            $low = strtolower($c);
            if ($low === 'id' || str_ends_with($low, '_id') || str_ends_with($c, 'Id')) {
                $seen = [];
                foreach ($data as $row) {
                    $v = Rows::get($row, $c);
                    if ($v === null || $v === '' || (is_float($v) && is_nan($v))) {
                        continue 2;
                    }
                    $seen[Py::str($v)] = true;
                }
                if (count($seen) === count($data)) {
                    return $c;
                }
            }
        }
        return null;
    }

    // ----------------------------------------------------------------------------------------------------------
    // Evaluation
    // ----------------------------------------------------------------------------------------------------------

    /** @param list<mixed> $refs */
    private static function ok(mixed $value, int $matched, array $refs, bool $capped): ComputeResult
    {
        return new ComputeResult(true, $value, $matched, $refs, $capped, null);
    }

    public static function fail(string $error): ComputeResult
    {
        return new ComputeResult(false, null, 0, [], false, $error);
    }

    /** @param list<mixed> $data */
    public static function evaluate(Node $query, array $data, bool $withRefs = false): ComputeResult
    {
        $agg = $query->a();
        if ($agg->kind === 'ratio' || $agg->kind === 'percent') {
            return self::evaluateRatio($agg, $data, $withRefs);
        }
        try {
            return self::evaluateAgg($query, $agg, $data, $withRefs);
        } catch (EvalError $e) {
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::fail('Evaluation error: ' . $e->getMessage());
        }
    }

    /** @param list<mixed> $data */
    private static function evaluateAgg(Node $query, Node $agg, array $data, bool $withRefs): ComputeResult
    {
        $name = $agg->aggName();
        $cond = $query->cond;
        if ($data === []) {
            if (in_array($name, ['count', 'count_distinct', 'sum'], true)) {
                return self::ok(0, 0, [], false);
            }
            if ($name === 'group_by') {
                $many = $agg->rankAll || $agg->having !== null || ($agg->limit ?? 1) > 1;
                return self::ok($many ? [] : null, 0, [], false);
            }
            return self::ok(null, 0, [], false);
        }

        $paths = [];
        if ($name === 'group_by') {
            $paths[] = $agg->groupPath;
            if ($agg->l()->p() !== []) {
                $paths[] = $agg->l()->p();
            }
        } elseif ($agg->p() !== []) {
            $paths[] = $agg->p();
        }
        if ($cond !== null) {
            foreach (self::condNodes($cond) as $t) {
                $paths[] = $t->p();
            }
        }
        foreach ($paths as $p) {
            self::validatePath($p, $data);
        }

        if ($cond === null) {
            $matching = $data;
        } else {
            $matching = [];
            foreach ($data as $row) {
                if (self::holds($cond, $row)) {
                    $matching[] = $row;
                }
            }
        }
        $matched = count($matching);
        $refs = [];
        if ($withRefs) {
            $id = self::findIdColumn($data);
            foreach ($data as $idx => $row) {
                if (count($refs) >= self::ROW_REFS_CAP) {
                    break;
                }
                if ($cond === null || self::holds($cond, $row)) {
                    $refs[] = $id !== null && Rows::isRec($row) && Rows::has($row, $id) ? Rows::get($row, $id) : $idx;
                }
            }
        }
        $capped = $withRefs && $matched > self::ROW_REFS_CAP;

        if ($name === 'count') {
            return self::ok($matched, $matched, $refs, $capped);
        }
        if ($name === 'count_distinct') {
            $path = $agg->p();
            if ($path === []) {
                return self::fail('count distinct requires column path');
            }
            $unique = [];
            foreach ($matching as $r) {
                foreach (self::aggValues($r, $path, $cond) as $v) {
                    if ($v !== null) {
                        $unique[self::hashKey($v, false)] = true;
                    }
                }
            }
            return self::ok(count($unique), $matched, $refs, $capped);
        }
        if ($name === 'group_by') {
            return self::groupBy($agg, $cond, $matching, $matched, $refs, $capped);
        }

        $path = $agg->p();
        if ($path === []) {
            return self::fail("Aggregate '$name' requires path");
        }
        /** @var list<int|float|BigInt|string> $values */
        $values = [];
        $nText = 0;
        foreach ($matching as $r) {
            foreach (self::aggValues($r, $path, $cond) as $v) {
                if ($v === null) {
                    continue;
                }
                if (is_string($v) && ($name === 'min' || $name === 'max')) {
                    $values[] = $v; // text and ISO timestamps compare as text
                    $nText++;
                    continue;
                }
                if (!Rows::isNum($v)) {
                    return self::fail("Non-numeric value in $name: " . Py::str($v));
                }
                /** @var int|float|BigInt $v */
                $values[] = $v;
            }
        }
        if ($nText > 0 && $nText < count($values)) {
            return self::fail("Mixed text and numbers in $name");
        }
        foreach ($values as $v) {
            if (is_float($v) && !is_finite($v)) {
                return self::fail("Value out of range in $name: a value is not a finite number");
            }
        }
        if ($name === 'sum') {
            /** @var list<int|float|BigInt> $values */
            return self::ok($values === [] ? 0 : self::exactSum($values), $matched, $refs, $capped);
        }
        if ($values === []) {
            return self::ok(null, $matched, $refs, $capped);
        }
        if ($name === 'avg') {
            /** @var list<int|float|BigInt> $values */
            $avg = self::exactAvg($values);
            if (!is_finite($avg)) {
                return self::fail('Value out of range in avg: the result is not a finite number');
            }
            return self::ok($avg, $matched, $refs, $capped);
        }
        if ($name === 'min' || $name === 'max') {
            $best = $values[0];
            foreach ($values as $v) {
                $c = $nText > 0 ? strcmp((string) $v, (string) $best) : Rows::numCmp(self::n($v), self::n($best));
                if (($name === 'min' && $c < 0) || ($name === 'max' && $c > 0)) {
                    $best = $v;
                }
            }
            return self::ok($best, $matched, $refs, $capped);
        }
        if ($name === 'median') {
            /** @var list<int|float|BigInt> $values */
            usort($values, [Rows::class, 'numCmp']);
            $mid = intdiv(count($values), 2);
            if (count($values) % 2 === 1) {
                $med = $values[$mid];
            } else {
                $med = Rows::toFloat($values[$mid - 1]) / 2 + Rows::toFloat($values[$mid]) / 2;
            }
            return self::ok($med, $matched, $refs, $capped);
        }
        return self::fail("Unknown aggregate $name");
    }

    private static function n(mixed $v): int|float|BigInt
    {
        if (is_int($v) || is_float($v) || $v instanceof BigInt) {
            return $v;
        }
        throw new EvalError('not a number');
    }

    /**
     * A key under which equal values meet, as in a Python set or dict: 1, 1.0 (and, for group keys, true)
     * are one key; "1" is another.
     */
    private static function hashKey(mixed $v, bool $boolIsNumber): string
    {
        if (is_bool($v)) {
            return $boolIsNumber ? ($v ? 'n:1' : 'n:0') : ($v ? 'b:1' : 'b:0');
        }
        if (is_string($v)) {
            return 's:' . $v;
        }
        if (is_float($v) && !is_finite($v)) {
            return 'f:' . Py::floatRepr($v);
        }
        if (is_int($v) || is_float($v) || $v instanceof BigInt) {
            return 'n:' . Exact::plain(Exact::of($v));
        }
        throw new EvalError("unhashable type: '" . Py::typeName($v) . "'");
    }

    /**
     * @param list<mixed> $matching
     * @param list<mixed> $refs
     */
    private static function groupBy(Node $g, ?Node $cond, array $matching, int $matched, array $refs, bool $capped): ComputeResult
    {
        /** @var array<string, array{mixed, list<mixed>}> $groups */
        $groups = [];
        foreach ($matching as $r) {
            foreach (self::pathValues($r, $g->groupPath) as $gv) {
                if ($gv !== null) {
                    $k = self::hashKey($gv, true);
                    if (!isset($groups[$k])) {
                        $groups[$k] = [$gv, []];
                    }
                    $groups[$k][1][] = $r;
                }
            }
        }
        if ($groups === []) {
            return self::ok(null, $matched, $refs, $capped);
        }
        $sub = $g->l();
        /** @var list<array{float, int, mixed}> $scores */
        $scores = [];
        $idx = 0;
        foreach ($groups as [$key, $rows]) {
            if ($sub->name === 'count') {
                $score = (float) count($rows);
            } else {
                $vals = [];
                foreach ($rows as $r) {
                    foreach (self::aggValues($r, $sub->p(), $cond) as $v) {
                        if ($v !== null) {
                            if (!Rows::isNum($v)) {
                                return self::fail("Non-numeric value in $sub->name: " . Py::str($v));
                            }
                            /** @var int|float|BigInt $v */
                            $vals[] = $v;
                        }
                    }
                }
                $finite = true;
                foreach ($vals as $v) {
                    $finite = $finite && !(is_float($v) && !is_finite($v));
                }
                if ($vals === []) {
                    $score = $sub->name === 'sum' ? 0.0 : null;
                } elseif (!$finite) {
                    $floats = array_map([Rows::class, 'toFloat'], $vals);
                    $score = $sub->name === 'sum' ? array_sum($floats) : array_sum($floats) / count($floats);
                } elseif ($sub->name === 'sum') {
                    $score = Exact::toFloat(Exact::sum($vals)); // the exact total, rounded once: groups rank by it
                } else {
                    $score = self::exactAvg($vals);
                }
            }
            if ($score !== null) {
                $scores[] = [(float) $score, $idx, $key];
            }
            $idx++;
        }

        if ($g->having !== null) {
            [$op, $bound] = $g->having;
            $keys = [];
            foreach ($scores as [$score, , $key]) {
                if (self::compare($score, $op, $bound)) {
                    $keys[] = $key;
                }
            }
            return self::ok($keys, $matched, $refs, $capped);
        }
        if ($g->rankAll) {
            usort($scores, fn ($x, $y) => [$y[0], $x[1]] <=> [$x[0], $y[1]]);
            return self::ok(array_map(fn ($s) => $s[2], $scores), $matched, $refs, $capped);
        }
        if ($g->limit !== null && $g->limit > 1) {
            $top = $g->order === 'top';
            usort($scores, fn ($x, $y) => ($top ? $y[0] <=> $x[0] : $x[0] <=> $y[0]) ?: $x[1] <=> $y[1]);
            $lim = $g->limit;
            if (count($scores) > $lim && $scores[$lim - 1][0] === $scores[$lim][0]) {
                $cut = $scores[$lim - 1][0];
                $tied = [];
                foreach ($scores as [$sc, , $k]) {
                    if ($sc === $cut) {
                        $tied[] = Py::str($k);
                    }
                }
                return self::fail("Tie at position $lim between groups: " . implode(', ', $tied));
            }
            return self::ok(array_map(fn ($s) => $s[2], array_slice($scores, 0, $lim)), $matched, $refs, $capped);
        }
        if ($scores === []) {
            return self::ok(null, $matched, $refs, $capped);
        }
        $top = $g->order === 'top';
        usort($scores, fn ($x, $y) => $top ? $y[0] <=> $x[0] : $x[0] <=> $y[0]);
        $win = $scores[0][0];
        $tied = array_values(array_filter($scores, fn ($s) => $s[0] === $win));
        if (count($tied) > 1) {
            usort($tied, fn ($x, $y) => $x[1] <=> $y[1]);
            return self::fail('Tie between groups: ' . implode(', ', array_map(fn ($s) => Py::str($s[2]), $tied)));
        }
        return self::ok($scores[0][2], $matched, $refs, $capped);
    }

    /**
     * Sum without floating-point drift: each value adds as the decimal it is written as, so 0.1 + 0.2 is 0.3
     * and whole totals past 2^53 (or past 64 bits) stay exact. The result is an int when the inputs are whole
     * and the total fits an int, else a float when a float holds the total exactly, else the total's decimal
     * digits as a string (such as "10000000000000000.5").
     *
     * @param list<int|float|BigInt> $values
     */
    public static function exactSum(array $values): int|float|string
    {
        $allInt = true;
        $t = 0;
        foreach ($values as $v) {
            if (!is_int($v)) {
                $allInt = false;
                break;
            }
            $t = Exact::addInt($t, $v);
            if ($t === null) {
                $allInt = false;
                break;
            }
        }
        if ($allInt) {
            return $t;
        }
        $whole = true;
        foreach ($values as $v) {
            if (is_float($v)) {
                $whole = false;
                break;
            }
        }
        $total = Exact::sum($values);
        if (!$whole) {
            $f = Exact::toFloat($total);
            if (is_finite($f) && Exact::equal(Exact::of($f), $total)) {
                return $f; // a float total stays a float (1.5 + 2.5 is 4.0)
            }
        }
        $plain = Exact::plain($total);
        if (Exact::isWhole($total) && Exact::fitsInt($plain)) {
            return (int) $plain;
        }
        return $plain;
    }

    /**
     * The mean from the exact total, rounded once.
     *
     * @param list<int|float|BigInt> $values
     */
    public static function exactAvg(array $values): float
    {
        $t = 0;
        foreach ($values as $v) {
            if (!is_int($v)) {
                $t = null;
                break;
            }
            $t = Exact::addInt($t, $v);
            if ($t === null || abs($t) > 9007199254740992) {
                $t = null;
                break;
            }
        }
        if ($t !== null) {
            return $t / count($values) + 0.0; // both exact as floats: one correctly rounded division
        }
        return Exact::divToFloat(Exact::sum($values), count($values));
    }

    /** @param list<mixed> $data */
    private static function evaluateRatio(Node $r, array $data, bool $withRefs): ComputeResult
    {
        $num = $r->l();
        if ($r->den === null && $num->a()->aggName() !== 'count') {
            $a = $num->a();
            return self::fail("$r->kind of $a needs a denominator, for example $r->kind($num, $a)");
        }
        $n = self::evaluate($num, $data, $withRefs);
        if (!$n->ok) {
            return $n;
        }
        if ($r->den !== null) {
            $d = self::evaluate($r->den, $data);
            if (!$d->ok) {
                return $d;
            }
            $den = $d->value;
        } else {
            $den = count($data);
        }
        foreach ([$n->value, $den] as $v) {
            if (!Rows::isNum($v)) {
                return self::fail("$r->kind needs numeric parts, got " . Py::repr($v));
            }
        }
        $dv = Rows::toFloat(self::n($den));
        if ($dv == 0) {
            return self::fail("$r->kind: the denominator is 0");
        }
        $value = Rows::toFloat(self::n($n->value)) / $dv;
        return self::ok($r->kind === 'percent' ? $value * 100 : $value, $n->matchedRows, $n->rowRefs, $n->rowRefsCapped);
    }
}

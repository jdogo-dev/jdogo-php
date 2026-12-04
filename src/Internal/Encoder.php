<?php

declare(strict_types=1);

namespace JDogo\Internal;

use JDogo\BigInt;
use JDogo\JsonObject;

/**
 * The compact encoder: the lossless document format, byte for byte the same as the Java, Python,
 * TypeScript and Go SDKs write it (spec 2.3). Input is already in the value model (Value::normalize).
 *
 * @internal
 */
final class Encoder
{
    private const COLLAPSE_THRESHOLD = 0.5;
    private const COLLAPSE_SAMPLE_ROWS = 256;

    private bool $sawNested = false;

    private function __construct(private bool $nest, private bool $timeDeltas)
    {
    }

    /**
     * Picks the shortest of the nested table, the flat table and the inline value, as every SDK does
     * (lengths in UTF-16 units).
     */
    public static function compact(mixed $v, bool $timeDeltas): string
    {
        $o = new self(true, $timeDeltas);
        $best = $o->encodeWith($v);
        if ($best !== null && $o->sawNested) {
            $flat = (new self(false, $timeDeltas))->encodeWith($v);
            if ($flat !== null && Text::len16($flat) < Text::len16($best)) {
                $best = $flat;
            }
        }
        if ($best === null || Text::len16($best) < 256) {
            $inline = self::inline($v, false, true);
            if ($best === null || Text::len16($inline) <= Text::len16($best)) {
                $best = $inline;
            }
        }
        return $best;
    }

    // ------------------------------------------------------------------ inline values

    public static function inline(mixed $v, bool $inWrap, bool $top): string
    {
        if ($v === null) {
            return '~';
        }
        if (is_string($v)) {
            return Text::writeString($v, $inWrap, $top);
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return Number::compactFloat($v);
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if ($v instanceof BigInt) {
            return $v->digits;
        }
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $e) {
                $parts[] = self::inline($e, $inWrap, false);
            }
            return '[' . implode(',', $parts) . ']';
        }
        /** @var JsonObject $v */
        $parts = [];
        foreach ($v->toArray() as $k => $e) {
            $parts[] = Text::writeKey((string) $k) . ':' . self::inline($e, $inWrap, false);
        }
        return '{' . implode(',', $parts) . '}';
    }

    // ------------------------------------------------------------------ equality as the Java codec sees it

    /** Same type and same value: 0 and 0.0 differ, as do 0.0 and -0.0; NaN equals nothing. */
    public static function sameValue(mixed $a, mixed $b): bool
    {
        if (is_float($a)) {
            return is_float($b) && $a === $b && Number::signbit($a) === Number::signbit($b);
        }
        if ($a instanceof BigInt) {
            return $b instanceof BigInt && $a->digits === $b->digits;
        }
        if (is_array($a) || $a instanceof JsonObject) {
            return false;
        }
        return $a === $b;
    }

    /** sameValue for lists and objects too, with keys in the same order. */
    public static function deepSame(mixed $a, mixed $b): bool
    {
        if (is_array($a)) {
            if (!is_array($b) || count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $x) {
                if (!self::deepSame($x, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof JsonObject) {
            if (!$b instanceof JsonObject || count($a) !== count($b)) {
                return false;
            }
            $ka = array_keys($a->toArray());
            $kb = array_keys($b->toArray());
            if ($ka !== $kb) {
                return false;
            }
            $bv = $b->toArray();
            foreach ($a->toArray() as $k => $x) {
                if (!self::deepSame($x, $bv[$k])) {
                    return false;
                }
            }
            return true;
        }
        return self::sameValue($a, $b);
    }

    // ------------------------------------------------------------------ schema builder

    /** @param list<Field> $fields */
    public static function cellCount(array $fields): int
    {
        $n = 0;
        foreach ($fields as $f) {
            if ($f->kind === Field::CONST) {
                continue;
            }
            $n += ($f->kind === Field::OBJ && !$f->wrapped) ? self::cellCount($f->sub) : 1;
        }
        return $n;
    }

    /**
     * One column order that keeps every row's own key order, as the Java codec does: a topological sort
     * of "a comes before b" taken from each row, ties broken by first appearance. Null when rows disagree.
     *
     * @param list<JsonObject> $maps
     * @return list<string>|null
     */
    public static function columnOrder(array $maps): ?array
    {
        $firstSeen = [];
        $succ = [];
        $indeg = [];
        $seen = [];
        foreach ($maps as $m) {
            $prev = null;
            foreach ($m->toArray() as $k => $_) {
                if (!isset($firstSeen[$k])) {
                    $firstSeen[$k] = count($seen);
                    $indeg[$k] = 0;
                    $seen[] = (string) $k;
                }
                if ($prev !== null && !isset($succ[$prev][$k])) {
                    $succ[$prev][$k] = true;
                    $indeg[$k]++;
                }
                $prev = $k;
            }
        }
        if (count($maps) === 1 || self::sameKeys($maps)) {
            return $seen; // every row in the same order: nothing to sort
        }
        $ready = [];
        foreach ($seen as $k) {
            if ($indeg[$k] === 0) {
                $ready[] = $k;
            }
        }
        $order = [];
        while ($ready !== []) {
            $best = 0;
            $nr = count($ready);
            for ($i = 1; $i < $nr; $i++) {
                if ($firstSeen[$ready[$i]] < $firstSeen[$ready[$best]]) {
                    $best = $i;
                }
            }
            $k = $ready[$best];
            array_splice($ready, $best, 1);
            $order[] = $k;
            foreach ($seen as $nx) { // in first-seen order
                if (isset($succ[$k][$nx])) {
                    if (--$indeg[$nx] === 0) {
                        $ready[] = $nx;
                    }
                }
            }
        }
        return count($order) === count($seen) ? $order : null;
    }

    /** @param list<JsonObject> $maps */
    private static function sameKeys(array $maps): bool
    {
        $first = array_keys($maps[0]->toArray());
        foreach ($maps as $m) {
            if (array_keys($m->toArray()) !== $first) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<JsonObject> $maps
     * @return list<Field>|null
     */
    private function buildFields(array $maps): ?array
    {
        $keys = self::columnOrder($maps);
        if ($keys === null || $keys === []) {
            return null;
        }
        $fields = [];
        foreach ($keys as $k) {
            $f = new Field($k);
            $present = [];
            $nonNull = [];
            $hasAbsent = false;
            $hasNull = false;
            foreach ($maps as $m) {
                $row = $m->toArray();
                if (!array_key_exists($k, $row)) {
                    $hasAbsent = true;
                    continue;
                }
                $v = $row[$k];
                $present[] = $v;
                if ($v === null) {
                    $hasNull = true;
                } else {
                    $nonNull[] = $v;
                }
            }
            $handled = false;
            if ($this->nest && $nonNull !== []) {
                $handled = $this->buildNested($f, $nonNull, $hasAbsent || $hasNull);
            }
            if (!$handled && !$hasAbsent && count($maps) >= 2) {
                $this->optimizeLeaf($f, $present);
            }
            $fields[] = $f;
        }
        self::collapseGuard($fields, $keys, $maps, true);
        return $fields;
    }

    /**
     * Makes $f a nested object or list-of-objects column when every non-null value allows it.
     *
     * @param list<mixed> $nonNull
     */
    private function buildNested(Field $f, array $nonNull, bool $absentOrNull): bool
    {
        $objs = self::allObjects($nonNull);
        if ($objs !== null) {
            $sub = $this->buildFields($objs);
            if ($sub !== null && self::cellCount($sub) > 0) {
                $f->kind = Field::OBJ;
                $f->sub = $sub;
                $f->wrapped = $absentOrNull;
                $this->sawNested = true;
                return true;
            }
            return false;
        }
        $items = [];
        $nullItem = false;
        foreach ($nonNull as $v) {
            if (!is_array($v)) {
                return false;
            }
            foreach ($v as $e) {
                if ($e === null) {
                    $nullItem = true;
                } elseif ($e instanceof JsonObject) {
                    $items[] = $e;
                } else {
                    return false;
                }
            }
        }
        if ($items === []) {
            return false;
        }
        $sub = $this->buildFields($items);
        if ($sub === null || self::cellCount($sub) === 0) {
            return false;
        }
        // Items with one cell or less are wrapped as (..), or an empty object would vanish.
        $f->kind = Field::ARR;
        $f->sub = $sub;
        $f->wrapped = $nullItem || self::cellCount($sub) <= 1;
        $this->sawNested = true;
        return true;
    }

    /**
     * @param array<mixed> $vals
     * @return list<JsonObject>|null
     */
    public static function allObjects(array $vals): ?array
    {
        $out = [];
        foreach ($vals as $v) {
            if (!$v instanceof JsonObject) {
                return null;
            }
            $out[] = $v;
        }
        return $out;
    }

    // ------------------------------------------------------------------ column forms (the Java codec's optimizeLeaf)

    private static function digitCost(int $x): int
    {
        return intdiv(strlen((string) $x) + 2, 3);
    }

    public static function stringCost(string $s): int
    {
        if ($s === '') {
            return 1;
        }
        $cost = Text::tokenEstimate($s);
        if (Text::needsQuoteRaw($s, false)) {
            $cost += 2;
        }
        return $cost;
    }

    /** @param list<mixed> $vals every row's value */
    private function optimizeLeaf(Field $f, array $vals): void
    {
        $first = $vals[0];
        $allSame = true;
        $n = count($vals);
        for ($i = 1; $i < $n; $i++) {
            if (!self::deepSame($vals[$i], $first)) {
                $allSame = false;
                break;
            }
        }
        if ($allSame) {
            $f->kind = Field::CONST;
            $f->constVal = $first;
            return;
        }
        if ($this->timeDeltas && TimeCol::column($vals) !== null) {
            $f->kind = Field::TIME;
            $f->timeUnit = TimeCol::column($vals)[0];
            $f->delta = true;
            return;
        }
        $isInts = true;
        $fits = true;
        foreach ($vals as $v) {
            if ($v instanceof BigInt) {
                $fits = false;
            } elseif (!is_int($v)) {
                $isInts = false;
                break;
            }
        }
        if ($isInts) {
            if ($n < 4 || !$fits) {
                return;
            }
            $plain = 0;
            $dc = 0;
            $prev = 0;
            foreach ($vals as $x) {
                $d = $x - $prev;
                if (!is_int($d)) {
                    return; // the difference overflows 64 bits
                }
                $plain += self::digitCost($x);
                $dc += self::digitCost($d);
                $prev = $x;
            }
            if ($dc <= $plain * 0.85) {
                $f->kind = Field::DELTA;
                $f->delta = true;
            }
            return;
        }
        foreach ($vals as $v) {
            if (!is_string($v)) {
                return;
            }
        }
        /** @var list<string> $vals */
        self::optimizeStrings($f, $vals);
    }

    /** @param list<string> $strs */
    private static function optimizeStrings(Field $f, array $strs): void
    {
        $n = count($strs);
        $distinct = [];
        $index = [];
        foreach ($strs as $s) {
            if (!isset($index[$s])) {
                $index[$s] = count($distinct);
                $distinct[] = $s;
            }
        }
        $canDict = $n >= 4 && count($distinct) <= 99 && count($distinct) * 2 <= $n;
        if (!$canDict && $n < 3) {
            return;
        }
        $pfx = Text::snapPrefix($strs);
        $sfx = Text::snapSuffix($strs, Text::len16($pfx));
        $canAffix = Text::len16($pfx) >= 2 || Text::len16($sfx) >= 2; // $n >= 3 here
        if (!$canDict && !$canAffix) {
            return;
        }
        $plain = 0;
        foreach ($strs as $s) {
            $plain += self::stringCost($s);
        }
        $bestCost = $plain * 0.95;
        $best = '';
        if ($canDict) {
            $dc = $n;
            foreach ($distinct as $k) {
                $dc += self::stringCost($k) + 1;
            }
            if ($dc < $bestCost) {
                $bestCost = $dc;
                $best = 'dict';
            }
        }
        $prefixDelta = false;
        if ($canAffix) {
            $pc = 0;
            if ($pfx !== '') {
                $pc += Text::tokenEstimate(Text::writeAffix($pfx)) + 1;
            }
            if ($sfx !== '') {
                $pc += Text::tokenEstimate(Text::writeAffix($sfx)) + 1;
            }
            $allInts = $pfx !== '' && $sfx === '';
            $inner = [];
            $lp = strlen($pfx);
            $ls = strlen($sfx);
            foreach ($strs as $s) {
                $mid = substr($s, $lp, strlen($s) - $lp - $ls);
                $inner[] = $mid;
                $pc += self::stringCost($mid);
                $allInts = $allInts && preg_match('/^(?:0|[1-9][0-9]{0,16})\z/', $mid) === 1;
            }
            $pd = INF;
            if ($allInts) {
                $cost = Text::tokenEstimate(Text::writeAffix($pfx)) + 2;
                $prev = 0;
                foreach ($inner as $x) {
                    $cur = (int) $x;
                    $cost += self::digitCost($cur - $prev);
                    $prev = $cur;
                }
                $pd = $cost;
            }
            if ($pd < $pc && $pd < $bestCost) {
                $best = 'affix';
                $prefixDelta = true;
            } elseif ($pc < $bestCost) {
                $best = 'affix';
            }
        }
        if ($best === 'dict') {
            $f->kind = Field::DICT;
            $f->dict = $distinct;
            $f->dictIndex = $index;
        } elseif ($best === 'affix') {
            $f->kind = Field::AFFIX;
            $f->prefix = $pfx;
            $f->suffix = $sfx;
            $f->delta = $prefixDelta;
        }
    }

    // ------------------------------------------------------------------ collapse guard

    /** A value's text as Java's String.valueOf writes it; null for null, absent, lists and objects. */
    private static function scalarText(mixed $v): ?string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if ($v instanceof BigInt) {
            return $v->digits;
        }
        if (is_float($v)) {
            return Number::javaDouble($v);
        }
        return null;
    }

    /**
     * Java applyCollapseGuard (spec 2.3 rule 2.2): a hoisted prefix or suffix must not leave a column
     * printing the same cells as another column in half the rows or more (user_77 -> 77 next to id 77);
     * models misread such columns. It tries prefix and suffix, then suffix only, then prefix only, and
     * otherwise writes the values plainly. The compact encoder skips difference columns.
     *
     * @param list<Field> $fields
     * @param list<string> $keys
     * @param list<JsonObject> $maps
     */
    public static function collapseGuard(array $fields, array $keys, array $maps, bool $compact): void
    {
        $nRows = min(count($maps), self::COLLAPSE_SAMPLE_ROWS);
        if ($nRows < 2 || count($fields) < 2) {
            return;
        }
        $any = false;
        foreach ($fields as $f) {
            if ($f->kind === Field::AFFIX && !($compact && $f->delta)) {
                $any = true;
            }
        }
        if (!$any) {
            return;
        }
        $raw = [];
        foreach ($keys as $i => $k) {
            for ($r = 0; $r < $nRows; $r++) {
                $raw[$i][$r] = self::scalarText($maps[$r]->get($k));
            }
        }
        $limit = (int) ceil($nRows * self::COLLAPSE_THRESHOLD);
        $compared = static function (Field $g) use ($compact): bool {
            if ($compact && $g->kind === Field::AFFIX && $g->delta) {
                return false;
            }
            return $g->kind === Field::ANY || $g->kind === Field::AFFIX;
        };
        $collides = static function (int $k, string $pfx, string $sfx) use ($fields, $raw, $nRows, $limit, $compared): bool {
            foreach ($fields as $j => $g) {
                if ($j === $k || !$compared($g)) {
                    continue;
                }
                $hits = 0;
                for ($r = 0; $r < $nRows; $r++) {
                    if ($raw[$k][$r] === null) {
                        continue;
                    }
                    $mine = Text::stripAffix($raw[$k][$r], $pfx, $sfx);
                    if ($mine === null) {
                        continue;
                    }
                    $theirs = $raw[$j][$r];
                    if ($theirs !== null && $g->kind === Field::AFFIX) {
                        $theirs = Text::stripAffix($theirs, $g->prefix, $g->suffix);
                    }
                    if ($theirs !== null && $mine === $theirs) {
                        if (++$hits >= $limit) {
                            return true;
                        }
                    }
                }
            }
            return false;
        };
        foreach ($fields as $k => $f) {
            if ($f->kind !== Field::AFFIX || ($compact && $f->delta)) {
                continue;
            }
            $candidates = [[$f->prefix, $f->suffix]];
            if ($f->prefix !== '' && $f->suffix !== '') {
                $candidates[] = ['', $f->suffix];
                $candidates[] = [$f->prefix, ''];
            }
            $chosen = false;
            foreach ($candidates as [$p, $s]) {
                if (!$collides($k, $p, $s)) {
                    $f->prefix = $p;
                    $f->suffix = $s;
                    $chosen = true;
                    break;
                }
            }
            if (!$chosen) {
                $f->kind = Field::ANY;
                $f->prefix = '';
                $f->suffix = '';
            }
        }
    }

    // ------------------------------------------------------------------ table writer

    /** @param list<Field> $fields */
    private static function headerSpecs(array $fields): string
    {
        $parts = [];
        foreach ($fields as $f) {
            $s = Text::writeKey($f->name);
            switch ($f->kind) {
                case Field::CONST:
                    $s .= '=' . self::inline($f->constVal, false, false);
                    break;
                case Field::OBJ:
                    $s .= ($f->wrapped ? '?{' : '{') . self::headerSpecs($f->sub) . '}';
                    break;
                case Field::ARR:
                    $s .= ($f->wrapped ? '[]?{' : '[]{') . self::headerSpecs($f->sub) . '}';
                    break;
                case Field::DICT:
                    $d = [];
                    foreach ($f->dict as $e) {
                        $d[] = Text::writeRawString($e, false);
                    }
                    $s .= '@' . implode(';', $d);
                    break;
                case Field::AFFIX:
                    if ($f->prefix !== '') {
                        $s .= '^' . Text::writeAffix($f->prefix);
                    }
                    if ($f->suffix !== '') {
                        $s .= '$' . Text::writeAffix($f->suffix);
                    }
                    if ($f->delta) {
                        $s .= '+';
                    }
                    break;
                case Field::DELTA:
                    $s .= '+';
                    break;
                case Field::TIME:
                    $s .= $f->timeUnit === TimeCol::MILLIS ? '+t3' : '+t';
                    break;
            }
            $parts[] = $s;
        }
        return implode(',', $parts);
    }

    /**
     * Writes one row's cells; $started says whether a cell has been written on this line.
     *
     * @param list<Field> $fields
     */
    private static function writeFields(string &$b, array $fields, ?JsonObject $m, bool &$started, bool $inWrap): void
    {
        $row = $m === null ? [] : $m->toArray();
        foreach ($fields as $f) {
            if ($f->kind === Field::CONST) {
                continue;
            }
            $present = array_key_exists($f->name, $row);
            $v = $present ? $row[$f->name] : null;
            if ($f->kind === Field::OBJ && !$f->wrapped) {
                self::writeFields($b, $f->sub, $v instanceof JsonObject ? $v : null, $started, $inWrap);
                continue;
            }
            if ($started) {
                $b .= ',';
            }
            $started = true;
            if (!$present) {
                continue;
            }
            switch ($f->kind) {
                case Field::OBJ:
                    if ($v === null) {
                        $b .= '~';
                        break;
                    }
                    $b .= '(';
                    $s = false;
                    self::writeFields($b, $f->sub, $v, $s, true);
                    $b .= ')';
                    break;
                case Field::ARR:
                    if ($v === null) {
                        $b .= '~';
                        break;
                    }
                    $b .= '[';
                    foreach ($v as $i => $item) {
                        if ($i > 0) {
                            $b .= ';';
                        }
                        $s = false;
                        if (!$f->wrapped) {
                            self::writeFields($b, $f->sub, $item instanceof JsonObject ? $item : null, $s, $inWrap);
                        } elseif ($item === null) {
                            $b .= '~';
                        } else {
                            $b .= '(';
                            self::writeFields($b, $f->sub, $item, $s, true);
                            $b .= ')';
                        }
                    }
                    $b .= ']';
                    break;
                default:
                    if (!$inWrap && $f->kind === Field::ANY && $f->prevVal !== null && self::sameValue($v, $f->prevVal) && self::dittoIsShorter($v)) {
                        $b .= '^';
                    } else {
                        $b .= self::writeLeaf($f, $v, $inWrap);
                        $f->prevVal = $v;
                    }
            }
        }
    }

    /**
     * Whether the ditto mark '^' is worth writing for a repeated value. Never for booleans (tokenizers
     * merge ",true" into one token while ",^," splits). Integers, and whole floats written as integers,
     * from two digits (spec 2.3 rule 2.5); other numbers always.
     */
    private static function dittoIsShorter(mixed $v): bool
    {
        if (is_string($v)) {
            return Text::len16($v) > 1 || Text::needsQuoteValue($v, false, false);
        }
        if (is_int($v)) {
            return $v <= -10 || $v >= 10;
        }
        if ($v instanceof BigInt) {
            return true;
        }
        if (is_float($v)) {
            if (is_nan($v) || is_infinite($v)) {
                return false;
            }
            if (Number::wholeUnder1e15($v)) {
                return $v <= -10 || $v >= 10;
            }
            return true;
        }
        return false;
    }

    private static function writeLeaf(Field $f, mixed $v, bool $inWrap): string
    {
        switch ($f->kind) {
            case Field::DICT:
                return (string) $f->dictIndex[$v];
            case Field::AFFIX:
                $mid = substr($v, strlen($f->prefix), strlen($v) - strlen($f->prefix) - strlen($f->suffix));
                if ($f->delta) {
                    return (string) $f->nextDiff((int) $mid);
                }
                if ($mid !== '' && ($mid[0] === '~' || $mid[0] === '^')) {
                    return Text::quote($mid); // readers take a leading '~' as null and a lone '^' as a ditto
                }
                return Text::writeRawString($mid, $inWrap);
            case Field::DELTA:
                return (string) $f->nextDiff($v);
            case Field::TIME:
                $t = TimeCol::parse($v); // checked when the column form was chosen
                return (string) $f->nextDiff($t === null ? 0 : $t[1]);
        }
        return self::inline($v, $inWrap, false);
    }

    /**
     * @param list<Field> $fields
     * @param list<JsonObject> $maps
     * @param list<string>|null $keys
     */
    private static function encodeTable(string $lead, array $fields, array $maps, ?array $keys): ?string
    {
        foreach ($fields as $f) {
            $f->reset();
        }
        $b = $lead . self::headerSpecs($fields);
        foreach ($maps as $i => $m) {
            $b .= "\n";
            $mark = strlen($b);
            $started = false;
            if ($keys !== null) {
                $b .= Text::writeRawString($keys[$i], false);
                $started = true;
            }
            self::writeFields($b, $fields, $m, $started, false);
            if (strlen($b) === $mark) {
                return null; // a blank row would be ambiguous, as in Java
            }
        }
        return $b;
    }

    /** @param array<array<mixed>> $rows */
    private static function encodeMatrix(array $rows): ?string
    {
        // Every row non-empty and scalar only, or the matrix form would lose data.
        foreach ($rows as $row) {
            if ($row === []) {
                return null;
            }
            foreach ($row as $x) {
                if (is_array($x) || $x instanceof JsonObject) {
                    return null;
                }
            }
        }
        $b = '@[]';
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $x) {
                $cells[] = self::inline($x, false, false);
            }
            $b .= "\n" . implode(',', $cells);
        }
        return $b;
    }

    private function encodeWith(mixed $v): ?string
    {
        if (is_array($v)) {
            if ($v === []) {
                return null;
            }
            $maps = self::allObjects($v);
            if ($maps !== null) {
                $fields = $this->buildFields($maps);
                if ($fields === null || self::cellCount($fields) === 0) {
                    return null;
                }
                return self::encodeTable('@', $fields, $maps, null);
            }
            if (count($v) >= 2) {
                foreach ($v as $e) {
                    if (!is_array($e)) {
                        return null;
                    }
                }
                return self::encodeMatrix($v);
            }
            return null;
        }
        if ($v instanceof JsonObject) {
            if (count($v) === 0) {
                return null;
            }
            if (count($v) >= 2) {
                $maps = self::allObjects($v->values());
                if ($maps !== null) {
                    $fields = $this->buildFields($maps);
                    if ($fields !== null && self::cellCount($fields) > 0) {
                        return self::encodeTable('@{}', $fields, $maps, $v->keys());
                    }
                }
            }
            $one = [$v];
            $fields = $this->buildFields($one);
            if ($fields === null || self::cellCount($fields) === 0) {
                return null;
            }
            return self::encodeTable('@=', $fields, $one, null);
        }
        return null;
    }
}

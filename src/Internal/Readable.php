<?php

declare(strict_types=1);

namespace JDogo\Internal;

use JDogo\BigInt;
use JDogo\JsonObject;

/**
 * The readable encoder (Java DocCodec.encodeLegibleKeys, Python encode_readable, TypeScript
 * encodeReadable): full key names and values, no differences, dictionaries or ditto marks. Columns may
 * still hoist a shared prefix or suffix, and wide sparse rows use '@:' record lines (spec 2.3 rule 3.2).
 *
 * @internal
 */
final class Readable
{
    private const SPARSE_MIN_COLUMNS = 8;
    private const SPARSE_MAX_FILL = 0.5;
    private const PROMPT_MISSING_SHARE = 0.2;
    private const PROMPT_HYBRID_MAX_GROWTH = 1.5;
    private const UNIFORM_SAMPLE_ROWS = 64;

    private const ISO_DATE_TIME = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}(T[0-9]{2}:[0-9]{2}(:[0-9]{2}(\.[0-9]+)?)?(Z|[+-][0-9]{2}:[0-9]{2})?)?\z/';
    private const HYBRID_NAME = '/^[A-Za-z_][A-Za-z0-9_.\-]*\z/';
    public const NUMBER_TOKEN = '/^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?\z/';

    private bool $sawNested = false;

    private function __construct(private bool $nest, private string $question)
    {
    }

    public static function encode(mixed $v, string $question, bool $denseSparse): string
    {
        $nested = new self(true, $question);
        $res = $nested->with($v);
        if ($res === null || $nested->sawNested) {
            $flat = (new self(false, $question))->with($v);
            if ($flat !== null && ($res === null || Text::len16($flat) <= Text::len16($res))) {
                $res = $flat;
            }
        }
        $rows = is_array($v) ? Encoder::allObjects($v) : null;
        if ($rows !== null && count($rows) >= 2 && ($res === null || (!$denseSparse && $res[0] === '@' && self::isWideSparse($rows)))) {
            $hybrid = self::encodeHybrid($rows);
            if ($hybrid !== null) {
                return $hybrid;
            }
        }
        if (!$denseSparse && $res !== null && $res[0] === '@' && !str_starts_with($res, '@:') && $rows !== null && self::hasMissingColumn($rows)) {
            $hybrid = self::encodeHybrid($rows);
            if ($hybrid !== null && Text::len16($hybrid) <= self::PROMPT_HYBRID_MAX_GROWTH * Text::len16($res)) {
                return $hybrid;
            }
        }
        return $res ?? self::inline($v, false, true);
    }

    // ------------------------------------------------------------------ values

    public static function inline(mixed $v, bool $inWrap, bool $top): string
    {
        if (is_float($v)) {
            return Number::javaDouble($v);
        }
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $e) {
                $parts[] = self::inline($e, $inWrap, false);
            }
            return '[' . implode(',', $parts) . ']';
        }
        if ($v instanceof JsonObject) {
            $parts = [];
            foreach ($v->toArray() as $k => $e) {
                $parts[] = Text::writeKey((string) $k) . ':' . self::inline($e, $inWrap, false);
            }
            return '{' . implode(',', $parts) . '}';
        }
        return Encoder::inline($v, $inWrap, $top); // null, booleans, integers and strings as in compact documents
    }

    /** A value's type as Jackson would parse it, so equality follows Java's Objects.equals. */
    private static function javaType(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_bool($v) => 'bool',
            is_int($v), $v instanceof BigInt => 'int',
            is_float($v) => 'float',
            is_string($v) => 'str',
            is_array($v) => 'list',
            default => 'map',
        };
    }

    /**
     * java.util.Objects.equals for parsed JSON: 1 and 1.0 differ, NaN equals NaN, 0.0 and -0.0 differ,
     * and objects compare by keys regardless of order.
     */
    private static function javaEquals(mixed $a, mixed $b): bool
    {
        if (self::javaType($a) !== self::javaType($b)) {
            return false;
        }
        if (is_float($a)) {
            if (is_nan($a)) {
                return is_nan($b);
            }
            return $a === $b && Number::signbit($a) === Number::signbit($b);
        }
        if (is_int($a) || $a instanceof BigInt) {
            return Value::compareNumbers($a, $b) === 0;
        }
        if (is_array($a)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $x) {
                if (!self::javaEquals($x, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof JsonObject) {
            if (count($a) !== count($b)) {
                return false;
            }
            $bv = $b->toArray();
            foreach ($a->toArray() as $k => $x) {
                if (!array_key_exists($k, $bv) || !self::javaEquals($x, $bv[$k])) {
                    return false;
                }
            }
            return true;
        }
        return $a === $b;
    }

    // ------------------------------------------------------------------ shape

    /**
     * The column order and whether every row has exactly those keys in that order; null when rows disagree.
     *
     * @param list<JsonObject> $maps
     * @return array{list<string>, bool}|null
     */
    private static function keyShape(array $maps): ?array
    {
        if ($maps === []) {
            return [[], true];
        }
        $first = array_keys($maps[0]->toArray());
        $uniform = true;
        foreach ($maps as $m) {
            if (array_keys($m->toArray()) !== $first) {
                $uniform = false;
                break;
            }
        }
        if ($uniform) {
            return [array_map('strval', $first), true];
        }
        $keys = Encoder::columnOrder($maps);
        return $keys === null ? null : [$keys, false];
    }

    /**
     * @param list<JsonObject> $maps
     * @return list<Field>|null
     */
    private function fields(array $maps): ?array
    {
        $shape = self::keyShape($maps);
        if ($shape === null) {
            return null;
        }
        return $this->fieldsShape($maps, $shape[0], $shape[1]);
    }

    /**
     * @param list<JsonObject> $maps
     * @param list<string> $keys
     * @return list<Field>|null
     */
    private function fieldsShape(array $maps, array $keys, bool $uniform): ?array
    {
        if ($keys === []) {
            return null;
        }
        $n = count($maps);
        $rows = $maps;
        if ($uniform && $n > self::UNIFORM_SAMPLE_ROWS) {
            $rows = array_slice($maps, 0, self::UNIFORM_SAMPLE_ROWS); // column forms from a sample, then checked
        }
        $out = [];
        foreach ($keys as $i => $k) {
            $col = [];
            $absent = [];
            foreach ($rows as $m) {
                $row = $m->toArray();
                $has = array_key_exists($k, $row);
                $col[] = $has ? $row[$k] : null;
                $absent[] = !$has;
            }
            $f = $this->field($k, $col, $absent, $i === 0);
            for ($r = count($rows); $r < $n; $r++) {
                $v = $maps[$r]->get($k);
                if ($f->kind === Field::CONST && !self::javaEquals($f->constVal, $v)) {
                    $f->kind = Field::ANY;
                    $f->constVal = null;
                    break;
                }
                if ($f->kind === Field::AFFIX && (!is_string($v) || !str_starts_with($v, $f->prefix) || !str_ends_with($v, $f->suffix))) {
                    $f->kind = Field::ANY;
                    $f->prefix = '';
                    $f->suffix = '';
                    break;
                }
            }
            $out[] = $f;
        }
        Encoder::collapseGuard($out, $keys, $maps, false);
        return $out;
    }

    /**
     * @param list<mixed> $vals
     * @param list<bool> $absent
     */
    private function field(string $name, array $vals, array $absent, bool $isFirst): Field
    {
        $hasAbsent = false;
        $complex = false;
        $seen = false;
        $hasNull = false;
        $present = [];
        $nonNull = [];
        foreach ($vals as $i => $v) {
            if ($absent[$i]) {
                $hasAbsent = true;
                continue;
            }
            if ($v === null) {
                $hasNull = true;
            } elseif (!$seen) {
                $seen = true;
                $complex = is_array($v) || $v instanceof JsonObject;
            }
            $present[] = $v;
            if ($v !== null) {
                $nonNull[] = $v;
            }
        }
        $f = new Field($name);
        if (!$complex && $this->nest) {
            if (!$hasAbsent && count($vals) >= 2) {
                $this->optimize($f, $vals, $isFirst);
            }
            return $f;
        }
        if ($this->nest && $nonNull !== []) {
            $objs = Encoder::allObjects($nonNull);
            if ($objs !== null) {
                $sub = $this->fields($objs);
                if ($sub !== null && $sub !== []) {
                    $f->kind = Field::OBJ;
                    $f->sub = $sub;
                    $f->wrapped = $hasAbsent || $hasNull;
                    $this->sawNested = true;
                    return $f;
                }
            } else {
                $items = self::objectItems($nonNull);
                if ($items !== null && $items[0] !== []) {
                    $sub = $this->fields($items[0]);
                    if ($sub !== null && $sub !== []) {
                        $f->kind = Field::ARR;
                        $f->sub = $sub;
                        $f->wrapped = $items[1] || Encoder::cellCount($sub) <= 1;
                        $this->sawNested = true;
                        return $f;
                    }
                }
            }
        }
        if (!$hasAbsent && count($present) >= 2) {
            $this->optimize($f, $present, $isFirst);
        }
        return $f;
    }

    /**
     * The objects of lists whose items are all objects or null, and whether a null item was seen.
     *
     * @param list<mixed> $vals
     * @return array{list<JsonObject>, bool}|null
     */
    private static function objectItems(array $vals): ?array
    {
        $items = [];
        $nullItem = false;
        foreach ($vals as $v) {
            if (!is_array($v)) {
                return null;
            }
            foreach ($v as $e) {
                if ($e === null) {
                    $nullItem = true;
                } elseif ($e instanceof JsonObject) {
                    $items[] = $e;
                } else {
                    return null;
                }
            }
        }
        return [$items, $nullItem];
    }

    // ------------------------------------------------------------------ prefixes and suffixes

    private static function tokens(string $s): int
    {
        return $s === '' ? 0 : max(1, Text::tokenEstimate($s));
    }

    private static function stringCost(string $s): int
    {
        if ($s === '') {
            return 1;
        }
        $cost = self::tokens($s);
        if (Text::needsQuoteRaw($s, false)) {
            $cost += 2;
        }
        return $cost;
    }

    /** @param list<string> $vals */
    private static function isIdentifierColumn(string $name, array $vals, bool $isFirst): bool
    {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if (in_array($lower, ['id', 'key', 'uuid', 'ref', 'sku'], true)) {
            return true;
        }
        foreach (['_id', '_key', '_uuid', '_ref'] as $sfx) {
            if (str_ends_with($lower, $sfx)) {
                return true;
            }
        }
        if (!$isFirst || $vals === []) {
            return false;
        }
        $seen = [];
        foreach ($vals as $v) {
            if (isset($seen[$v])) {
                return false;
            }
            $seen[$v] = true;
        }
        return true;
    }

    /** Java's Character.isLetterOrDigit on one UTF-16 unit: false outside the BMP. */
    private static function letterOrDigit(int $c): bool
    {
        return $c <= 0xFFFF && (Text::isLetter16($c) || Text::isDigit16($c));
    }

    /** The code point that ends just before byte $at (valid UTF-8). */
    private static function lastCharBefore(string $s, int $at): int
    {
        $i = $at - 1;
        while ($i > 0 && (ord($s[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        return Text::decodeChar(substr($s, $i, $at - $i));
    }

    /**
     * Whether the question quotes one of the values as a whole word; such columns stay verbatim so a
     * model can match them.
     *
     * @param list<string> $vals
     */
    private static function quotedByQuestion(array $vals, string $question): bool
    {
        if ($question === '') {
            return false;
        }
        $seen = [];
        $ql = strlen($question);
        foreach ($vals as $s) {
            if (isset($seen[$s]) || Text::len16($s) < 2) {
                continue;
            }
            $seen[$s] = true;
            $from = 0;
            while ($from <= $ql) {
                $at = strpos($question, $s, $from);
                if ($at === false) {
                    break;
                }
                $end = $at + strlen($s);
                $leftOK = $at === 0 || !self::letterOrDigit(self::lastCharBefore($question, $at));
                $rightOK = $end === $ql || !self::letterOrDigit(Text::decodeChar(substr($question, $end, 4)));
                if ($leftOK && $rightOK) {
                    return true;
                }
                $b = ord($question[$at]);
                $from = $at + ($b < 0x80 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4)));
            }
            if (count($seen) > 2000) {
                break;
            }
        }
        return false;
    }

    private static function isBareNumber(string $s): bool
    {
        return preg_match('/^[0-9.+\-]*[0-9][0-9.+\-]*\z/', $s) === 1;
    }

    /**
     * Whether removing the affixes leaves a bare number in at least half the values. Models then read
     * the column as numbers, so the affix is not hoisted.
     *
     * @param list<string> $vals
     */
    private static function strippingLeavesBareNumbers(array $vals, string $pfx, string $sfx): bool
    {
        $numeric = 0;
        $need = Text::len16($pfx) + Text::len16($sfx);
        $lp = strlen($pfx);
        $ls = strlen($sfx);
        foreach ($vals as $s) {
            if (Text::len16($s) >= $need && self::isBareNumber(substr($s, $lp, strlen($s) - $lp - $ls))) {
                $numeric++;
            }
        }
        return $vals !== [] && $numeric * 2 >= count($vals);
    }

    /** @param list<mixed> $vals */
    private function optimize(Field $f, array $vals, bool $isFirst): void
    {
        $f->trimIntegral = true;
        $first = $vals[0];
        $allSame = true;
        $n = count($vals);
        for ($i = 1; $i < $n; $i++) {
            if (!self::javaEquals($first, $vals[$i])) {
                $allSame = false;
                break;
            }
        }
        if ($allSame) {
            $f->kind = Field::CONST;
            $f->constVal = $first;
            return;
        }
        foreach ($vals as $v) {
            if (!is_string($v)) {
                return;
            }
        }
        /** @var list<string> $strs */
        $strs = $vals;
        if ($n < 3 || self::isIdentifierColumn($f->name, $strs, $isFirst) || self::quotedByQuestion($strs, $this->question) || self::allIsoDates($strs)) {
            return;
        }
        $pfx = Text::snapPrefix($strs);
        $sfx = Text::snapSuffix($strs, Text::len16($pfx));
        if (($pfx !== '' || $sfx !== '') && self::strippingLeavesBareNumbers($strs, $pfx, $sfx)) {
            if ($sfx !== '' && !self::strippingLeavesBareNumbers($strs, '', $sfx)) {
                $pfx = '';
            } elseif ($pfx !== '' && $sfx !== '' && !self::strippingLeavesBareNumbers($strs, $pfx, '')) {
                $sfx = '';
            } else {
                $pfx = '';
                $sfx = '';
            }
        }
        if (Text::len16($pfx) < 2 && Text::len16($sfx) < 2) {
            return;
        }
        $plain = 0;
        $cost = 0;
        if ($pfx !== '') {
            $cost += self::tokens(Text::writeAffix($pfx)) + 1;
        }
        if ($sfx !== '') {
            $cost += self::tokens(Text::writeAffix($sfx)) + 1;
        }
        $lp = strlen($pfx);
        $ls = strlen($sfx);
        foreach ($strs as $s) {
            $plain += self::stringCost($s);
            $cost += self::stringCost(substr($s, $lp, strlen($s) - $lp - $ls));
        }
        if ($cost < $plain * 0.95) {
            $f->kind = Field::AFFIX;
            $f->prefix = $pfx;
            $f->suffix = $sfx;
        }
    }

    /**
     * Dates and timestamps stay whole, so a model can compare them with the times a question names
     * (spec 2.3 rule 3.1).
     *
     * @param list<string> $strs
     */
    private static function allIsoDates(array $strs): bool
    {
        foreach ($strs as $s) {
            if (preg_match(self::ISO_DATE_TIME, $s) !== 1) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ writers

    /** @param list<Field> $fields */
    private static function specs(array $fields): string
    {
        $parts = [];
        foreach ($fields as $f) {
            $s = Text::writeKey($f->name);
            switch ($f->kind) {
                case Field::OBJ:
                case Field::ARR:
                    $s .= ($f->kind === Field::ARR ? '[]' : '') . ($f->wrapped ? '?{' : '{') . self::specs($f->sub) . '}';
                    break;
                case Field::CONST:
                    $s .= '=' . self::inline($f->constVal, false, false);
                    break;
                case Field::AFFIX:
                    if ($f->prefix !== '') {
                        $s .= '^' . Text::writeAffix($f->prefix);
                    }
                    if ($f->suffix !== '') {
                        $s .= '$' . Text::writeAffix($f->suffix);
                    }
                    break;
            }
            $parts[] = $s;
        }
        return implode(',', $parts);
    }

    private static function leaf(Field $f, mixed $v, bool $inWrap): string
    {
        if ($f->kind === Field::AFFIX) {
            if (!is_string($v)) {
                return '~';
            }
            $lp = strlen($f->prefix);
            $ls = strlen($f->suffix);
            if ($lp + $ls > strlen($v)) {
                return Text::writeRawString($v, $inWrap);
            }
            $mid = substr($v, $lp, strlen($v) - $lp - $ls);
            if ($mid !== '' && ($mid[0] === '~' || $mid[0] === '^')) {
                return Text::quote($mid); // spec 7.2: readers take a leading '~' as null and a lone '^' as a ditto
            }
            return Text::writeRawString($mid, $inWrap);
        }
        if (is_float($v) && $f->trimIntegral && Number::wholeUnder1e15($v) && !($v == 0 && Number::signbit($v))) {
            return (string) (int) $v;
        }
        return self::inline($v, $inWrap, false);
    }

    /** @param list<Field> $fields */
    private static function writeFields(string &$b, array $fields, ?JsonObject $m, bool $started, bool $inWrap): bool
    {
        $row = $m === null ? [] : $m->toArray();
        foreach ($fields as $f) {
            if ($f->kind === Field::CONST) {
                continue;
            }
            $present = array_key_exists($f->name, $row);
            $v = $present ? $row[$f->name] : null;
            if ($f->kind === Field::OBJ && !$f->wrapped) {
                $started = self::writeFields($b, $f->sub, $v instanceof JsonObject ? $v : null, $started, $inWrap);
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
                    self::writeFields($b, $f->sub, $v, false, true);
                    $b .= ')';
                    break;
                case Field::ARR:
                    if ($v === null) {
                        $b .= '~';
                        break;
                    }
                    $b .= '[';
                    foreach ($v as $i => $e) {
                        if ($i > 0) {
                            $b .= ';';
                        }
                        if (!$f->wrapped) {
                            self::writeFields($b, $f->sub, $e instanceof JsonObject ? $e : null, false, $inWrap);
                        } elseif ($e === null) {
                            $b .= '~';
                        } else {
                            $b .= '(';
                            self::writeFields($b, $f->sub, $e, false, true);
                            $b .= ')';
                        }
                    }
                    $b .= ']';
                    break;
                default:
                    $b .= self::leaf($f, $v, $inWrap);
            }
        }
        return $started;
    }

    /**
     * @param list<Field> $fields
     * @param list<JsonObject> $rows
     * @param list<string>|null $keys
     */
    private static function table(string $lead, array $fields, array $rows, ?array $keys, bool $uniform): ?string
    {
        $b = $lead . self::specs($fields);
        $flat = true;
        foreach ($fields as $f) {
            if ($f->kind === Field::OBJ || $f->kind === Field::ARR) {
                $flat = false;
            }
        }
        if ($flat && $keys === null && $uniform) {
            foreach ($rows as $m) {
                $cells = [];
                foreach ($fields as $f) {
                    if ($f->kind !== Field::CONST) {
                        $cells[] = self::leaf($f, $m->get($f->name), false);
                    }
                }
                $b .= "\n" . implode(',', $cells);
            }
            return $b;
        }
        foreach ($rows as $r => $m) {
            $b .= "\n";
            $mark = strlen($b);
            $started = false;
            if ($keys !== null) {
                $b .= Text::writeRawString($keys[$r], false);
                $started = true;
            }
            self::writeFields($b, $fields, $m, $started, false);
            if (strlen($b) === $mark) {
                return null;
            }
        }
        return $b;
    }

    /** @param array<array<mixed>> $rows */
    private static function matrix(array $rows): ?string
    {
        $b = '@[]';
        foreach ($rows as $row) {
            if ($row === []) {
                return null;
            }
            $cells = [];
            foreach ($row as $x) {
                if (is_array($x) || $x instanceof JsonObject) {
                    return null;
                }
                $cells[] = self::inline($x, false, false);
            }
            $b .= "\n" . implode(',', $cells);
        }
        return $b;
    }

    private function with(mixed $v): ?string
    {
        if (is_array($v)) {
            if ($v === []) {
                return null;
            }
            $maps = Encoder::allObjects($v);
            if ($maps !== null) {
                $shape = self::keyShape($maps);
                if ($shape === null || $shape[0] === []) {
                    return null;
                }
                $fields = $this->fieldsShape($maps, $shape[0], $shape[1]);
                if ($fields === null || Encoder::cellCount($fields) === 0) {
                    return null;
                }
                return self::table('@', $fields, $maps, null, $shape[1]);
            }
            if (count($v) >= 2) {
                foreach ($v as $e) {
                    if (!is_array($e)) {
                        return null;
                    }
                }
                return self::matrix($v);
            }
            return null;
        }
        if ($v instanceof JsonObject) {
            if (count($v) === 0) {
                return null;
            }
            if (count($v) >= 2) {
                $maps = Encoder::allObjects($v->values());
                if ($maps !== null) {
                    $shape = self::keyShape($maps);
                    if ($shape !== null && $shape[0] !== []) {
                        $fields = $this->fieldsShape($maps, $shape[0], $shape[1]);
                        if ($fields !== null && Encoder::cellCount($fields) > 0) {
                            return self::table('@{}', $fields, $maps, $v->keys(), $shape[1]);
                        }
                    }
                }
            }
            $one = [$v];
            $shape = self::keyShape($one);
            if ($shape === null || $shape[0] === []) {
                return null;
            }
            $fields = $this->fieldsShape($one, $shape[0], $shape[1]);
            if ($fields === null || Encoder::cellCount($fields) === 0) {
                return null;
            }
            return self::table('@=', $fields, $one, null, $shape[1]);
        }
        return null;
    }

    // ------------------------------------------------------------------ record lines ('@:')

    private static function isHybridScalar(mixed $v): bool
    {
        return !is_array($v) && !$v instanceof JsonObject;
    }

    private static function hybridScalar(mixed $v): string
    {
        if ($v === null) {
            return '~';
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
            if (is_nan($v) || is_infinite($v)) {
                return 'null';
            }
            if (Number::wholeUnder1e15($v)) {
                return (string) (int) $v;
            }
            return Number::javaDouble($v); // spec 7.4: '0.5', '-0.25', with the leading zero
        }
        /** @var string $v */
        $bare = $v !== '' && $v !== '~' && $v !== 'true' && $v !== 'false' && preg_match(self::NUMBER_TOKEN, $v) !== 1
            && $v[0] !== '{' && $v[0] !== '[' && preg_match('/[\x00-\x20,="\\\\]/', $v) !== 1;
        return $bare ? $v : Text::quote($v);
    }

    /**
     * A list of objects whose union of keys is wide (8 or more) and mostly (over 50%) absent.
     *
     * @param list<JsonObject> $rows
     */
    private static function isWideSparse(array $rows): bool
    {
        if (count($rows) < 2) {
            return false;
        }
        $keys = [];
        $present = 0;
        foreach ($rows as $r) {
            foreach ($r->toArray() as $k => $_) {
                $keys[$k] = true;
            }
            $present += count($r);
        }
        if (count($keys) < self::SPARSE_MIN_COLUMNS) {
            return false;
        }
        return $present < self::SPARSE_MAX_FILL * count($keys) * count($rows);
    }

    /**
     * 5 or more objects, 3 or more field names, one missing from at least 20% of the rows.
     *
     * @param list<JsonObject> $rows
     */
    private static function hasMissingColumn(array $rows): bool
    {
        if (count($rows) < 5) {
            return false;
        }
        $counts = [];
        foreach ($rows as $r) {
            foreach ($r->toArray() as $k => $_) {
                $counts[$k] = ($counts[$k] ?? 0) + 1;
            }
        }
        if (count($counts) < 3) {
            return false;
        }
        foreach ($counts as $c) {
            if (count($rows) - $c >= self::PROMPT_MISSING_SHARE * count($rows)) {
                return true;
            }
        }
        return false;
    }

    /**
     * '@:' and the leading fields every row has, then one row per line: those as CSV, every other field
     * as ' name=value'.
     *
     * @param list<JsonObject> $rows
     */
    private static function encodeHybrid(array $rows): ?string
    {
        /** @var list<string>|null $dense */
        $dense = null;
        foreach ($rows as $m) {
            $prefix = [];
            foreach ($m->toArray() as $k => $v) {
                $k = (string) $k;
                if (preg_match(self::HYBRID_NAME, $k) !== 1) {
                    return null;
                }
                if ($dense !== null && count($prefix) >= count($dense)) {
                    continue;
                }
                if ($dense !== null && $dense[count($prefix)] !== $k) {
                    break;
                }
                if (!self::isHybridScalar($v)) {
                    break;
                }
                $prefix[] = $k;
            }
            if ($dense === null) {
                $dense = $prefix;
            } elseif (count($prefix) < count($dense)) {
                $dense = array_slice($dense, 0, count($prefix));
            }
        }
        $dense ??= [];
        foreach ($rows as $m) {
            if ($dense === [] && count($m) === 0) {
                return null;
            }
            foreach ($m->toArray() as $k => $_) {
                if (preg_match(self::HYBRID_NAME, (string) $k) !== 1) {
                    return null;
                }
            }
        }
        $nd = count($dense);
        $b = '@:' . implode(',', $dense);
        foreach ($rows as $m) {
            $b .= "\n";
            $i = 0;
            foreach ($m->toArray() as $k => $val) {
                if ($i < $nd) {
                    if ($i > 0) {
                        $b .= ',';
                    }
                    $b .= self::hybridScalar($val);
                    $i++;
                    continue;
                }
                if ($i > 0) {
                    $b .= ' ';
                }
                $b .= $k . '=' . (self::isHybridScalar($val) ? self::hybridScalar($val) : self::inline($val, false, false));
                $i++;
            }
        }
        return $b;
    }
}

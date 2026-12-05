<?php

declare(strict_types=1);

namespace JDogo\Internal;

use JDogo\JDogo;
use JDogo\JsonObject;
use JDogo\LimitError;
use JDogo\SyntaxError;

/**
 * The document reader (spec 2.3). Every failure is a SyntaxError or LimitError; it never invents a
 * value such as a null for a missing cell.
 *
 * @internal
 */
final class Decoder
{
    private const NOT_VALUE = ",\n\r]};";
    private const NOT_VALUE_WRAP = ",\n\r]});";

    private static ?\stdClass $absentMarker = null;
    private \stdClass $absent;

    private string $s;
    private int $p = 0;
    private int $n;
    private int $depth = 0;

    private int $expansion = 0;

    private function __construct(
        string $s,
        private int $maxDepth,
        private int $maxCollection,
        private int $maxExpansion = JDogo::MAX_EXPANSION,
    ) {
        $this->s = $s;
        $this->n = strlen($s);
        $this->absent = self::$absentMarker ??= new \stdClass(); // a cell or value that is not there (not null)
    }

    /** Counts a copied value (spec 2.3.2 rule 8.1) and fails past the expansion limit (rule 8.2). */
    private function copyCost(int $size): void
    {
        $this->expansion += $size;
        if ($this->expansion > $this->maxExpansion) {
            throw new LimitError(sprintf(
                "Maximum expansion exceeded: more than %d characters copied by constants, dictionaries, prefixes, suffixes and '^' cells",
                $this->maxExpansion,
            ));
        }
    }

    /** The byte length of s[start, end) without the spaces and tabs at its end (rule 8.1: text as written). */
    private function writtenSize(int $start, int $end): int
    {
        while ($end > $start && ($this->s[$end - 1] === ' ' || $this->s[$end - 1] === "\t")) {
            $end--;
        }
        return $end - $start;
    }

    public static function decode(string $text, int $maxDepth, int $maxCollection, int $maxExpansion = JDogo::MAX_EXPANSION): mixed
    {
        $text = Text::valid($text);
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3); // a byte-order mark is not part of the document
        }
        $s = rtrim($text, "\r\n");
        if (trim($s, " \t\r\n") === '') {
            return null; // empty or whitespace-only text reads as null
        }
        $c = new self($s, $maxDepth, $maxCollection, $maxExpansion);
        $lead = strspn($s, " \t\r\n");
        if ($s[$lead] !== '@') {
            $v = $c->parseValue(false, true);
            if ($v === $c->absent) {
                $c->fail('empty value');
            }
            if ($c->p < $c->n) {
                $c->fail('unexpected trailing data');
            }
            return $v;
        }
        return $c->document();
    }

    private function document(): mixed
    {
        $s = $this->s;
        $this->p = 1;
        if (str_starts_with($s, '@:')) {
            return $this->hybrid();
        }
        if (str_starts_with($s, '@[]')) {
            return $this->matrix();
        }
        if (str_starts_with($s, '@=')) {
            $this->p = 2;
            $fields = $this->parseSpecs();
            if ($this->p >= $this->n) {
                $this->fail("a single-object document ('@=') needs its row"); // '{}' is written inline
            }
            $this->expect("\n");
            $obj = new JsonObject();
            $started = false;
            $this->parseFields($fields, $obj, $started, false);
            if ($this->p < $this->n) {
                $this->fail('unexpected trailing data'); // nothing may follow the one row
            }
            return $obj;
        }
        if (str_starts_with($s, '@{}')) {
            $this->p = 3;
            $fields = $this->parseSpecs();
            $out = new JsonObject();
            while ($this->p < $this->n) {
                $this->expect("\n");
                $this->checkSize(count($out));
                $this->skipWS(false);
                $key = $this->at('"') ? $this->parseQuoted() : $this->parseValueToken(false); // ':' is text
                $row = new JsonObject();
                $started = true;
                $this->parseFields($fields, $row, $started, false);
                $out->set($key, $row);
            }
            return $out;
        }
        $fields = $this->parseSpecs();
        $rows = [];
        while ($this->p < $this->n) {
            $this->expect("\n");
            $this->checkSize(count($rows));
            $row = new JsonObject();
            $started = false;
            $this->parseFields($fields, $row, $started, false);
            $rows[] = $row;
        }
        return $rows;
    }

    // ------------------------------------------------------------------ cursor

    private function fail(string $msg): never
    {
        throw new SyntaxError($this->p, $msg);
    }

    private function at(string $ch): bool
    {
        return $this->p < $this->n && $this->s[$this->p] === $ch;
    }

    private function expect(string $ch): void
    {
        if ($ch === "\n" && $this->at("\r") && $this->p + 1 < $this->n && $this->s[$this->p + 1] === "\n") {
            $this->p++; // Windows line endings, as Java accepts them
        }
        if (!$this->at($ch)) {
            $this->fail("expected '" . ($ch === "\n" ? '\n' : $ch) . "'");
        }
        $this->p++;
    }

    private function enter(): void
    {
        if (++$this->depth > $this->maxDepth) {
            throw new LimitError(sprintf('Maximum deserialization depth exceeded: %d > %d', $this->depth, $this->maxDepth));
        }
    }

    private function checkSize(int $n): void
    {
        if ($n >= $this->maxCollection) {
            throw new LimitError('Maximum collection size exceeded');
        }
    }

    /** Skips spaces and tabs, and line breaks too when $newlines (inside brackets), as JSON does. */
    private function skipWS(bool $newlines): void
    {
        $this->p += strspn($this->s, $newlines ? " \t\n\r" : " \t", $this->p);
    }

    // ------------------------------------------------------------------ tokens

    private function parseQuoted(): string
    {
        $this->expect('"');
        $out = '';
        while (true) {
            $len = strcspn($this->s, '"\\', $this->p);
            $out .= substr($this->s, $this->p, $len); // raw control characters are allowed, as in Java
            $this->p += $len;
            if ($this->p >= $this->n) {
                $this->fail('unterminated quoted string');
            }
            $ch = $this->s[$this->p++];
            if ($ch === '"') {
                return $out;
            }
            if ($this->p >= $this->n) {
                $this->fail('unterminated string escape');
            }
            $esc = $this->s[$this->p++];
            switch ($esc) {
                case '"':
                case '\\':
                case '/':
                    $out .= $esc;
                    break;
                case 'b':
                    $out .= "\x08";
                    break;
                case 'f':
                    $out .= "\x0C";
                    break;
                case 'n':
                    $out .= "\n";
                    break;
                case 'r':
                    $out .= "\r";
                    break;
                case 't':
                    $out .= "\t";
                    break;
                case 'u':
                    $out .= Text::chr($this->unicodeEscape());
                    break;
                default:
                    $this->fail('invalid escape \\' . $esc); // only JSON escapes, as Java and Python
            }
        }
    }

    /** The 4 hex digits after '\u', joining a surrogate pair. A lone surrogate becomes U+FFFD. */
    private function unicodeEscape(): int
    {
        $r = $this->hex4();
        if ($r >= 0xD800 && $r < 0xDC00 && substr($this->s, $this->p, 2) === '\\u') {
            $save = $this->p;
            $this->p += 2;
            $lo = $this->hex4();
            if ($lo >= 0xDC00 && $lo <= 0xDFFF) {
                return 0x10000 + (($r - 0xD800) << 10) + ($lo - 0xDC00);
            }
            $this->p = $save;
        }
        return ($r >= 0xD800 && $r <= 0xDFFF) ? 0xFFFD : $r;
    }

    private function hex4(): int
    {
        $h = substr($this->s, $this->p, 4);
        if (preg_match('/^[0-9a-fA-F]{4}\z/', $h) !== 1) {
            $this->fail('invalid unicode escape');
        }
        $this->p += 4;
        return (int) hexdec($h);
    }

    private static function trimSpaceTab(string $s): string
    {
        return rtrim($s, " \t");
    }

    /** Reads up to a structural character (a dictionary index or difference cell). */
    private function parseToken(bool $inWrap): string
    {
        $len = strcspn($this->s, $inWrap ? ",\n\r[]{}:;()" : ",\n\r[]{}:;", $this->p);
        $tok = substr($this->s, $this->p, $len);
        $this->p += $len;
        return self::trimSpaceTab($tok);
    }

    /**
     * Reads a bare value: it runs to the next ',', ']', '}', ';' or line end (and ')' inside a wrap), as
     * in Java; ':' and brackets inside it are text (timestamps, URLs).
     */
    private function parseValueToken(bool $inWrap): string
    {
        $len = strcspn($this->s, $inWrap ? self::NOT_VALUE_WRAP : self::NOT_VALUE, $this->p);
        $tok = substr($this->s, $this->p, $len);
        $this->p += $len;
        return rtrim($tok, " \t");
    }

    // ------------------------------------------------------------------ inline values

    /** One value with the whitespace around it skipped (line breaks too when $newlines). */
    private function parseValue(bool $inWrap, bool $newlines): mixed
    {
        $this->skipWS($newlines);
        $v = $this->parseValueRaw($inWrap);
        if ($v !== $this->absent) {
            $this->skipWS($newlines);
        }
        return $v;
    }

    private function parseValueRaw(bool $inWrap): mixed
    {
        if ($this->p >= $this->n) {
            return $this->absent;
        }
        $c = $this->s[$this->p];
        if (strpos($inWrap ? self::NOT_VALUE_WRAP : self::NOT_VALUE, $c) !== false) {
            return $this->absent;
        }
        switch ($c) {
            case '"':
                return $this->parseQuoted();
            case '[':
                return $this->parseList($inWrap);
            case '{':
                return $this->parseObject($inWrap);
        }
        return $this->scalar($this->parseValueToken($inWrap));
    }

    /** @return list<mixed> */
    private function parseList(bool $inWrap): array
    {
        $this->enter();
        $this->p++;
        $list = [];
        $this->skipWS(true);
        while ($this->p < $this->n && $this->s[$this->p] !== ']') {
            $this->checkSize(count($list));
            $v = $this->parseValueRaw($inWrap);
            if ($v === $this->absent) {
                $this->fail('empty array element'); // as Java: never invent a null
            }
            $list[] = $v;
            $this->skipWS(true);
            if ($this->at(';') || $this->at(',')) {
                $this->p++;
                $this->skipWS(true);
                if ($this->at(']')) {
                    $this->fail('empty array element'); // a trailing comma, as Java rejects it
                }
                continue;
            }
            break;
        }
        $this->expect(']');
        $this->depth--;
        return $list;
    }

    private function parseObject(bool $inWrap): JsonObject
    {
        $this->enter();
        $this->p++;
        $obj = new JsonObject();
        $this->skipWS(true);
        while ($this->p < $this->n && $this->s[$this->p] !== '}') {
            if ($this->s[$this->p] === '"') {
                $key = $this->parseQuoted();
                $this->skipWS(true);
            } else {
                $len = strcspn($this->s, ':', $this->p); // as Java: an unquoted key runs to the ':'
                $key = rtrim(substr($this->s, $this->p, $len), " \t\r\n");
                $this->p += $len;
            }
            $this->expect(':');
            $this->skipWS(true);
            $v = $this->parseValueRaw($inWrap);
            if ($v === $this->absent) {
                $this->fail('empty object value'); // as Java: never invent a null
            }
            $obj->set($key, $v);
            $this->skipWS(true);
            if ($this->at(',')) {
                $this->p++;
                $this->skipWS(true);
                if ($this->at('}')) {
                    $this->fail('trailing comma in object');
                }
                continue;
            }
            break;
        }
        $this->expect('}');
        $this->depth--;
        return $obj;
    }

    /**
     * A bare token: '~' and 'null' are null, 'true' and 'false' booleans, a number (spec 2.1 rule 5) an
     * int, BigInt or float, and anything else text.
     */
    private function scalar(string $tok): mixed
    {
        switch ($tok) {
            case '~':
            case 'null':
                return null;
            case 'true':
                return true;
            case 'false':
                return false;
        }
        if ($tok === '' || strpos('-.0123456789', $tok[0]) === false) {
            return $tok;
        }
        if (preg_match('/^-?[0-9]+\z/', $tok) === 1) {
            return strlen($tok) < 19 ? (int) $tok : Number::integer($tok);
        }
        if (Text::looksNumeric($tok)) {
            return $this->number($tok);
        }
        return $tok;
    }

    private function number(string $tok): mixed
    {
        $v = Number::parse($tok);
        if ($v === null) { // too large for a 64-bit float: an error, not Infinity (spec 2.1 rule 5.5)
            $this->fail('number out of range: ' . substr($tok, 0, 40));
        }
        return $v;
    }

    // ------------------------------------------------------------------ the header

    /** @return list<Field> */
    private function parseSpecs(): array
    {
        $this->enter();
        $fields = [];
        while (true) {
            $fields[] = $this->parseSpec();
            if (!$this->at(',')) {
                break;
            }
            $this->p++;
        }
        $this->depth--;
        return $fields;
    }

    private function parseSpec(): Field
    {
        $this->skipWS(false);
        if ($this->at('"')) {
            $name = $this->parseQuoted();
            $this->skipWS(false);
        } else {
            $len = strcspn($this->s, "{[?=@+^\$,}\n\r", $this->p);
            $name = self::trimSpaceTab(substr($this->s, $this->p, $len));
            $this->p += $len;
            if ($name === '') {
                $this->fail('expected a field name'); // an empty name is written as ""
            }
        }
        $f = new Field($name);
        if ($this->p >= $this->n) {
            return $f;
        }
        switch ($this->s[$this->p]) {
            case '{':
                $this->p++;
                $f->kind = Field::OBJ;
                $f->sub = $this->parseSpecs();
                $this->expect('}');
                break;
            case '?':
                $this->p++;
                $this->expect('{');
                $f->kind = Field::OBJ;
                $f->wrapped = true;
                $f->sub = $this->parseSpecs();
                $this->expect('}');
                break;
            case '[':
                $this->p++;
                $this->expect(']');
                if ($this->at('?')) {
                    $this->p++;
                    $f->wrapped = true;
                }
                $this->expect('{');
                $f->kind = Field::ARR;
                $f->sub = $this->parseSpecs();
                $this->expect('}');
                break;
            case '=':
                $this->p++;
                $this->p += strspn($this->s, " \t", $this->p);
                $start = $this->p;
                $v = $this->parseValueRaw(false);
                if ($v === $this->absent) {
                    $this->fail('empty constant');
                }
                $f->constSize = $this->writtenSize($start, $this->p);
                $this->p += strspn($this->s, " \t", $this->p);
                $f->kind = Field::CONST;
                $f->constVal = $v;
                break;
            case '@':
                $this->p++;
                $f->kind = Field::DICT;
                while (true) {
                    // Read like Java's readRaw: up to , ] } ; or the line end; ':' and brackets are text.
                    $start = $this->p;
                    $f->dict[] = $this->at('"') ? $this->parseQuoted() : $this->parseValueToken(false);
                    $f->dictSizes[] = $this->writtenSize($start, $this->p);
                    if (!$this->at(';')) {
                        break;
                    }
                    $this->p++;
                }
                break;
            case '^':
            case '$':
            case '+':
                $this->parseModifiers($f);
                break;
        }
        return $f;
    }

    /** Reads ^prefix, $suffix and + (differences) in any order, or '+t' / '+t3' alone. */
    private function parseModifiers(Field $f): void
    {
        while ($this->p < $this->n && strpos('^$+', $this->s[$this->p]) !== false) {
            $mod = $this->s[$this->p++];
            if ($mod === '+') {
                if ($this->at('t')) {
                    if ($f->kind === Field::AFFIX) {
                        $this->fail("'+t' cannot follow a prefix or suffix");
                    }
                    $this->p++;
                    $f->timeUnit = TimeCol::SECONDS;
                    if ($this->at('3')) {
                        $this->p++;
                        $f->timeUnit = TimeCol::MILLIS;
                    }
                    $f->kind = Field::TIME;
                    $f->delta = true;
                    if ($this->p < $this->n && strpos('^$+', $this->s[$this->p]) !== false) {
                        $this->fail("'+t' takes no other modifier");
                    }
                    return;
                }
                if ($f->kind !== Field::AFFIX) {
                    $f->kind = Field::DELTA;
                }
                $f->delta = true;
                continue;
            }
            $f->kind = Field::AFFIX;
            $affixStart = $this->p;
            if ($this->at('"')) {
                $val = $this->parseQuoted();
            } else {
                $len = strcspn($this->s, $mod === '^' ? "+,}\n\r;\$" : "+,}\n\r;^", $this->p);
                $val = self::trimSpaceTab(substr($this->s, $this->p, $len));
                $this->p += $len;
            }
            $f->affixSize += $this->writtenSize($affixStart, $this->p);
            if ($mod === '^') {
                $f->prefix = $val;
            } else {
                $f->suffix = $val;
            }
        }
    }

    // ------------------------------------------------------------------ rows

    private function atCellEnd(): bool
    {
        if ($this->p >= $this->n) {
            return true;
        }
        $c = $this->s[$this->p];
        return $c === ',' || $c === "\n" || $c === "\r";
    }

    /**
     * Reads one row's cells into $target; $started says whether a cell came before on this line.
     *
     * @param list<Field> $fields
     */
    private function parseFields(array $fields, JsonObject $target, bool &$started, bool $inWrap): void
    {
        foreach ($fields as $f) {
            if ($f->kind === Field::CONST) {
                $this->copyCost($f->constSize);
                $target->set($f->name, self::copy($f->constVal)); // each row gets its own copy
                continue;
            }
            if ($f->kind === Field::OBJ && !$f->wrapped) {
                // An unwrapped object writes no separator of its own: its fields are cells of this row.
                $sub = new JsonObject();
                $this->parseFields($f->sub, $sub, $started, $inWrap);
                $target->set($f->name, $sub);
                continue;
            }
            if ($started) {
                $this->p += strspn($this->s, " \t", $this->p);
                if ($this->p >= $this->n || $this->s[$this->p] !== ',') {
                    $this->expect(','); // every cell after the first needs its ',', so a cut-off row is an error
                }
                $this->p++;
            }
            $started = true;
            $this->p += strspn($this->s, " \t", $this->p);
            switch ($f->kind) {
                case Field::OBJ:
                    if ($this->atCellEnd()) {
                        break;
                    }
                    if ($this->s[$this->p] === '~') {
                        $this->p++;
                        $target->set($f->name, null);
                    } elseif ($this->s[$this->p] === '(') {
                        $this->p++;
                        $sub = new JsonObject();
                        $s = false;
                        $this->parseFields($f->sub, $sub, $s, true);
                        $this->expect(')');
                        $target->set($f->name, $sub);
                    }
                    break;
                case Field::ARR:
                    if ($this->atCellEnd()) {
                        break;
                    }
                    if ($this->s[$this->p] === '~') {
                        $this->p++;
                        $target->set($f->name, null);
                    } elseif ($this->s[$this->p] === '[') {
                        $this->p++;
                        $target->set($f->name, $this->parseItems($f, $inWrap));
                    }
                    break;
                default:
                    // An empty cell (field absent) ends at ',' or the line, or at ';' / ']' inside a list
                    // item and ')' inside a wrap.
                    if ($this->atCellEnd()) {
                        break;
                    }
                    $c = $this->s[$this->p];
                    if ($c === ';' || $c === ']' || ($inWrap && $c === ')')) {
                        break;
                    }
                    $v = $this->parseLeaf($f, $inWrap);
                    if ($v !== $this->absent) {
                        $target->set($f->name, $v);
                    }
            }
        }
        $this->skipWS(false);
    }

    /**
     * A list-of-objects cell after its '[': '[]' is empty; otherwise one item per ';'. A wrapped item is
     * '(...)' or '~'; an unwrapped item may be empty.
     *
     * @return list<mixed>
     */
    private function parseItems(Field $f, bool $inWrap): array
    {
        $list = [];
        if ($this->at(']')) {
            $this->p++;
            return $list;
        }
        while (true) {
            $this->checkSize(count($list));
            $s = false;
            if ($f->wrapped && $this->at('~')) {
                $this->p++;
                $list[] = null;
            } elseif ($f->wrapped) {
                $this->expect('(');
                $sub = new JsonObject();
                $this->parseFields($f->sub, $sub, $s, true);
                $this->expect(')');
                $list[] = $sub;
            } else {
                $sub = new JsonObject();
                $this->parseFields($f->sub, $sub, $s, $inWrap);
                $list[] = $sub;
            }
            if ($this->at(';')) {
                $this->p++;
                continue;
            }
            $this->expect(']');
            return $list;
        }
    }

    private function parseLeaf(Field $f, bool $inWrap): mixed
    {
        switch ($f->kind) {
            case Field::DICT:
                $tok = $this->parseToken($inWrap);
                if (preg_match('/^[0-9]+\z/', $tok) !== 1 || strlen($tok) > 18 || (int) $tok >= count($f->dict)) {
                    $this->fail('dictionary index out of range: ' . Value::jsonString($tok)); // an error, as in Java
                }
                $this->copyCost($f->dictSizes[(int) $tok]);
                return $f->dict[(int) $tok];
            case Field::AFFIX:
                if ($this->at('~')) {
                    $this->p++;
                    return null;
                }
                $this->copyCost($f->affixSize);
                if ($f->delta) {
                    return $f->prefix . $this->runningValue($f, $inWrap) . $f->suffix;
                }
                $mid = $this->at('"') ? $this->parseQuoted() : $this->parseValueToken($inWrap);
                return $f->prefix . $mid . $f->suffix;
            case Field::DELTA:
                return $this->runningValue($f, $inWrap);
            case Field::TIME:
                $cur = $this->deltaSum($f, $inWrap);
                $text = TimeCol::format($f->timeUnit, $cur);
                if ($text === null) {
                    $this->fail('timestamp out of range');
                }
                $f->prev = $cur;
                $f->hasPrev = true;
                return $text;
        }
        if (!$inWrap && $this->s[$this->p] === '^') {
            $q = $this->p + 1 + strspn($this->s, " \t", $this->p + 1);
            if ($q >= $this->n || strpos(",]};\n\r", $this->s[$q]) !== false) {
                $this->p++;
                $this->copyCost($f->prevSize);
                return self::copy($f->prevVal);
            }
        }
        $cellStart = $this->p;
        $v = $this->parseValueRaw($inWrap); // parseFields has skipped the spaces before the cell
        if ($v !== $this->absent) {
            $f->prevVal = $v;
            $f->prevSize = $this->writtenSize($cellStart, $this->p);
            $this->p += strspn($this->s, " \t", $this->p);
        }
        return $v;
    }

    /** Reads a difference cell and returns the new running value. */
    private function runningValue(Field $f, bool $inWrap): int
    {
        $cur = $this->deltaSum($f, $inWrap);
        $f->prev = $cur;
        $f->hasPrev = true;
        return $cur;
    }

    /**
     * Reads a difference ('-'? and ASCII digits, as Java reads it) and adds it to the running value;
     * outside 64 bits is an error.
     */
    private function deltaSum(Field $f, bool $inWrap): int
    {
        $tok = $this->parseToken($inWrap);
        if (preg_match('/^-?[0-9]+\z/', $tok) !== 1) {
            $this->fail('expected integer, got ' . Value::jsonString($tok));
        }
        $diff = Number::integer($tok);
        if (!is_int($diff)) {
            $this->fail('integer out of range');
        }
        if (!$f->hasPrev) {
            return $diff;
        }
        if (($diff > 0 && $f->prev > PHP_INT_MAX - $diff) || ($diff < 0 && $f->prev < PHP_INT_MIN - $diff)) {
            $this->fail('integer out of range');
        }
        return $f->prev + $diff;
    }

    /** Copies lists and objects, so rows never share a constant or ditto value. */
    private static function copy(mixed $v): mixed
    {
        if ($v instanceof JsonObject) {
            $out = new JsonObject();
            foreach ($v->toArray() as $k => $e) {
                $out->set($k, self::copy($e));
            }
            return $out;
        }
        if (is_array($v)) {
            return array_map([self::class, 'copy'], $v);
        }
        return $v;
    }

    // ------------------------------------------------------------------ record lines ('@:')

    private function hybridScalar(bool $denseCell): mixed
    {
        if ($this->p >= $this->n) {
            $this->fail('missing value');
        }
        $ch = $this->s[$this->p];
        if ($ch === '"') {
            return $this->parseQuoted();
        }
        if (!$denseCell && ($ch === '{' || $ch === '[')) {
            return $this->parseValueRaw(false); // spec 7.1: the space after the bracket starts the next field
        }
        $len = strcspn($this->s, $denseCell ? " \n," : " \n", $this->p);
        $tok = substr($this->s, $this->p, $len);
        $this->p += $len;
        switch ($tok) {
            case '':
                $this->fail('empty value');
                // no break
            case '~':
                return null;
            case 'true':
                return true;
            case 'false':
                return false;
        }
        if (preg_match(Readable::NUMBER_TOKEN, $tok) === 1) {
            return $this->number($tok);
        }
        return $tok;
    }

    /** @return list<JsonObject> */
    private function hybrid(): array
    {
        $this->p = 2;
        $dense = [];
        while ($this->p < $this->n && $this->s[$this->p] !== "\n") {
            $len = strcspn($this->s, ",\n", $this->p);
            $dense[] = substr($this->s, $this->p, $len);
            $this->p += $len;
            if ($this->at(',')) {
                $this->p++;
            }
        }
        $rows = [];
        while ($this->p < $this->n) {
            $this->expect("\n");
            $this->checkSize(count($rows));
            $row = new JsonObject();
            foreach ($dense as $i => $name) {
                if ($i > 0) {
                    $this->expect(',');
                }
                $row->set($name, $this->hybridScalar(true));
            }
            $first = $dense === [];
            while ($this->p < $this->n && $this->s[$this->p] !== "\n") {
                if (!$first) {
                    $this->expect(' ');
                }
                $first = false;
                $len = strcspn($this->s, "= \n", $this->p);
                $key = substr($this->s, $this->p, $len);
                $this->p += $len;
                if ($key === '') {
                    $this->fail('empty field name');
                }
                $this->expect('=');
                $row->set($key, $this->hybridScalar(false));
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return list<list<mixed>> */
    private function matrix(): array
    {
        $this->p = 3;
        $rows = [];
        while ($this->p < $this->n) {
            $this->expect("\n");
            $this->checkSize(count($rows));
            $row = [];
            while (true) {
                $v = $this->parseValue(false, false);
                if ($v === $this->absent) {
                    $this->fail('empty matrix cell');
                }
                $row[] = $v;
                if (!$this->at(',')) {
                    break;
                }
                $this->p++;
            }
            $rows[] = $row;
        }
        return $rows;
    }
}

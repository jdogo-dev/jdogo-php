<?php

declare(strict_types=1);

namespace JDogo\Internal;

use JDogo\JDogoException;
use JDogo\JDogo;
use JDogo\JsonObject;
use JDogo\LimitError;
use JDogo\SyntaxError;

/**
 * Readers for older layouts. JDogo 1.x text ('|'-separated rows) and the old typed layout
 * ('!JDOGO/2 @mode TYPED') must still load (spec 2.1 rule 10.3). This package reads them and never
 * writes them.
 *
 * @internal
 */
final class Legacy
{
    public const TYPED_DOC_MARKER = '!JDOGO/2 @doc';
    public const TYPED_V1_HEADER = '!JDOGO/2 @mode TYPED';
    private const V1_NUMBER = '/^-?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?\z/';

    public function __construct(
        private int $maxDepth,
        private int $maxCollection,
        private int $maxExpansion = JDogo::MAX_EXPANSION,
    )
    {
    }

    /**
     * A marker only the 1.x format writes: a '@' header with '|'-separated rows, a {key=value} object,
     * or the headers '@', '@empty[]' and '@nulls[n]'.
     */
    public static function looksV1(string $text): bool
    {
        $s = $text;
        while (true) { // strip leading BOMs and whitespace, in any mix
            $t = ltrim($s, " \t\r\n");
            if (str_starts_with($t, "\u{FEFF}")) {
                $s = substr($t, 3);
                continue;
            }
            $s = $t;
            break;
        }
        if (!str_starts_with($s, '@')) {
            return false;
        }
        $nl = strpos($s, "\n");
        $first = $nl === false ? $s : substr($s, 0, $nl);
        $rest = $nl === false ? '' : substr($s, $nl + 1);
        if (str_ends_with($first, "\r")) {
            $first = substr($first, 0, -1);
        }
        if ($first === '@' || str_starts_with($first, '@empty[]') || str_starts_with($first, '@nulls[')) {
            return true;
        }
        return str_contains($rest, '|') || preg_match('/\{[^{}:"]*=/', $rest) === 1;
    }

    private function checkSize(int $n): void
    {
        if ($n > $this->maxCollection) {
            throw new LimitError(sprintf('Collection size %d exceeds the maximum of %d', $n, $this->maxCollection));
        }
    }

    /**
     * Splits on line endings and drops empty lines, as the 1.x readers do.
     *
     * @return list<string>
     */
    private static function nonEmptyLines(string $s): array
    {
        $out = [];
        foreach ((array) preg_split('/\r?\n/', $s) as $l) {
            if ($l !== '' && $l !== false) {
                $out[] = $l;
            }
        }
        return $out;
    }

    /** Go's strings.TrimSpace: ASCII whitespace and Unicode White_Space at both ends. */
    public static function trimSpace(string $s): string
    {
        return (string) preg_replace('/^[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+|[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+\z/u', '', $s);
    }

    /** Reads JDogo 1.x compact text. */
    public function decodeV1(string $text): mixed
    {
        $s = self::trimSpace($text);
        if ($s === '' || $s === 'null' || $s === '~') {
            return null;
        }
        if ($s === '@empty[]') {
            return [];
        }
        if (str_starts_with($s, '@nulls[') && str_ends_with($s, ']')) {
            return $this->nulls(substr($s, 7, -1));
        }
        if (!str_starts_with($s, '@')) {
            return $this->scalarOrList($s);
        }
        $lines = self::nonEmptyLines($s);
        $pipes = false;
        foreach (array_slice($lines, 1) as $l) {
            $pipes = $pipes || str_contains($l, '|');
        }
        if (!$pipes) {
            try {
                return Decoder::decode($s, $this->maxDepth, $this->maxCollection, $this->maxExpansion);
            } catch (JDogoException) {
                // fall through to the 1.x rows
            }
        }
        $names = array_map([self::class, 'trimSpace'], self::splitEscaped(substr($lines[0], 1), ','));
        return $this->rows($names, array_slice($lines, 1));
    }

    /** @return list<null> */
    private function nulls(string $count): array
    {
        $c = self::trimSpace($count);
        if (preg_match('/^[+-]?[0-9]+\z/', $c) !== 1 || strlen(ltrim($c, '+-0')) > 18 || (int) $c < 0) {
            return [];
        }
        $n = (int) $c;
        $this->checkSize($n);
        return array_fill(0, $n, null);
    }

    private function scalarOrList(string $s): mixed
    {
        if (str_starts_with($s, '[') && str_ends_with($s, ']')) {
            $inner = self::trimSpace(substr($s, 1, -1));
            if ($inner === '') {
                return [];
            }
            $parts = self::splitEscaped($inner, ',');
            $this->checkSize(count($parts));
            $out = [];
            foreach ($parts as $p) {
                $out[] = $this->unescape(self::trimSpace($p), 1);
            }
            return $out;
        }
        return $this->unescape($s, 1);
    }

    /**
     * '|'-separated rows under the given field names: one row is an object, several a list.
     *
     * @param list<string> $names
     * @param list<string> $lines
     */
    private function rows(array $names, array $lines): mixed
    {
        $this->checkSize(count($lines));
        $out = [];
        foreach ($lines as $line) {
            if ($line === 'null') {
                $out[] = null;
                continue;
            }
            $cells = self::splitEscaped($line, '|');
            $item = new JsonObject();
            foreach ($names as $i => $name) {
                $item->set($name, $this->unescape($cells[$i] ?? '~', 1));
            }
            $out[] = $item;
        }
        return match (count($out)) {
            0 => [],
            1 => $out[0],
            default => $out,
        };
    }

    /** Reads one 1.x cell. */
    private function unescape(string $tok, int $depth): mixed
    {
        if ($depth > $this->maxDepth) {
            throw new LimitError(sprintf('Maximum recursion depth exceeded: %d > %d', $depth, $this->maxDepth));
        }
        if ($tok === '' || $tok === '~' || $tok === 'null') {
            return null;
        }
        if ($tok === '""') {
            return '';
        }
        if ($tok === 'true') {
            return true;
        }
        if ($tok === 'false') {
            return false;
        }
        if (preg_match(self::V1_NUMBER, $tok) === 1) {
            $v = Number::parse($tok);
            if ($v === null) {
                throw new SyntaxError(0, 'number out of range: ' . substr($tok, 0, 40));
            }
            return $v;
        }
        if (str_starts_with($tok, '[') && str_ends_with($tok, ']')) {
            $inner = self::trimSpace(substr($tok, 1, -1));
            $out = [];
            if ($inner === '') {
                return $out;
            }
            foreach (self::splitEscaped($inner, ',') as $p) {
                $out[] = $this->unescape(self::trimSpace($p), $depth + 1);
            }
            return $out;
        }
        if (str_starts_with($tok, '{') && str_ends_with($tok, '}')) {
            $inner = self::trimSpace(substr($tok, 1, -1));
            $out = new JsonObject();
            if ($inner === '') {
                return $out;
            }
            foreach (self::splitEscaped($inner, ',') as $p) {
                $eq = strpos($p, '=');
                if ($eq === false) {
                    $out->set(self::trimSpace($p), null);
                    continue;
                }
                $out->set(self::trimSpace(substr($p, 0, $eq)), $this->unescape(self::trimSpace(substr($p, $eq + 1)), $depth + 1));
            }
            return $out;
        }
        if (!str_contains($tok, '\\')) {
            return $tok;
        }
        $b = '';
        $n = strlen($tok);
        for ($i = 0; $i < $n; $i++) {
            if ($tok[$i] === '\\' && $i + 1 < $n) {
                $i++;
                $b .= match ($tok[$i]) {
                    'n' => "\n",
                    'r' => "\r",
                    default => $tok[$i], // '\|', '\\', '\,' and any other escaped character stand for themselves
                };
                continue;
            }
            $b .= $tok[$i];
        }
        return $b;
    }

    /**
     * Splits on $delim outside brackets and braces, keeping backslash escapes in the parts.
     *
     * @return list<string>
     */
    private static function splitEscaped(string $s, string $delim): array
    {
        $parts = [];
        $start = 0;
        $bracket = 0;
        $brace = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
            } elseif ($c === '[') {
                $bracket++;
            } elseif ($c === ']') {
                $bracket = max(0, $bracket - 1);
            } elseif ($c === '{') {
                $brace++;
            } elseif ($c === '}') {
                $brace = max(0, $brace - 1);
            } elseif ($c === $delim && $bracket === 0 && $brace === 0) {
                $parts[] = substr($s, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = (string) substr($s, min($start, $n));
        return $parts;
    }

    // ------------------------------------------------------------------ typed

    /**
     * Typed JDogo: '!JDOGO/2 @doc' and a document, as every SDK writes it, or the older
     * '!JDOGO/2 @mode TYPED' layout.
     */
    public function decodeTyped(string $text): mixed
    {
        foreach ([self::TYPED_DOC_MARKER . "\n", self::TYPED_DOC_MARKER . "\r\n"] as $marker) {
            if (str_starts_with($text, $marker)) {
                return Decoder::decode(substr($text, strlen($marker)), $this->maxDepth, $this->maxCollection, $this->maxExpansion);
            }
        }
        $s = self::trimSpace($text);
        if (str_starts_with($s, self::TYPED_V1_HEADER)) {
            $s = self::trimSpace(substr($s, strlen(self::TYPED_V1_HEADER)));
        }
        if ($s === '' || $s === 'null' || $s === '~') {
            return null;
        }
        if (str_starts_with($s, '@list empty')) {
            return [];
        }
        if (str_starts_with($s, '@list nulls')) {
            $at = strpos($s, 'count=');
            if ($at !== false) {
                $words = preg_split('/[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u', substr($s, $at + 6), -1, PREG_SPLIT_NO_EMPTY);
                if (is_array($words) && $words !== []) {
                    return $this->nulls($words[0]);
                }
            }
            return [];
        }
        $lines = self::nonEmptyLines($s);
        if (str_starts_with($lines[0], '@type ')) {
            return $this->scalarOrList(self::trimSpace(implode("\n", array_slice($lines, 1))));
        }
        if (!str_starts_with($lines[0], '@fields ')) {
            return $this->unescape($s, 1);
        }
        $names = [];
        foreach (self::splitEscaped(self::trimSpace(substr($lines[0], 8)), ',') as $spec) {
            $spec = self::trimSpace($spec);
            $colon = strpos($spec, ':');
            $names[] = self::trimSpace($colon === false ? $spec : substr($spec, 0, $colon));
        }
        return $this->rows($names, array_slice($lines, 1));
    }
}

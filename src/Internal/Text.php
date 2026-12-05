<?php

declare(strict_types=1);

namespace JDogo\Internal;

/**
 * Text rules shared by the encoders. PHP strings are UTF-8 bytes; column choices count UTF-16 code units
 * and classify one unit at a time, as Java and TypeScript strings do (spec 2.3 rule 2.5): a character
 * outside the Basic Multilingual Plane is two units, neither of them a letter, digit or space.
 *
 * @internal
 */
final class Text
{
    private const VALID_UTF8 = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
        . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    /** @var array<int, bool> */
    private static array $letters = [];
    /** @var array<int, bool> */
    private static array $digits = [];
    /** @var array<string, string>|null */
    private static ?array $quoteMap = null;

    public static function isAscii(string $s): bool
    {
        return preg_match('/[\x80-\xFF]/', $s) !== 1;
    }

    /**
     * Replaces invalid UTF-8 with U+FFFD, one per run of bad bytes (as Go's strings.ToValidUTF8): JDogo
     * text is UTF-8 (spec 2.1 section 4), so a string that is not could not be written and read back.
     */
    public static function valid(string $s): string
    {
        if (preg_match('//u', $s) === 1) {
            return $s;
        }
        return (string) preg_replace('/(?:(?!' . self::VALID_UTF8 . ')[\x00-\xFF])+/', "\u{FFFD}", $s);
    }

    /** The length of $s in UTF-16 code units. */
    public static function len16(string $s): int
    {
        if (preg_match('/[\x80-\xFF]/', $s) !== 1) {
            return strlen($s);
        }
        return strlen($s) - (int) preg_match_all('/[\x80-\xBF]/', $s) + (int) preg_match_all('/[\xF0-\xF7]/', $s);
    }

    /** @return list<int> the code points of valid UTF-8 */
    public static function codePoints(string $s): array
    {
        if (preg_match('/[\x80-\xFF]/', $s) !== 1) {
            return $s === '' ? [] : array_values((array) unpack('C*', $s));
        }
        $out = [];
        foreach ((array) preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            $out[] = self::decodeChar((string) $ch);
        }
        return $out;
    }

    /** The code point of one UTF-8 character. */
    public static function decodeChar(string $ch): int
    {
        $b = ord($ch[0]);
        if ($b < 0x80) {
            return $b;
        }
        if ($b < 0xE0) {
            return (($b & 0x1F) << 6) | (ord($ch[1]) & 0x3F);
        }
        if ($b < 0xF0) {
            return (($b & 0x0F) << 12) | ((ord($ch[1]) & 0x3F) << 6) | (ord($ch[2]) & 0x3F);
        }
        return (($b & 0x07) << 18) | ((ord($ch[1]) & 0x3F) << 12) | ((ord($ch[2]) & 0x3F) << 6) | (ord($ch[3]) & 0x3F);
    }

    /** UTF-8 for one code point (a surrogate becomes U+FFFD). */
    public static function chr(int $c): string
    {
        if ($c < 0x80) {
            return \chr($c);
        }
        if ($c < 0x800) {
            return \chr(0xC0 | ($c >> 6)) . \chr(0x80 | ($c & 0x3F));
        }
        if ($c >= 0xD800 && $c <= 0xDFFF) {
            return "\u{FFFD}";
        }
        if ($c < 0x10000) {
            return \chr(0xE0 | ($c >> 12)) . \chr(0x80 | (($c >> 6) & 0x3F)) . \chr(0x80 | ($c & 0x3F));
        }
        return \chr(0xF0 | ($c >> 18)) . \chr(0x80 | (($c >> 12) & 0x3F)) . \chr(0x80 | (($c >> 6) & 0x3F)) . \chr(0x80 | ($c & 0x3F));
    }

    /** @return list<int> UTF-16 code units */
    public static function toUnits(string $s): array
    {
        $out = [];
        foreach (self::codePoints($s) as $c) {
            if ($c > 0xFFFF) {
                $c -= 0x10000;
                $out[] = 0xD800 | ($c >> 10);
                $out[] = 0xDC00 | ($c & 0x3FF);
            } else {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** @param list<int> $units */
    public static function fromUnits(array $units): string
    {
        $out = '';
        $n = count($units);
        for ($i = 0; $i < $n; $i++) {
            $u = $units[$i];
            if ($u >= 0xD800 && $u <= 0xDBFF && $i + 1 < $n && $units[$i + 1] >= 0xDC00 && $units[$i + 1] <= 0xDFFF) {
                $out .= self::chr(0x10000 + (($u - 0xD800) << 10) + ($units[$i + 1] - 0xDC00));
                $i++;
                continue;
            }
            $out .= self::chr($u);
        }
        return $out;
    }

    // ------------------------------------------------------------------ Java character classes on one UTF-16 unit

    public static function isLetter16(int $u): bool
    {
        if ($u < 0x80) {
            return ($u >= 0x41 && $u <= 0x5A) || ($u >= 0x61 && $u <= 0x7A);
        }
        if ($u >= 0xD800 && $u <= 0xDFFF) {
            return false;
        }
        return self::$letters[$u] ??= preg_match('/^\p{L}\z/u', self::chr($u)) === 1;
    }

    public static function isDigit16(int $u): bool
    {
        if ($u < 0x80) {
            return $u >= 0x30 && $u <= 0x39;
        }
        if ($u >= 0xD800 && $u <= 0xDFFF) {
            return false;
        }
        return self::$digits[$u] ??= preg_match('/^\p{Nd}\z/u', self::chr($u)) === 1;
    }

    public static function isWhitespace16(int $u): bool
    {
        if (($u >= 0x09 && $u <= 0x0D) || ($u >= 0x1C && $u <= 0x1F) || $u === 0x20) {
            return true;
        }
        if ($u < 0x80 || $u === 0xA0 || $u === 0x2007 || $u === 0x202F || ($u >= 0xD800 && $u <= 0xDFFF)) {
            return false;
        }
        return preg_match('/^[\p{Zs}\p{Zl}\p{Zp}]\z/u', self::chr($u)) === 1;
    }

    // ------------------------------------------------------------------ quoting

    /** A leading or trailing space or tab, which readers would drop around bare text. */
    public static function edgeSpace(string $s): bool
    {
        $a = $s[0];
        $b = $s[-1];
        return $a === ' ' || $a === "\t" || $b === ' ' || $b === "\t";
    }

    /**
     * Whether a dictionary entry, affix or row key must be quoted. An affix ($prefix true) with '+',
     * '$' or '^' is quoted too, since the header reads a prefix up to '$' and a suffix up to '^'.
     */
    public static function needsQuoteRaw(string $s, bool $inWrap, bool $prefix = false): bool
    {
        if ($s === '' || self::edgeSpace($s)) {
            return true;
        }
        $set = ",[]{}\"\\;\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";
        if ($inWrap) {
            $set .= '()';
        }
        if ($prefix) {
            $set .= '+$^';
        }
        return strcspn($s, $set) !== strlen($s);
    }

    /** Whether a string value must be quoted so it reads back as the same string. */
    public static function needsQuoteValue(string $s, bool $inWrap, bool $top): bool
    {
        if (self::needsQuoteRaw($s, $inWrap)) {
            return true;
        }
        // spec 7.3: a document starts with '@' or '!JDOGO/', and readers drop a leading byte-order mark
        if ($top && ($s[0] === '@' || str_starts_with($s, "\u{FEFF}") || str_starts_with($s, '!JDOGO/'))) {
            return true;
        }
        if ($s === '~' || $s === '^' || $s === 'true' || $s === 'false' || $s === 'null') {
            return true;
        }
        return self::looksNumeric($s);
    }

    /** '-'?, ASCII digits, optional '.digits', at least one digit, optional exponent ('.5' and '007' are numbers). */
    public static function looksNumeric(string $s): bool
    {
        return preg_match('/^-?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $s) === 1;
    }

    public static function isIntegerToken(string $s): bool
    {
        return preg_match('/^-?[0-9]+\z/', $s) === 1;
    }

    /**
     * $s as a JSON string literal: '\b' and '\f' by name, other control characters as lowercase
     * '\u00xx', everything else as it is (spec 2.3 rule 1.4).
     */
    public static function quote(string $s): string
    {
        if (self::$quoteMap === null) {
            $m = ['"' => '\\"', '\\' => '\\\\'];
            for ($c = 0; $c < 0x20; $c++) {
                $m[\chr($c)] = sprintf('\\u%04x', $c);
            }
            $m["\n"] = '\\n';
            $m["\r"] = '\\r';
            $m["\t"] = '\\t';
            $m["\x08"] = '\\b';
            $m["\x0C"] = '\\f';
            self::$quoteMap = $m;
        }
        return '"' . strtr($s, self::$quoteMap) . '"';
    }

    public static function writeRawString(string $s, bool $inWrap): string
    {
        return self::needsQuoteRaw($s, $inWrap) ? self::quote($s) : $s;
    }

    public static function writeString(string $s, bool $inWrap, bool $top): string
    {
        return self::needsQuoteValue($s, $inWrap, $top) ? self::quote($s) : $s;
    }

    public static function writeAffix(string $s): string
    {
        return self::needsQuoteRaw($s, false, true) ? self::quote($s) : $s;
    }

    /** A key or header name: quoted when empty, with edge spaces, or holding a header marker. */
    public static function writeKey(string $k): string
    {
        if ($k === '' || self::edgeSpace($k)) {
            return self::quote($k);
        }
        $set = ",[]{}()\"\\;=:@?+^\$\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";
        return strcspn($k, $set) !== strlen($k) ? self::quote($k) : $k;
    }

    // ------------------------------------------------------------------ token estimate

    /**
     * The Java codec's calibrated token estimate over UTF-16 units: a run of ASCII digits costs 1 per 3,
     * a run of letters 1 per 4 (at least 1), whitespace nothing, any other unit 1; a non-empty value
     * costs at least 1 in all.
     */
    public static function tokenEstimate(string $s): int
    {
        if ($s === '') {
            return 0;
        }
        $tokens = 0;
        if (preg_match('/[\x80-\xFF]/', $s) !== 1) {
            preg_match_all('/([0-9]+)|([A-Za-z]+)|([\t\n\x0B\f\r\x1C-\x1F ])|./s', $s, $ms, PREG_SET_ORDER);
            foreach ($ms as $m) {
                switch (count($m)) {
                    case 2:
                        $tokens += intdiv(strlen($m[1] ?? '') + 2, 3);
                        break;
                    case 3:
                        $tokens += max(1, intdiv(strlen($m[2] ?? '') + 2, 4));
                        break;
                    case 4:
                        break;
                    default:
                        $tokens++;
                }
            }
            return max(1, $tokens);
        }
        preg_match_all(
            '/([0-9]+)|((?:(?![\x{10000}-\x{10FFFF}])\p{L})+)|([\x{10000}-\x{10FFFF}])'
            . '|([\t\n\x{0B}\f\r\x{1C}-\x{1F}]|(?![\x{A0}\x{2007}\x{202F}])[\p{Zs}\p{Zl}\p{Zp}])|./su',
            $s,
            $ms,
            PREG_SET_ORDER
        );
        foreach ($ms as $m) {
            switch (count($m)) {
                case 2:
                    $tokens += intdiv(strlen($m[1] ?? '') + 2, 3);
                    break;
                case 3:
                    $run = strlen($m[2] ?? '') - (int) preg_match_all('/[\x80-\xBF]/', $m[2] ?? '');
                    $tokens += max(1, intdiv($run + 2, 4));
                    break;
                case 4:
                    $tokens += 2;
                    break;
                case 5:
                    break;
                default:
                    $tokens++;
            }
        }
        return max(1, $tokens);
    }

    // ------------------------------------------------------------------ affixes

    private static function isBoundary(int $u): bool
    {
        return $u === 0x5F || $u === 0x2D || $u === 0x3A || $u === 0x2F || $u === 0x2E || $u === 0x40 || $u === 0x23;
    }

    /**
     * The Java codec's snapPrefix: the common prefix of every value, cut after its last separator, or
     * after a letter that every value follows with a digit ('ORD-' in 'ORD-1', 'v' in 'v12').
     *
     * @param list<string> $strs
     */
    public static function snapPrefix(array $strs): string
    {
        if ($strs === []) {
            return '';
        }
        // The byte-wise common prefix first: cheap, and nothing can be longer.
        $first = $strs[0];
        $k = strlen($first);
        foreach ($strs as $s) {
            if ($k === 0) {
                return '';
            }
            $m = min($k, strlen($s));
            $j = 0;
            while ($j < $m && $first[$j] === $s[$j]) {
                $j++;
            }
            $k = $j;
        }
        if ($k === 0) {
            return '';
        }
        if (preg_match('/[\x80-\xFF]/', implode('', $strs)) !== 1) { // ASCII: bytes are UTF-16 units
            $best = 0;
            for ($i = 0; $i < $k; $i++) {
                $c = $first[$i];
                if (strpos('_-:/.@#', $c) !== false) {
                    $best = $i + 1;
                } elseif ((($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z'))) {
                    $all = true;
                    foreach ($strs as $t) {
                        if (!isset($t[$i + 1]) || $t[$i + 1] < '0' || $t[$i + 1] > '9') {
                            $all = false;
                            break;
                        }
                    }
                    if ($all) {
                        $best = $i + 1;
                    }
                }
            }
            return substr($first, 0, $best);
        }
        $units = array_map([self::class, 'toUnits'], $strs);
        $lcp = $units[0];
        $count = count($units);
        for ($i = 1; $i < $count; $i++) {
            $s = $units[$i];
            $m = min(count($lcp), count($s));
            $j = 0;
            while ($j < $m && $lcp[$j] === $s[$j]) {
                $j++;
            }
            if ($j === 0) {
                return '';
            }
            $lcp = array_slice($lcp, 0, $j);
        }
        $best = 0;
        foreach ($lcp as $i => $c) {
            if (self::isBoundary($c)) {
                $best = $i + 1;
            } elseif (self::isLetter16($c) && self::allFollowedByDigit($units, $i + 1)) {
                $best = $i + 1;
            }
        }
        if ($best > 0 && $lcp[$best - 1] >= 0xD800 && $lcp[$best - 1] <= 0xDBFF) {
            $best--; // never split a surrogate pair
        }
        return self::fromUnits(array_slice($lcp, 0, $best));
    }

    /** @param list<list<int>> $units */
    private static function allFollowedByDigit(array $units, int $at): bool
    {
        foreach ($units as $s) {
            if (count($s) <= $at || !self::isDigit16($s[$at])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The Java codec's snapSuffix: the longest common suffix after the prefix, cut so that it starts at a
     * separator ('@company.internal', '/END'), never inside a word or number. $pfxLen is in UTF-16 units.
     *
     * @param list<string> $strs
     */
    public static function snapSuffix(array $strs, int $pfxLen): string
    {
        if ($strs === []) {
            return '';
        }
        if (preg_match('/[\x80-\xFF]/', implode('', $strs)) !== 1) { // ASCII: bytes are UTF-16 units
            $common = PHP_INT_MAX;
            foreach ($strs as $t) {
                $len = strlen($t) - $pfxLen;
                if ($len <= 0) {
                    return '';
                }
                $common = min($common, $len);
            }
            $s0 = $strs[0];
            $n0 = strlen($s0);
            foreach ($strs as $t) {
                $nt = strlen($t);
                $j = 0;
                while ($j < $common && $s0[$n0 - 1 - $j] === $t[$nt - 1 - $j]) {
                    $j++;
                }
                $common = $j;
                if ($common === 0) {
                    return '';
                }
            }
            $tail = substr($s0, $n0 - $common);
            $at = strcspn($tail, '_-:/.@#');
            return $at < strlen($tail) ? substr($tail, $at) : '';
        }
        $first = self::toUnits($strs[0]);
        if (count($first) <= $pfxLen) {
            return '';
        }
        $s0 = array_slice($first, $pfxLen);
        $n0 = count($s0);
        $common = $n0;
        $count = count($strs);
        for ($i = 1; $i < $count; $i++) {
            $u = self::toUnits($strs[$i]);
            if (count($u) <= $pfxLen) {
                return '';
            }
            $cur = array_slice($u, $pfxLen);
            $nc = count($cur);
            $m = min($common, $nc);
            $k = 0;
            while ($k < $m && $s0[$n0 - 1 - $k] === $cur[$nc - 1 - $k]) {
                $k++;
            }
            $common = $k;
            if ($common === 0) {
                return '';
            }
        }
        $tail = array_slice($s0, $n0 - $common);
        foreach ($tail as $i => $c) {
            if (self::isBoundary($c)) {
                return self::fromUnits(array_slice($tail, $i));
            }
        }
        return '';
    }

    /**
     * Removes a prefix and suffix (counted in UTF-16 units) from $s; null when they overlap.
     */
    public static function stripAffix(string $s, string $pfx, string $sfx): ?string
    {
        if (str_starts_with($s, $pfx) && str_ends_with($s, $sfx)) {
            $len = strlen($s) - strlen($pfx) - strlen($sfx);
            return $len < 0 ? null : substr($s, strlen($pfx), $len); // the same units, cut at the same places
        }
        $u = self::toUnits($s);
        $start = self::len16($pfx);
        $end = count($u) - self::len16($sfx);
        if ($start > $end) {
            return null;
        }
        return self::fromUnits(array_slice($u, $start, $end - $start));
    }
}

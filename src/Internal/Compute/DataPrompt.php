<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\JDogo;
use JDogo\JsonObject;

/**
 * The data block of a JDogo query prompt, used by the full view of Compute::prompt(): the readable JDogo text of
 * the data under a plain-language instruction naming only the header features it uses, with the row count in the
 * data label ("Data (3 rows):") and numbered rows from 20 rows. A port of Python's instruction_for and
 * layout_counted (_legible.py) and Java's JDogoAI.instructionFor: the text is byte for byte theirs.
 *
 * @internal
 */
final class DataPrompt
{
    private const CONCISE = "JDogo: '@' header (^P prefix, \$S suffix), rows newline-separated, '~' null.";
    private const DICT = "JDogo: '@' header (dictionary '@v1;v2' indexed 0,1..), rows newline-separated, '~' null.";
    private const CONST_NOTE = "'col=V' means every row has value V; that column is not repeated in the rows.";
    private const NUMBER_ROWS_FROM = 20;
    private const ROW_NUMBER_NOTE = 'Rows are numbered 1., 2., ... to help counting; the numbers are not part of the data,'
        . ' and answers should not quote rows.';
    /** Python's str.strip() whitespace. */
    private const SPACE = '[\t\n\x0b\x0c\r\x1c-\x1f \x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]';

    /** Python's format_query_prompt("", data, mode="auto") without its trailing "Question: " line. */
    public static function block(mixed $data): string
    {
        $body = is_array($data) || $data instanceof JsonObject || $data instanceof \stdClass
            ? JDogo::encodeReadable($data, '')
            : Py::str($data);
        $prompt = self::layoutCounted(self::instructionFor($body), $body, '');
        $block = explode("\n\nQuestion:", $prompt, 2)[0];
        $stripped = preg_replace('/^' . self::SPACE . '+|' . self::SPACE . '+\z/u', '', $block);
        return $stripped ?? trim($block);
    }

    private static function instructionFor(string $payload): string
    {
        if ($payload === '' || $payload[0] !== '@') {
            return self::CONCISE;
        }
        if (str_starts_with($payload, '@:')) {
            $nl0 = strpos($payload, "\n");
            $cols = $nl0 === false ? substr($payload, 2) : substr($payload, 2, $nl0 - 2);
            $rows = substr_count($payload, "\n");
            $lead = $cols === '' ? 'Each row lists'
                : 'Each row starts with ' . str_replace(',', ', ', $cols) . ' (comma-separated), then lists';
            return 'Data has ' . self::countText($rows) . ", one per line after the '@:' header line. " . $lead
                . ' only the other fields it has, as name=value separated by spaces; a field not listed is missing from that row.'
                . (str_contains($payload, '=~') || str_contains($payload, ',~') ? " '~' is null." : '');
        }
        $nl = strpos($payload, "\n");
        $header = $nl === false ? substr($payload, 1) : substr($payload, 1, $nl - 1);
        $body = $nl === false ? '' : substr($payload, $nl + 1);
        if (str_contains($header, ';') || str_contains($header, '+')) {
            return str_contains($header, ';') ? self::DICT : self::CONCISE;
        }
        $keyed = str_starts_with($header, '{}');
        if ($keyed) {
            $header = substr($header, 2);
        }
        try {
            $specs = self::parseHeader($header);
        } catch (\InvalidArgumentException) {
            return self::CONCISE;
        }
        $nulls = str_starts_with($body, '~,') || str_contains($body, ',~,') || str_contains($body, ",~\n")
            || str_contains($body, "\n~,") || str_ends_with($body, ',~');
        $lines = explode("\n", $body);
        $rows = 0;
        $empty = false;
        foreach ($lines as $line) {
            if ($line !== '') {
                $rows++;
            }
            if (str_starts_with($line, ',') || str_ends_with($line, ',') || str_contains($line, ',,')) {
                $empty = true;
            }
        }
        $cells = [];
        $notes = [];
        $nested = self::describe($specs, $cells, $notes, '', '');
        $rowsText = self::countText($rows);
        if ($nested) {
            $out = 'Data is a table of ' . $rowsText . ", one per line after the '@' header line. Each row's cells, in order: "
                . ($keyed ? 'key, ' : '') . implode(', ', $cells) . '.';
        } else {
            $out = 'Data is a CSV table of ' . $rowsText . ": the first line (after '@') names the columns, then one row per line.";
            if ($keyed) {
                $out .= " '@{}': each row starts with its key name.";
            }
        }
        foreach ($notes as $n) {
            $out .= ' ' . $n;
        }
        if ($nulls) {
            $out .= " '~' is null.";
        }
        if ($empty) {
            $out .= ' An empty cell means the row does not have that field.';
        }
        return $out;
    }

    /**
     * "all N rows (the complete result...)": told only "N rows", a model that cannot count the lines by eye takes
     * the table for a summary or a cut-off page and fetches again.
     */
    private static function countText(int $rows): string
    {
        if ($rows < 2) {
            return $rows . ($rows === 1 ? ' row' : ' rows');
        }
        return 'all ' . $rows . ' rows (the complete result; nothing was left out)';
    }

    /**
     * @param list<array{raw: string, name: string, prefix: ?string, suffix: ?string, const: ?string, kind: int, wrapped: bool, sub: list<mixed>}> $specs
     * @param list<string> $cells
     * @param list<string> $notes
     */
    private static function describe(array $specs, array &$cells, array &$notes, string $rel, string $abs): bool
    {
        $nested = false;
        foreach ($specs as $s) {
            if ($s['const'] !== null) {
                if (!in_array(self::CONST_NOTE, $notes, true)) {
                    $notes[] = self::CONST_NOTE;
                }
                continue;
            }
            /** @var list<array{raw: string, name: string, prefix: ?string, suffix: ?string, const: ?string, kind: int, wrapped: bool, sub: list<mixed>}> $children */
            $children = $s['sub'];
            if ($s['kind'] === 1 && !$s['wrapped']) {
                $nested = true;
                self::describe($children, $cells, $notes, $rel . $s['name'] . '.', $abs . $s['name'] . '.');
                continue;
            }
            $path = $abs . $s['name'];
            $name = $rel . $s['name'];
            $cells[] = str_contains($name, ',') ? '"' . $name . '"' : $name;
            if ($s['kind'] === 1 || $s['kind'] === 2) {
                $nested = true;
                $sub = [];
                $inner = [];
                self::describe($children, $sub, $inner, '', $path . '.');
                if ($s['kind'] === 1) {
                    $notes[] = $path . ' is written as (' . implode(',', $sub) . '), left empty when missing.';
                } else {
                    $notes[] = $path . " is a list in [ ] with one entry per ';'; each entry is "
                        . ($s['wrapped'] ? '(' . implode(',', $sub) . ') or ~' : implode(',', $sub)) . '.';
                }
                foreach ($inner as $n) {
                    if ($n !== self::CONST_NOTE || !in_array($n, $notes, true)) {
                        $notes[] = $n;
                    }
                }
            } elseif ($s['prefix'] !== null || $s['suffix'] !== null) {
                if ($s['prefix'] !== null && $s['suffix'] !== null) {
                    $what = "starts with '" . $s['prefix'] . "' and ends with '" . $s['suffix'] . "'";
                } elseif ($s['prefix'] !== null) {
                    $what = "starts with '" . $s['prefix'] . "'";
                } else {
                    $what = "ends with '" . $s['suffix'] . "'";
                }
                $notes[] = 'In column ' . $path . " (header '" . $s['raw'] . "'), every value " . $what
                    . '; the rows leave that part out.';
            }
        }
        return $nested;
    }

    private static function scanHeaderValue(string $h, int $p, string $stops): int
    {
        $depth = 0;
        $n = strlen($h);
        while ($p < $n) {
            $c = $h[$p];
            if ($c === '"') {
                $p++;
                while ($p < $n && $h[$p] !== '"') {
                    if ($h[$p] === '\\') {
                        $p++;
                    }
                    $p++;
                }
                $p++;
                continue;
            }
            if (str_contains('[{(', $c)) {
                if ($depth === 0 && str_contains($stops, $c)) {
                    return $p;
                }
                $depth++;
            } elseif (str_contains(']})', $c)) {
                if ($depth === 0) {
                    return $p;
                }
                $depth--;
            } elseif ($depth === 0 && str_contains($stops, $c)) {
                return $p;
            }
            $p++;
        }
        return $p;
    }

    private static function unquoteHeader(string $s): string
    {
        if (strlen($s) >= 2 && $s[0] === '"' && $s[strlen($s) - 1] === '"') {
            return str_replace('\\\\', '\\', str_replace('\\"', '"', substr($s, 1, -1)));
        }
        return $s;
    }

    /** @return list<array{raw: string, name: string, prefix: ?string, suffix: ?string, const: ?string, kind: int, wrapped: bool, sub: list<mixed>}> */
    private static function parseHeader(string $h): array
    {
        $p = 0;
        $out = self::parseSpecs($h, $p, false);
        if ($p !== strlen($h)) {
            throw new \InvalidArgumentException('unbalanced header');
        }
        return $out;
    }

    /** @return list<array{raw: string, name: string, prefix: ?string, suffix: ?string, const: ?string, kind: int, wrapped: bool, sub: list<mixed>}> */
    private static function parseSpecs(string $h, int &$p, bool $inner): array
    {
        $out = [];
        $n = strlen($h);
        while ($p < $n) {
            $s = ['raw' => '', 'name' => '', 'prefix' => null, 'suffix' => null, 'const' => null, 'kind' => 0, 'wrapped' => false, 'sub' => []];
            $start = $p;
            $e = self::scanHeaderValue($h, $p, '{[?^$=,');
            $s['name'] = self::unquoteHeader(substr($h, $p, $e - $p));
            $p = $e;
            if ($p < $n && ($h[$p] === '{' || substr($h, $p, 2) === '?{')) {
                $s['kind'] = 1;
                $s['wrapped'] = $h[$p] === '?';
                $p += $s['wrapped'] ? 2 : 1;
                $s['sub'] = self::parseSpecs($h, $p, true);
            } elseif (substr($h, $p, 2) === '[]') {
                $s['kind'] = 2;
                $p += 2;
                if ($p < $n && $h[$p] === '?') {
                    $s['wrapped'] = true;
                    $p++;
                }
                if ($p >= $n || $h[$p] !== '{') {
                    throw new \InvalidArgumentException('list spec without fields');
                }
                $p++;
                $s['sub'] = self::parseSpecs($h, $p, true);
            } else {
                if ($p < $n && $h[$p] === '=') {
                    $e = self::scanHeaderValue($h, $p + 1, ',');
                    $s['const'] = self::unquoteHeader(substr($h, $p + 1, $e - $p - 1));
                    $p = $e;
                }
                if ($p < $n && $h[$p] === '^') {
                    $e = self::scanHeaderValue($h, $p + 1, '$,');
                    $s['prefix'] = self::unquoteHeader(substr($h, $p + 1, $e - $p - 1));
                    $p = $e;
                }
                if ($p < $n && $h[$p] === '$') {
                    $e = self::scanHeaderValue($h, $p + 1, ',');
                    $s['suffix'] = self::unquoteHeader(substr($h, $p + 1, $e - $p - 1));
                    $p = $e;
                }
            }
            $s['raw'] = substr($h, $start, $p - $start);
            $out[] = $s;
            if ($p >= $n) {
                break;
            }
            $c = $h[$p];
            if ($c === ',') {
                $p++;
                continue;
            }
            if ($c === '}' && $inner) {
                $p++;
                return $out;
            }
            throw new \InvalidArgumentException("unexpected '$c' in header");
        }
        if ($inner) {
            throw new \InvalidArgumentException("missing '}' in header");
        }
        return $out;
    }

    /** Data rows of a JDogo table payload (lines after the '@' header), or -1 when it is not a row table. */
    private static function tableRows(string $data): int
    {
        if (strlen($data) < 2 || $data[0] !== '@' || str_starts_with($data, '@=')) {
            return -1;
        }
        $nl = strpos($data, "\n");
        if ($nl === false) {
            return -1;
        }
        $rows = 0;
        foreach (explode("\n", substr($data, $nl + 1)) as $line) {
            if ($line !== '') {
                $rows++;
            }
        }
        return $rows;
    }

    private static function layoutCounted(string $instruction, string $data, string $question): string
    {
        $rows = self::tableRows($data);
        $head = $instruction !== '' ? $instruction . "\n\n" : '';
        if ($rows < 0) {
            return $head . "Data:\n" . $data . "\n\nQuestion: " . $question;
        }
        if ($rows >= self::NUMBER_ROWS_FROM) {
            $lines = explode("\n", $data);
            $numbered = $lines[0];
            $count = count($lines);
            for ($i = 1; $i < $count; $i++) {
                $numbered .= "\n" . $i . '. ' . $lines[$i];
            }
            $data = $numbered;
            $head = ($instruction !== '' ? $instruction . ' ' : '') . self::ROW_NUMBER_NOTE . "\n\n";
        }
        return $head . 'Data (' . $rows . ($rows === 1 ? ' row' : ' rows') . "):\n" . $data . "\n\nQuestion: " . $question;
    }
}

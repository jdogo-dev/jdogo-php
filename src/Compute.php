<?php

declare(strict_types=1);

namespace JDogo;

use JDogo\Internal\Compute\Check;
use JDogo\Internal\Compute\DataPrompt;
use JDogo\Internal\Compute\Evaluator;
use JDogo\Internal\Compute\ParseError;
use JDogo\Internal\Compute\Parser;
use JDogo\Internal\Compute\SchemaCard;

/**
 * Compute mode: a model answers a question about a table with a one-line query expression
 * (`count where status = "SHIPPED"`, `sum(amount)`, `top 3 group by team with sum(points)`) instead of a number,
 * and this class evaluates it over the rows exactly. Model text is only parsed by a small grammar, never executed.
 *
 *     $prompt = Compute::prompt('How many orders shipped?', $rows);   // send to any model
 *     $expr = Compute::parseAnswer($reply);                         // null when the reply is not an expression
 *     $result = Compute::run($expr, $rows);                         // $result->value
 *     $status = Compute::verify($expr, $rows, $result->value);      // "passed", "mismatch: ..." or "not checked: ..."
 *
 * Sums are exact: each value adds as the decimal it is written as (0.1 + 0.2 is 0.3; whole totals past 2^53 and
 * past 64 bits stay exact). Rows are JsonObject (from JDogo::decode or JDogo::fromJson), stdClass or arrays with
 * string keys; integers beyond 64 bits may be BigInt.
 */
final class Compute
{
    public const INSTRUCTION = 'Write a query expression to answer the question: count | count distinct(col) | sum(col) | avg(col) | min(col) | max(col) | [top|bottom] group by col with count|sum(col)|avg(col).' . "\n"
        . 'Operators: = != < <= > >= in [..] and or not. is null (null or missing) / is not null / is missing (no such field) / is present (field there, even if null)' . "\n"
        . 'min(col) and max(col) also work on text and timestamps. Nested fields: write customer.city.' . "\n"
        . 'For lists items[], write items.sku or items.length. Use double quotes for strings.' . "\n"
        . 'Examples:' . "\n"
        . '  count where status = "SHIPPED"' . "\n"
        . '  count distinct(city)' . "\n"
        . '  group by team with sum(points)' . "\n"
        . '  count where items.length >= 3' . "\n"
        . 'Always answer with an expression, even when the schema already shows the number.' . "\n"
        . 'Answer with one line: the expression only.';

    public const ROUTING_INSTRUCTION = 'Write a query expression to answer the question: count | count distinct(col) | sum(col) | avg(col) | min(col) | max(col).' . "\n"
        . 'Operators: = != < <= > >= in [..] and or not. is null (null or missing) / is not null / is missing (no such field) / is present (field there, even if null)' . "\n"
        . 'min(col) and max(col) also work on text and timestamps. Nested fields: write customer.city.' . "\n"
        . 'For lists items[], write items.sku or items.length. Use double quotes for strings.' . "\n"
        . 'Examples:' . "\n"
        . '  count where status = "SHIPPED"' . "\n"
        . '  count distinct(city)' . "\n"
        . '  count where items.length >= 3' . "\n"
        . 'If the question asks to list records, retrieve specific fields, look up an entity, or perform operations not supported by the grammar (such as group-by, percentage/ratios, or row arithmetic like price * qty), answer: NEED_ROWS.' . "\n"
        . 'Always answer with an expression when the grammar can express the question, even when the schema already shows the number.' . "\n"
        . 'Answer with one line: the expression only, or NEED_ROWS.';

    public const MAX_ROWS = Evaluator::MAX_ROWS;
    public const MAX_EXPRESSION = Parser::MAX_EXPRESSION;
    public const ROW_REFS_CAP = Evaluator::ROW_REFS_CAP;

    /**
     * Parses and evaluates $expr over $data (a list of records, or one record). Never throws: problems come back
     * as a result with ok false and an error message.
     *
     * $withRefs fills rowRefs with the ID (or else the index) of up to 1,000 matching rows; finding the ID column
     * costs a pass over the data, so it is off by default.
     */
    public static function run(string $expr, mixed $data, bool $withRefs = false): ComputeResult
    {
        $rows = Evaluator::rows($data);
        if ($rows === null) {
            return Evaluator::fail('Data must be a list of records');
        }
        if (count($rows) > self::MAX_ROWS) {
            return Evaluator::fail('Dataset exceeds maximum limit of 1,000,000 rows');
        }
        try {
            $query = Parser::parse($expr);
        } catch (ParseError $e) {
            $msg = $e->getMessage();
            if ($msg === 'Expression too long' || $msg === 'Expression nested too deeply') {
                return Evaluator::fail($msg);
            }
            return Evaluator::fail("Parse error: $msg");
        } catch (\Throwable $e) {
            return Evaluator::fail('Parse error: ' . $e->getMessage());
        }
        try {
            Evaluator::resolve($query, $rows);
        } catch (\Throwable $e) {
            return Evaluator::fail('Evaluation error: ' . $e->getMessage());
        }
        return Evaluator::evaluate($query, $rows, $withRefs);
    }

    /**
     * Recomputes $expr over $data with a second, deliberately simple evaluator and compares the result with
     * $value. Returns "passed", "mismatch: ..." or "not checked: <reason>" (nested paths, list fields, group-by
     * and mixed types are not checked). Whole sums are recounted exactly, so a rounded total is a mismatch.
     */
    public static function verify(string $expr, mixed $data, mixed $value): string
    {
        return Check::verify($expr, $data, $value);
    }

    /** The schema card for a list of records: row count and one line per column. */
    public static function schemaCard(mixed $data): string
    {
        return SchemaCard::generate($data);
    }

    /** The question without a trailing answer-format sentence ("Respond with only the number."). */
    public static function questionForCompute(?string $question): string
    {
        $q = trim($question ?? '');
        $stripped = trim((string) preg_replace('/\s*(?:Respond|Reply|Answer) (?:with )?only[^.?!]*[.?!]?\s*$/i', '', $q));
        return $stripped !== '' ? $stripped : $q;
    }

    /**
     * The compute prompt: instruction, the data and question.
     *
     * @param string $view 'schema' (default) sends the schema card, no rows; 'full' sends the data itself as a
     *   JDogo AUTO data block (the instruction, "Data (N rows):" and the readable JDogo text), as in the
     *   Python, TypeScript and Java SDKs
     * @throws \InvalidArgumentException for any other view
     */
    public static function prompt(string $question, mixed $data, string $view = 'schema'): string
    {
        $q = self::questionForCompute($question);
        return match ($view) {
            'schema' => self::INSTRUCTION . "\n\nSchema:\n" . self::schemaCard($data) . "\n\nQuestion: " . $q,
            'full' => self::INSTRUCTION . "\n\n" . DataPrompt::block($data) . "\n\nQuestion: " . $q,
            default => throw new \InvalidArgumentException("Unknown view: $view. Expected 'schema' or 'full'."),
        };
    }

    /** The routing prompt: the model answers with an expression, or NEED_ROWS when the grammar cannot answer. */
    public static function routingPrompt(string $question, mixed $data): string
    {
        return self::ROUTING_INSTRUCTION . "\n\n" . self::schemaCard($data) . "\n\nQuestion: " . self::questionForCompute($question);
    }

    /** Whether a model reply says NEED_ROWS. */
    public static function isNeedRows(?string $text): bool
    {
        return $text !== null && $text !== '' && preg_match('/\bNEED_ROWS\b/i', $text) === 1;
    }

    /**
     * The expression in a model reply: the first line that parses completely, after removing code fences, a
     * leading label (Expression:, Query:, Answer:, Compute:), backticks and a trailing period. Null for NEED_ROWS
     * or when no line parses.
     */
    public static function parseAnswer(?string $text): ?string
    {
        if ($text === null || $text === '' || self::isNeedRows($text)) {
            return null;
        }
        $cleaned = trim($text);
        if (preg_match('/```(?:[a-zA-Z0-9_]*\n)?(.*?)```/s', $cleaned, $m) === 1) {
            $cleaned = trim($m[1]);
        }
        $lines = preg_split('/\r\n|[\n\r\x0b\x0c\x1c\x1d\x1e]|\xc2\x85|\xe2\x80[\xa8\xa9]/', $cleaned) ?: [$cleaned];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $line = trim((string) preg_replace('/^(?:expression|query|answer|compute)\s*:\s*/i', '', $line));
            $line = self::unquote($line);
            if (str_ends_with($line, '.')) {
                $line = trim(substr($line, 0, -1));
            }
            $line = self::unquote($line);
            if ($line === '') {
                continue;
            }
            try {
                Parser::parse($line);
                return $line;
            } catch (ParseError) {
            }
        }
        return null;
    }

    private static function unquote(string $line): string
    {
        if (strlen($line) >= 2 && $line[0] === '`' && str_ends_with($line, '`')) {
            return trim(substr($line, 1, -1));
        }
        return $line;
    }

    /**
     * True for group-by and the other forms beyond the routing grammar (ranked or filtered groups, ratio,
     * percent, median).
     */
    public static function isGroupByQuery(?string $expr): bool
    {
        if ($expr === null || $expr === '') {
            return false;
        }
        try {
            $agg = Parser::parse($expr)->a();
        } catch (\Throwable) {
            return false;
        }
        return in_array($agg->kind, ['group_by', 'ratio', 'percent'], true) || $agg->name === 'median';
    }

    /**
     * The top-level ID column row references use: $idColumn when the first row has it, else the first id-like
     * column (id, *_id, *Id) whose values are all present and unique, else null.
     *
     * @throws \InvalidArgumentException when $idColumn is given but not in the data
     */
    public static function findIdColumn(mixed $data, ?string $idColumn = null): ?string
    {
        return Evaluator::findIdColumn($data, $idColumn);
    }
}

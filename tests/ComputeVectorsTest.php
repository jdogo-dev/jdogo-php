<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\BigInt;
use JDogo\Compute;
use JDogo\Internal\Compute\Exact;
use JDogo\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * Every case in the shared compute vectors (spec fixtures/compute_vectors.json), compared the way the Python and
 * Java SDKs compare them, plus the instruction text in fixtures/instruction_vectors.json.
 */
final class ComputeVectorsTest extends TestCase
{
    /** @return list<JsonObject> */
    private static function vectors(): array
    {
        $v = ConformanceTest::fixture('compute_vectors.json');
        self::assertIsArray($v);
        /** @var list<JsonObject> $v */
        return $v;
    }

    /** Canonical decimal digits of a result: an int, a float (as the decimal it prints as), a BigInt or digits. */
    private static function decimal(mixed $v): string
    {
        if (is_int($v) || is_float($v) || $v instanceof BigInt) {
            return Exact::plain(Exact::of($v));
        }
        self::assertIsString($v);
        self::assertMatchesRegularExpression('/^-?\d+(\.\d+)?\z/', $v);
        $neg = $v[0] === '-';
        $body = $neg ? substr($v, 1) : $v;
        [$int, $frac] = array_pad(explode('.', $body), 2, '');
        $frac = rtrim($frac, '0');
        $digits = ltrim($int . $frac, '0');
        return Exact::plain([$neg, $digits === '' ? '0' : $digits, strlen($frac)]);
    }

    /** Equal as the Python test's assertEqual sees it: numbers by value (1 == 1.0), lists item by item. */
    private static function same(mixed $want, mixed $got): bool
    {
        if ((is_int($want) || is_float($want)) && (is_int($got) || is_float($got))) {
            return $want == $got;
        }
        if (is_array($want) && is_array($got)) {
            if (count($want) !== count($got)) {
                return false;
            }
            foreach (array_values($want) as $i => $w) {
                if (!self::same($w, array_values($got)[$i])) {
                    return false;
                }
            }
            return true;
        }
        return $want === $got;
    }

    public function testVectorCount(): void
    {
        self::assertGreaterThanOrEqual(210, count(self::vectors()));
    }

    public function testAllComputeVectors(): void
    {
        $passed = 0;
        foreach (self::vectors() as $v) {
            $name = (string) $v->get('name');
            switch ($v->get('type')) {
                case 'eval':
                    $expr = (string) $v->get('expression');
                    $exp = $v->get('expected');
                    self::assertInstanceOf(JsonObject::class, $exp);
                    $res = Compute::run($expr, $v->get('data'), $v->get('with_refs') === true);
                    self::assertSame($exp->get('ok'), $res->ok, "[$name] ok on $expr: " . $res->error);
                    if ($exp->get('ok') === true) {
                        if ($exp->has('exact_value')) {
                            self::assertSame(
                                self::decimal($exp->get('exact_value')),
                                self::decimal($res->value),
                                "[$name] exact value on $expr: got " . var_export($res->value, true)
                            );
                        } elseif ($exp->get('value') === null) {
                            self::assertNull($res->value, "[$name] value on $expr");
                        } elseif (is_int($exp->get('value')) || is_float($exp->get('value'))) {
                            self::assertTrue(is_int($res->value) || is_float($res->value), "[$name] numeric value on $expr: got " . var_export($res->value, true));
                            self::assertEqualsWithDelta($exp->get('value'), $res->value, 0.5e-5, "[$name] value on $expr");
                        } else {
                            self::assertTrue(self::same($exp->get('value'), $res->value), "[$name] value on $expr: got " . var_export($res->value, true));
                        }
                        if ($exp->has('matched_rows')) {
                            self::assertSame($exp->get('matched_rows'), $res->matchedRows, "[$name] matched_rows");
                        }
                        if ($exp->has('row_refs')) {
                            self::assertTrue(self::same($exp->get('row_refs'), $res->rowRefs), "[$name] row_refs");
                        }
                        if ($exp->has('row_refs_capped')) {
                            self::assertSame($exp->get('row_refs_capped'), $res->rowRefsCapped, "[$name] row_refs_capped");
                        }
                    } else {
                        self::assertNotNull($res->error, "[$name] expected an error on $expr");
                        $contains = $exp->get('error_contains');
                        if (is_string($contains) && $contains !== '') {
                            self::assertStringContainsStringIgnoringCase($contains, (string) $res->error, "[$name] error message");
                        }
                    }
                    break;
                case 'check':
                    $want = $v->get('expected');
                    self::assertInstanceOf(JsonObject::class, $want);
                    $status = Compute::verify((string) $v->get('expression'), $v->get('data'), $v->get('value'));
                    self::assertStringStartsWith((string) $want->get('check_status'), $status, "[$name] check gave $status");
                    break;
                case 'schema_card':
                    self::assertSame($v->get('expected_card'), Compute::schemaCard($v->get('data')), "[$name] schema card");
                    break;
                case 'compute_question':
                    self::assertSame($v->get('expected_question'), Compute::questionForCompute((string) $v->get('question')), "[$name] question");
                    break;
                case 'parse_answer':
                    self::assertSame($v->get('expected_expression'), Compute::parseAnswer((string) $v->get('text')), "[$name] answer parsing");
                    break;
                default:
                    self::fail("[$name] unknown case type " . var_export($v->get('type'), true));
            }
            $passed++;
        }
        self::assertSame(count(self::vectors()), $passed);
    }

    public function testInstructionsMatchSpec(): void
    {
        $root = ConformanceTest::fixture('instruction_vectors.json');
        self::assertInstanceOf(JsonObject::class, $root);
        $cases = [];
        $list = $root->get('cases');
        self::assertIsArray($list);
        foreach ($list as $c) {
            self::assertInstanceOf(JsonObject::class, $c);
            $cases[(string) $c->get('constant')] = $c->get('text');
        }
        self::assertSame($cases['COMPUTE_ROUTING_INSTRUCTION'], Compute::ROUTING_INSTRUCTION);
        self::assertSame($cases['COMPUTE_INSTRUCTION'], Compute::INSTRUCTION);
    }
}

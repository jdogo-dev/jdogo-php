<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\BigInt;
use JDogo\Compute;
use JDogo\JDogo;
use PHPUnit\Framework\TestCase;

/**
 * PHP-specific compute cases: values JSON cannot hold (INF, NAN), 64-bit int overflow, BigInt, the PHP shapes
 * rows come in, and the limits.
 */
final class ComputeTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function rows(mixed ...$values): array
    {
        return array_map(fn ($v) => ['v' => $v], array_values($values));
    }

    public function testNonFiniteValuesAreOutOfRange(): void
    {
        foreach (['sum', 'avg', 'min', 'max', 'median'] as $agg) {
            foreach ([INF, -INF, NAN] as $bad) {
                $res = Compute::run("$agg(v)", self::rows(1, $bad, 2));
                self::assertFalse($res->ok, "$agg with " . var_export($bad, true));
                self::assertStringContainsString('out of range', (string) $res->error);
            }
        }
        // a finite input whose mean overflows is fine: the mean comes from the exact total
        self::assertEqualsWithDelta(1.7e308, Compute::run('avg(v)', self::rows(1.7e308, 1.7e308))->value, 1e293);
    }

    public function testVerifyDoesNotCheckNonFiniteValues(): void
    {
        self::assertStringStartsWith('not checked: value out of range', Compute::verify('sum(v)', self::rows(1, INF), 1));
        self::assertStringStartsWith('not checked', Compute::verify('avg(v)', self::rows(NAN), 1));
    }

    public function testSumPast64BitsIsExactDigits(): void
    {
        self::assertSame('9223372036854775808', Compute::run('sum(v)', self::rows(PHP_INT_MAX, 1))->value);
        self::assertSame(PHP_INT_MAX, Compute::run('sum(v)', self::rows(PHP_INT_MAX, 5, -5))->value);
        self::assertSame(-1, Compute::run('sum(v)', self::rows(PHP_INT_MAX, PHP_INT_MIN))->value);
        self::assertSame('-18446744073709551616', Compute::run('sum(v)', self::rows(PHP_INT_MIN, PHP_INT_MIN))->value);
        $big = new BigInt('100000000000000000000');
        self::assertSame('100000000000000000001', Compute::run('sum(v)', self::rows($big, 1))->value);
        self::assertSame('100000000000000000000.5', Compute::run('sum(v)', self::rows($big, 0.5))->value);
        self::assertSame('passed', Compute::verify('sum(v)', self::rows(PHP_INT_MAX, 1), '9223372036854775808'));
        // 2^63 + 1000 has no float: the nearest one is a rounded total
        self::assertSame('9223372036854776808', Compute::run('sum(v)', self::rows(PHP_INT_MAX, 1001))->value);
        self::assertStringStartsWith('mismatch', Compute::verify('sum(v)', self::rows(PHP_INT_MAX, 1001), 9223372036854776808.0));
    }

    public function testDecimalsAddAsWritten(): void
    {
        self::assertSame(0.3, Compute::run('sum(v)', self::rows(0.1, 0.2))->value);
        self::assertSame(4.0, Compute::run('sum(v)', self::rows(1.5, 2.5))->value);
        self::assertSame(0.15, Compute::run('avg(v)', self::rows(0.1, 0.2))->value);
        self::assertSame(0.0, Compute::run('sum(v)', self::rows(0.1, -0.1))->value);
        // the mean of ints whose total passes 2^53 comes from the exact total
        self::assertSame(9007199254740993.0 / 1, Compute::run('avg(v)', self::rows(9007199254740993, 9007199254740993))->value);
    }

    public function testGroupScoresAndChecksUseExactTotals(): void
    {
        $data = [
            ['team' => 'A', 'v' => 100000000000000],
            ['team' => 'A', 'v' => 0.001],
            ['team' => 'A', 'v' => -100000000000000],
            ['team' => 'B', 'v' => 0.0005],
        ];
        self::assertSame('A', Compute::run('top group by team with sum(v)', $data)->value);
        self::assertSame('A', Compute::run('bottom group by team with avg(v)', $data)->value);
        $expr = 'sum(v) where team = "A"';
        self::assertSame(0.001, Compute::run($expr, $data)->value);
        self::assertSame('passed', Compute::verify($expr, $data, 0.001));
        self::assertStringStartsWith('mismatch', Compute::verify($expr, $data, 0));
        self::assertSame('passed', Compute::verify('avg(v) where team = "A"', $data, 0.0003333333333333333));
    }

    public function testBigIntCompares(): void
    {
        $rows = self::rows(new BigInt('100000000000000000000'), 5, new BigInt('-100000000000000000000'));
        self::assertSame(1, Compute::run('count where v > 99999999999999999999', $rows)->value);
        self::assertSame('100000000000000000000', (string) Compute::run('max(v)', $rows)->value);
        self::assertSame(3, Compute::run('count distinct(v)', $rows)->value);
    }

    public function testRowShapes(): void
    {
        $json = '[{"s":"x","n":1},{"s":"y","n":2},{"s":"x","n":3},{}]';
        $assoc = json_decode($json, true);
        $objects = json_decode($json);
        $decoded = JDogo::fromJson($json);
        foreach ([$assoc, $objects, $decoded] as $data) {
            self::assertSame(2, Compute::run('count where s = "x"', $data)->value);
            self::assertSame(6, Compute::run('sum(n)', $data)->value);
            self::assertSame(1, Compute::run('count where s is missing', $data)->value);
            self::assertSame('passed', Compute::verify('count where n is null', $data, 1));
        }
        self::assertSame(1, Compute::run('count', ['a' => 1])->value, 'one record is one row');
        self::assertFalse(Compute::run('count', 'text')->ok);
    }

    public function testStringsCompareAsText(): void
    {
        // PHP compares numeric strings as numbers with == and <; compute must not
        $rows = self::rows('10', '9', '1e1');
        self::assertSame(1, Compute::run('count where v = "10"', $rows)->value);
        self::assertSame('9', Compute::run('max(v)', $rows)->value);
        self::assertSame(2, Compute::run('count where v < "9"', $rows)->value);
    }

    public function testNeedRows(): void
    {
        self::assertTrue(Compute::isNeedRows('NEED_ROWS'));
        self::assertTrue(Compute::isNeedRows('`NEED_ROWS`'));
        self::assertTrue(Compute::isNeedRows('The answer is NEED_ROWS for this dataset'));
        self::assertTrue(Compute::isNeedRows('need_rows'));
        self::assertFalse(Compute::isNeedRows("count where status = 'ACTIVE'"));
        self::assertFalse(Compute::isNeedRows(null));
        self::assertFalse(Compute::isNeedRows(''));
        self::assertNull(Compute::parseAnswer('NEED_ROWS'));
    }

    public function testFullViewPrompt(): void
    {
        $rows = [['status' => 'SHIPPED', 'amount' => 10], ['status' => 'OPEN', 'amount' => null]];
        $prompt = Compute::prompt('How many shipped? Respond with only the number.', $rows, 'full');
        self::assertSame(Compute::INSTRUCTION . "\n\n"
            . "Data is a CSV table of all 2 rows (the complete result; nothing was left out): the first line (after '@')"
            . " names the columns, then one row per line. '~' is null.\n\n"
            . "Data (2 rows):\n@status,amount\nSHIPPED,10\nOPEN,~\n\nQuestion: How many shipped?", $prompt);
        self::assertSame($prompt, Compute::prompt('How many shipped?', json_decode((string) json_encode($rows)), 'full'));
        self::assertSame(Compute::prompt('q', $rows), Compute::prompt('q', $rows, 'schema'));
        $this->expectException(\InvalidArgumentException::class);
        Compute::prompt('q', $rows, 'rows');
    }

    /** The full view of the Python SDK, byte for byte (tests/compute_full_view_vectors.json). */
    public function testFullViewVectors(): void
    {
        $v = JDogo::fromJson((string) file_get_contents(__DIR__ . '/compute_full_view_vectors.json'));
        self::assertGreaterThan(10, count($v['cases']));
        foreach ($v['cases'] as $c) {
            self::assertSame(Compute::INSTRUCTION . "\n\n" . $c['prompt'], Compute::prompt($v['question'], $c['data'], 'full'), $c['name']);
        }
    }

    public function testPromptsAndGroupByDetection(): void
    {
        $rows = [['s' => 'x']];
        self::assertStringStartsWith(Compute::INSTRUCTION . "\n\nSchema:\nTable: 1 rows", Compute::prompt('How many? Respond with only the number.', $rows));
        self::assertStringEndsWith("\n\nQuestion: How many?", Compute::routingPrompt('How many? Answer only with a number.', $rows));
        self::assertTrue(Compute::isGroupByQuery('group by s with count'));
        self::assertTrue(Compute::isGroupByQuery('median(v)'));
        self::assertTrue(Compute::isGroupByQuery('ratio(count, count)'));
        self::assertFalse(Compute::isGroupByQuery('count'));
        self::assertFalse(Compute::isGroupByQuery('not an expression'));
    }

    public function testLimits(): void
    {
        $long = 'count where ' . implode(' and ', array_fill(0, 600, 'active = true'));
        $res = Compute::run($long, [['active' => true]]);
        self::assertFalse($res->ok);
        self::assertSame('Expression too long', $res->error);

        $deep = 'count where ' . str_repeat('(', 33) . 'active = true' . str_repeat(')', 33);
        self::assertSame('Expression nested too deeply', Compute::run($deep, [['active' => true]])->error);

        $huge = array_fill(0, 1_000_001, ['active' => true]);
        self::assertSame('Dataset exceeds maximum limit of 1,000,000 rows', Compute::run('count', $huge)->error);
        unset($huge);

        $proto = [];
        for ($q = 0; $q < 7; $q++) {
            $proto[] = ['active' => true, 'qty' => $q];
        }
        $million = [];
        $want = 0;
        for ($i = 0; $i < 1_000_000; $i++) {
            $million[] = $proto[$i % 7];
            $want += $i % 7;
        }
        $t0 = microtime(true);
        $res = Compute::run('sum(qty) where active = true', $million);
        $elapsed = microtime(true) - $t0;
        self::assertTrue($res->ok);
        self::assertSame($want, $res->value);
        self::assertLessThan(15.0, $elapsed, sprintf('1M-row filtered sum took %.1fs', $elapsed));
    }
}

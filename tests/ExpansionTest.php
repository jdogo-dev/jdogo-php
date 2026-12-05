<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\JDogo;
use JDogo\JsonObject;
use JDogo\LimitError;
use PHPUnit\Framework\TestCase;

enum ExpansionTestStatus: string
{
    case Open = 'open';
}

final class ExpansionTestPoint
{
    public function __construct(public int $x, public string $label)
    {
    }
}

final class ExpansionTestMoney implements \JsonSerializable
{
    public function __construct(private int $cents)
    {
    }

    public function jsonSerialize(): mixed
    {
        return sprintf('%d.%02d', intdiv($this->cents, 100), $this->cents % 100);
    }
}

/**
 * Spec 2.3.2 section 8: the expansion limit (expansion_vectors.json), the public limits, and objects nested in
 * lists and maps (3.0.0 crashed with a PHP Error for these).
 */
final class ExpansionTest extends TestCase
{
    private static function textOf(JsonObject $c): string
    {
        $text = (string) $c['text'];
        if ($c->has('repeat')) {
            $rep = $c['repeat'];
            $text .= str_repeat("\n" . $rep['line'], (int) $rep['count']);
        }
        return $text;
    }

    public function testEveryExpansionVector(): void
    {
        $cases = ConformanceTest::fixture('expansion_vectors.json')['cases'];
        self::assertGreaterThanOrEqual(30, count($cases));
        foreach ($cases as $c) {
            $limit = $c->has('options') ? (int) $c['options']['maxExpansion'] : JDogo::MAX_EXPANSION;
            if ($c->has('expected')) {
                self::assertTrue(JDogo::equal($c['expected'], JDogo::decode(self::textOf($c), maxExpansion: $limit)), (string) $c['name']);
            } else {
                try {
                    JDogo::decode(self::textOf($c), maxExpansion: $limit);
                    self::fail($c['name'] . ': no limit error');
                } catch (LimitError $e) {
                    self::assertStringContainsString('expansion', $e->getMessage(), (string) $c['name']);
                }
            }
        }
    }

    public function testCollectionLimitCanBeRaised(): void
    {
        $big = '@a' . str_repeat("\n1", 150000);
        $this->expectException(LimitError::class);
        try {
            self::assertCount(150000, JDogo::decode($big, maxCollection: 200000));
        } finally {
            JDogo::decode($big);
        }
    }

    public function testObjectsInsideListsAndMaps(): void
    {
        $rows = [new ExpansionTestPoint(1, 'a'), new ExpansionTestPoint(2, 'b')];
        self::assertSame("@x,label\n1,a\n2,b", JDogo::encode($rows));
        $back = JDogo::decode(JDogo::encode(['p' => new ExpansionTestPoint(1, 'a')]));
        self::assertSame(['p' => ['x' => 1, 'label' => 'a']], json_decode(JDogo::toJson($back), true));
        self::assertSame('{s:open}', JDogo::encode(['s' => ExpansionTestStatus::Open]));
        self::assertSame('[open,"19.99"]', JDogo::encode([ExpansionTestStatus::Open, new ExpansionTestMoney(1999)]));
        $when = new \DateTimeImmutable('2026-01-02T03:04:05.678+00:00');
        self::assertSame('{t:2026-01-02T03:04:05.678+00:00}', JDogo::encode(['t' => $when]));
    }
}

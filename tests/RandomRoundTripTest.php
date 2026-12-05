<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\BigInt;
use JDogo\JDogo;
use JDogo\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * Seeded random values aimed at the format's edges must read back as the same value in every mode, and
 * every text a reader accepts must be written back to text that reads as the same value.
 */
final class RandomRoundTripTest extends TestCase
{
    private const TRICKY = [
        'true', 'false', 'null', '~', '^', '007', '1e5', '.5', '-0', '0', '1.0', '-1', '+1', 'NaN', '', ' ',
        '  x  ', 'a b', 'ORD-0001', 'SKU-100', 'x,y', 'é', '東京', '١٢٣', '😀', "\u{0}", "\u{1f}", '"quoted"',
        'a\\b', '@id', '$ref', '=x', 'x=', '-', '.', 'e', '1e', '1.', '[a]', '{a:1}', '(x)', 'a;b', "line\nbreak",
        "tab\there", '2026-11-01T08:05:51Z', '2026-11-01T08:05:51.123Z', 'user_77', "\u{a0}x", "x\u{2028}", "\u{FEFF}x", '!JDOGO/2 @doc', 'ORD-~1', 'ORD-^1',
    ];

    /** @var list<string> */
    private static array $alphabet = [];

    private function int(int $n): int
    {
        return mt_rand(0, $n - 1);
    }

    private function float(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    private function str(): string
    {
        if ($this->float() < 0.4) {
            return self::TRICKY[$this->int(count(self::TRICKY))];
        }
        if (self::$alphabet === []) {
            self::$alphabet = (array) preg_split('//u', ",;[]{}()\"\\\n\r\t~^@\$+=:?#|/' abcXYZ019-_.é東😀", -1, PREG_SPLIT_NO_EMPTY);
        }
        $s = '';
        for ($i = $this->int(10); $i > 0; $i--) {
            $s .= self::$alphabet[$this->int(count(self::$alphabet))];
        }
        return $s;
    }

    private function scalar(): mixed
    {
        return match ($this->int(9)) {
            0 => null,
            1 => $this->int(2) === 1,
            2 => $this->int(200) - 50,
            3 => [1 << 31, PHP_INT_MIN, PHP_INT_MAX, 9007199254740993][$this->int(4)],
            4 => new BigInt(($this->int(2) === 1 ? '-' : '') . '1234567890123456789012345'),
            5 => [0.5, -0.25, 1e21, 1e-7, 5.0, 123.456, 1e300, -0.0][$this->int(8)],
            6 => $this->float() * 1000,
            default => $this->str(),
        };
    }

    private function value(int $depth): mixed
    {
        $k = $depth > 3 ? 0 : $this->int(10);
        if ($k < 4) {
            return $this->scalar();
        }
        if ($k < 7) {
            return $this->table($depth);
        }
        if ($k === 7) {
            $list = [];
            for ($i = $this->int(4); $i > 0; $i--) {
                $list[] = $this->value($depth + 1);
            }
            return $list;
        }
        $o = new JsonObject();
        for ($i = $this->int(4); $i > 0; $i--) {
            $o->set($this->str(), $this->value($depth + 1));
        }
        return $o;
    }

    /**
     * Rows that share columns, with constants, prefixes, sequences, nulls and missing cells.
     *
     * @return list<JsonObject>
     */
    private function table(int $depth): array
    {
        $n = 1 + $this->int(8);
        $cols = [];
        $styles = [];
        for ($i = 1 + $this->int(4); $i > 0; $i--) {
            $cols[] = $this->str();
            $styles[] = $this->int(6);
        }
        $rows = [];
        for ($row = 0; $row < $n; $row++) {
            $o = new JsonObject();
            foreach ($cols as $c => $name) {
                if ($this->float() <= 0.1) {
                    continue;
                }
                $o->set($name, match (true) {
                    $styles[$c] === 0 => 'ORD-' . (1000 + $row),
                    $styles[$c] === 1 => 1000 + $row * 3,
                    $styles[$c] === 2 => 'same',
                    $styles[$c] === 3 => ['a', 'b'][$this->int(2)],
                    $styles[$c] === 4 && $depth < 2 => $this->value($depth + 1),
                    default => $this->scalar(),
                });
            }
            $rows[] = $o;
        }
        return $rows;
    }

    public function testRandomValuesRoundTripInEveryMode(): void
    {
        mt_srand(1);
        for ($i = 0; $i < 3000; $i++) {
            $v = $this->value(0);
            $texts = [
                JDogo::encode($v),
                JDogo::encode($v, timeDeltas: true),
                JDogo::encodeReadable($v),
                JDogo::encodeReadable($v, denseRows: true),
                JDogo::encode($v, mode: JDogo::TYPED),
                JDogo::encodeValue($v),
            ];
            foreach ($texts as $text) {
                $back = JDogo::decode($text);
                self::assertTrue(JDogo::equal($v, $back), sprintf("value %s\nwritten %s\nread %s", JDogo::toJson($v), json_encode($text), JDogo::toJson($back)));
            }
        }
    }

    /**
     * Mutated documents: the reader either returns a value, which every encoder writes back to text that
     * reads as the same value, or throws its own error, never anything else.
     */
    public function testMutatedTextNeverCrashesTheReader(): void
    {
        mt_srand(2);
        $seeds = [
            "@id+,name^usr_,tags[]{k,v}\n1,a,[x;1]\n1,b,[]", "@{}a,b@x;y\nk,1,0", "@=a?{b},c=[1]\n(2)",
            "@:id,type\n1,click note=\"a b\" n=2", "@[]\n1,2\n3,4", "@ts+t3\n0\n1500", '{"a":[1,2.5,"x"]}',
            "!JDOGO/2 @doc\n[1]", "@a,b\n1|x", '~', '"\ud83d"', '1e999', "@a\n^", "@a^p\$s+\n1\n2",
        ];
        $alphabet = ",;[]{}()\"\\\n\r\t~^@\$+=:?|' ax19-.é";
        $accepted = 0;
        for ($i = 0; $i < 4000; $i++) {
            $text = $seeds[$this->int(count($seeds))];
            for ($m = 1 + $this->int(3); $m > 0; $m--) {
                $at = $this->int(strlen($text) + 1);
                $text = match ($this->int(3)) {
                    0 => substr($text, 0, $at) . $alphabet[$this->int(strlen($alphabet))] . substr($text, $at),
                    1 => substr($text, 0, $at) . substr($text, $at + 1),
                    default => substr($text, 0, $at) . substr($text, $at, 3) . substr($text, $at),
                };
            }
            try {
                $v = JDogo::decode($text);
            } catch (\JDogo\JDogoException) {
                continue;
            }
            $accepted++;
            foreach ([fn ($x) => JDogo::encode($x), fn ($x) => JDogo::encode($x, true), fn ($x) => JDogo::encodeReadable($x)] as $enc) {
                try {
                    $out = $enc($v);
                } catch (\JDogo\LimitError) {
                    continue; // nested deeper than MAX_DEPTH after 1.x reading
                }
                $back = JDogo::decode($out);
                self::assertTrue(JDogo::equal($v, $back), sprintf("%s read as %s, written as %s, read back as %s", json_encode($text), JDogo::toJson($v), json_encode($out), JDogo::toJson($back)));
            }
        }
        self::assertGreaterThan(100, $accepted);
    }
}

<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\BigInt;
use JDogo\JDogo;
use JDogo\JsonObject;
use JDogo\LimitError;
use JDogo\SyntaxError;
use PHPUnit\Framework\TestCase;

enum Status: string
{
    case Shipped = 'shipped';
}

final class Point implements \JsonSerializable
{
    public function __construct(private int $x, private int $y)
    {
    }

    public function jsonSerialize(): array
    {
        return ['x' => $this->x, 'y' => $this->y];
    }
}

final class Order
{
    public int $id = 7;
    public string $status = 'open';
    protected string $hidden = 'no';
    private string $secret = 'no';
}

final class JDogoTest extends TestCase
{
    public function testQuickStart(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'Ana', 'city' => 'Paris'],
            ['id' => 2, 'name' => 'Bo', 'city' => 'Oslo'],
        ];
        $text = JDogo::encode($rows);
        self::assertSame("@id,name,city\n1,Ana,Paris\n2,Bo,Oslo", $text);
        $back = JDogo::decode($text);
        self::assertIsList($back);
        self::assertInstanceOf(JsonObject::class, $back[0]);
        self::assertSame('Paris', $back[0]['city']);
        self::assertTrue(JDogo::equal($rows, $back));
    }

    public function testPhpValuesAreAccepted(): void
    {
        // Associative arrays and stdClass are objects with their keys in order; an empty array is a list.
        self::assertSame('{b:1,a:2}', JDogo::encodeValue(['b' => 1, 'a' => 2]));
        self::assertSame('{b:1,a:2}', JDogo::encodeValue((object) ['b' => 1, 'a' => 2]));
        self::assertSame('[]', JDogo::encodeValue([]));
        self::assertSame('{}', JDogo::encodeValue(new \stdClass()));
        self::assertSame('{}', JDogo::encodeValue(new JsonObject()));
        // Integer keys that are not 0..n-1 make an object; their names are strings.
        self::assertSame('{1:a,0:b}', JDogo::encodeValue([1 => 'a', 0 => 'b']));
        // A JsonObject keeps keys "0", "1" as an object, which a PHP list cannot.
        self::assertSame('{0:x,1:y}', JDogo::encodeValue(new JsonObject(['0' => 'x', '1' => 'y'])));
        self::assertSame('[x,y]', JDogo::encodeValue(['x', 'y']));
        // JsonSerializable, backed enums, public properties only, GMP when loaded.
        self::assertSame('{x:1,y:2}', JDogo::encodeValue(new Point(1, 2)));
        self::assertSame('shipped', JDogo::encodeValue(Status::Shipped));
        self::assertSame('{id:7,status:open}', JDogo::encodeValue(new Order()));
        self::assertSame('{a:18446744073709551616}', JDogo::encodeValue(['a' => new BigInt('18446744073709551616')]));
        if (extension_loaded('gmp')) {
            self::assertSame('18446744073709551616', JDogo::encodeValue(gmp_pow(2, 64)));
        }
        // Invalid UTF-8 becomes U+FFFD, one per run of bad bytes.
        self::assertSame("a\u{FFFD}(b", JDogo::encodeValue("a\xC3\x28b"));
        self::assertSame("a\u{FFFD}b", JDogo::encodeValue("a\xFF\xFEb"));
        $this->expectException(\InvalidArgumentException::class);
        JDogo::encode(fopen('php://memory', 'r'));
    }

    public function testDecodedObjectsKeepTheirShape(): void
    {
        $v = JDogo::decode('[{},{"1":"a","0":"b"},[]]');
        self::assertInstanceOf(JsonObject::class, $v[0]);
        self::assertCount(0, $v[0]);
        self::assertSame(['1', '0'], $v[1]->keys());
        self::assertSame('a', $v[1]['1']);
        self::assertSame('a', $v[1][1]);
        self::assertSame([], $v[2]);
        self::assertSame('[{},{"1":"a","0":"b"},[]]', json_encode($v));
        self::assertSame('[{},{"1":"a","0":"b"},[]]', JDogo::toJson($v));
        self::assertSame('[{},{1:a,0:b},[]]', JDogo::encode($v));
    }

    public function testJsonObject(): void
    {
        $o = JsonObject::of('b', 1, 'a', 2);
        $o->set('b', 3);
        $o['c'] = null;
        self::assertSame(['b', 'a', 'c'], $o->keys());
        self::assertSame([3, 2, null], $o->values());
        self::assertTrue($o->has('c'));
        self::assertTrue(isset($o['a']));
        self::assertFalse(isset($o['c'])); // isset() is false for null, as with arrays; has() sees the key
        self::assertSame('dflt', $o->get('zz', 'dflt'));
        self::assertNull($o['zz']);
        unset($o['a']);
        $o->remove('c');
        self::assertSame(['b' => 3], iterator_to_array($o));
        self::assertSame(['b' => 3], $o->toArray());
        self::assertCount(1, $o);
        self::assertSame('{"b":3}', json_encode($o));
        self::assertSame('{}', json_encode(new JsonObject()));
        $this->expectException(\InvalidArgumentException::class);
        JsonObject::of('a');
    }

    public function testJsonObjectNeedsAKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $o = new JsonObject();
        $o[] = 1;
    }

    public function testBigInt(): void
    {
        self::assertSame(5, BigInt::of('005'));
        self::assertSame(PHP_INT_MIN, BigInt::of('-9223372036854775808'));
        $b = BigInt::of('-0009223372036854775809');
        self::assertInstanceOf(BigInt::class, $b);
        self::assertSame('-9223372036854775809', (string) $b);
        self::assertTrue($b->isNegative());
        self::assertSame('"-9223372036854775809"', json_encode($b));
        self::assertSame('0', (new BigInt('-000'))->digits);
        $this->expectException(\InvalidArgumentException::class);
        new BigInt('1.5');
    }

    public function testNumbers(): void
    {
        $cases = [
            [5.0, '5'], [-0.0, '0'], [0.5, '.5'], [-0.25, '-.25'], [1e21, '1e+21'], [1e-7, '1e-7'],
            [1.5e300, '1.5e+300'], [123456789012345.0, '123456789012345'], [1e15, '1000000000000000'],
            [0.000001, '.000001'], [5e-324, '5e-324'], [0.1 + 0.2, '.30000000000000004'],
            [new BigInt('1180591620717411303424'), '1180591620717411303424'], [NAN, 'null'], [-INF, 'null'],
            [PHP_INT_MIN, '-9223372036854775808'],
        ];
        foreach ($cases as [$in, $want]) {
            self::assertSame($want, JDogo::encodeValue($in));
        }
        self::assertSame('[0.5,5.0,1.0E7,-0.0,1.0E-4,0.001]', JDogo::encodeReadable([0.5, 5.0, 1e7, -0.0, 0.0001, 0.001]));
        $v = JDogo::decode('[1e-400,9223372036854775808,-9223372036854775808,007,-0,88.0]');
        self::assertSame(0.0, $v[0]);
        self::assertInstanceOf(BigInt::class, $v[1]);
        self::assertSame(PHP_INT_MIN, $v[2]);
        self::assertSame(7, $v[3]);
        self::assertSame(0, $v[4]);
        self::assertSame(88.0, $v[5]);
    }

    public function testShortestDigitsDoNotDependOnIniSettings(): void
    {
        $old = ini_get('serialize_precision');
        try {
            foreach (['17', '10', '-1'] as $p) {
                ini_set('serialize_precision', $p);
                self::assertSame('[.1,.30000000000000004,1e+21,5e-324,1.7976931348623157e+308]', JDogo::encode([0.1, 0.1 + 0.2, 1e21, 5e-324, PHP_FLOAT_MAX]));
            }
        } finally {
            ini_set('serialize_precision', (string) $old);
        }
    }

    public function testEquality(): void
    {
        $big = new BigInt('9223372036854775808');
        $cases = [
            [5, 5.0, true], [5, 5.5, false], [$big, 9223372036854775808.0, true], [$big, PHP_INT_MAX, false],
            [NAN, NAN, false], [INF, $big, false], [-INF, -5, false], ['1', 1, false], [null, null, true],
            [[1, 'x'], [1.0, 'x'], true], [JsonObject::of('a', 1, 'b', 2), JsonObject::of('b', 2, 'a', 1), false],
            [new BigInt('-99999999999999999999'), -1e20, false], [new BigInt('100000000000000000000'), 1e20, true],
            [5, 5.5, false], [6, 5.5, false], [-6, -5.5, false], [[1], [1, 2], false], [[], new JsonObject(), false],
            [JsonObject::of('a', 1), JsonObject::of('a', 1, 'b', 2), false], [true, 1, false],
        ];
        foreach ($cases as $i => [$a, $b, $want]) {
            self::assertSame($want, JDogo::equal($a, $b), "case $i");
        }
        self::assertFalse(JDogo::equal(fopen('php://memory', 'r'), 1));
    }

    public function testStringsRoundTrip(): void
    {
        $strings = ['', ' x', 'x ', 'true', '~', '^', '@x', '007', '1e5', 'a,b', '[x]', '{a:1}', "line\nbreak",
            "\x08\x0C\x01", 'é東😀', 'a\\b', '"q"', 'x=y', '$ref', '(x)', 'a;b', "\u{2028}", "\u{FEFF}x", '!JDOGO/2 @doc', '~x', '^x'];
        foreach ($strings as $s) {
            $rows = [['v' => $s], ['v' => $s], ['v' => 'other']];
            foreach (['encode', 'encodeReadable', 'encodeValue', 'encodeTyped'] as $fn) {
                $text = JDogo::$fn($rows);
                self::assertTrue(JDogo::equal($rows, JDogo::decode($text)), "$fn " . json_encode($s) . ': ' . json_encode($text));
            }
            self::assertSame($s, JDogo::decode(JDogo::encodeValue($s)));
            self::assertSame($s, JDogo::decode(JDogo::encode($s)));
        }
    }

    public function testSurrogateEscapes(): void
    {
        self::assertSame("😀 \u{FFFD} x", JDogo::decode('"\ud83d\ude00 \ud83d x"'));
        self::assertSame("\u{FFFD}", JDogo::fromJson('"\udc00"'));
    }

    public function testDittoAndDifferences(): void
    {
        $cities = ['Berlin', 'Paris', 'Rome'];
        $rows = [];
        for ($i = 0; $i < 7; $i++) {
            $rows[] = ['id' => 1000 + $i, 'city' => $cities[$i % 3] . str_repeat('x', $i), 'n' => $i >= 5 ? 7 : 42];
        }
        $text = JDogo::encode($rows);
        self::assertSame("@id+,city,n\n1000,Berlin,42\n1,Parisx,^\n1,Romexx,^\n1,Berlinxxx,^\n1,Parisxxxx,^\n1,Romexxxxx,7\n1,Berlinxxxxxx,7", $text);
        self::assertTrue(JDogo::equal($rows, JDogo::decode($text)));
    }

    public function testDifferencesNeverOverflow(): void
    {
        $rows = [];
        foreach ([PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX, PHP_INT_MIN, 0] as $x) {
            $rows[] = ['n' => $x];
        }
        $text = JDogo::encode($rows);
        self::assertStringNotContainsString('+', $text);
        self::assertTrue(JDogo::equal($rows, JDogo::decode($text)));
        $this->expectException(SyntaxError::class);
        JDogo::decode("@n+\n9223372036854775807\n1");
    }

    public function testTimeColumns(): void
    {
        $rows = [['ts' => '2026-11-01T08:05:51Z'], ['ts' => '2026-11-01T08:05:52Z'], ['ts' => '2026-11-01T09:00:00Z']];
        $text = JDogo::encode($rows, timeDeltas: true);
        self::assertStringStartsWith('@ts+t', $text);
        self::assertTrue(JDogo::equal($rows, JDogo::decode($text)));
        self::assertSame(['0001-01-01T00:00:00.000Z'], array_map(fn ($r) => $r['ts'], JDogo::decode("@ts+t3\n-62135596800000")));
        foreach (["@ts+t\n-62135596801", "@ts+t3\n253402300800000", "@ts^x+t\n1", "@ts+t+\n1"] as $bad) {
            try {
                JDogo::decode($bad);
                self::fail("want an error for $bad");
            } catch (SyntaxError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testErrors(): void
    {
        try {
            JDogo::decode("@a,b\n1");
            self::fail('a cut-off row is an error');
        } catch (SyntaxError $e) {
            self::assertStringContainsString('Invalid JDogo document at offset', $e->getMessage());
        }
        try {
            JDogo::decode('[1,');
            self::fail('want an error');
        } catch (SyntaxError $e) {
            self::assertSame(3, $e->offset);
        }
        foreach ([str_repeat('[', 65) . str_repeat(']', 65), '@a' . str_repeat('{b', 64) . str_repeat('}', 64) . "\n1"] as $deep) {
            try {
                JDogo::decode($deep);
                self::fail('want a LimitError for depth');
            } catch (LimitError) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            JDogo::decode('[1,2,3]', maxCollection: 2);
            self::fail('want a LimitError for size');
        } catch (LimitError) {
            $this->addToAssertionCount(1);
        }
        try {
            JDogo::decode('[[1]]', maxDepth: 1);
            self::fail('want a LimitError for depth 1');
        } catch (LimitError) {
            $this->addToAssertionCount(1);
        }
        $deep = 'x';
        for ($i = 0; $i < 65; $i++) {
            $deep = [$deep];
        }
        try {
            JDogo::encode($deep);
            self::fail('the encoder refuses what readers would refuse');
        } catch (LimitError) {
            $this->addToAssertionCount(1);
        }
        foreach (['[1,', '01', '1 2', '{"a":}', '{"a" 1}', '[1,]', '"a', "\"\x01\"", '"\x"', '"\u12"', 'tru', '1e999', '{1:2}', '[' . str_repeat('[', 1001)] as $bad) {
            try {
                JDogo::fromJson($bad);
                self::fail("fromJson($bad) should fail");
            } catch (SyntaxError) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['[1,,2]', '[1,]', '{a:}', '{a:1,}', "@a,b\n1,2,3", "@=a\n1\n2", '@=a', "@a@x\n1", "@a@x\nq", "@a+\nx", '"\q"', '"abc', '"\u00g0"', '"\\', '1e999', "@a\n\"x", "@:\n=1", "@[]\n1,", '@a,,b', '{a:1} x', "@a?{b}\n(1", "@a[]?{b}\n[1]"] as $bad) {
            try {
                $got = JDogo::decode($bad);
                self::fail('decode(' . json_encode($bad) . ') should fail, got ' . JDogo::toJson($got));
            } catch (SyntaxError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDocumentKinds(): void
    {
        $cases = [
            ["@{}a,b\nk1,1,2\nk2,3,4", '{"k1":{"a":1,"b":2},"k2":{"a":3,"b":4}}'],
            ["@=a,b{c,d}\n1,2,3", '{"a":1,"b":{"c":2,"d":3}}'],
            ["@[]\n1,2\nx,~", '[[1,2],["x",null]]'],
            ["@:id,type\n1,click note=\"a b\" n=2 tags=[1,2]\n2,view", '[{"id":1,"type":"click","note":"a b","n":2,"tags":[1,2]},{"id":2,"type":"view"}]'],
            ["@a?{b},c[]?{d},e[]{f,g}\n(1),[(2);~],[3,4;5,6]\n~,~,~\n,,", '[{"a":{"b":1},"c":[{"d":2},null],"e":[{"f":3,"g":4},{"f":5,"g":6}]},{"a":null,"c":null,"e":null},{}]'],
            ["@a^usr_\$@x.io+,b@p;q,c=[1]\n1,0\n2,1", '[{"a":"usr_1@x.io","b":"p","c":[1]},{"a":"usr_3@x.io","b":"q","c":[1]}]'],
            ["@a\r\nx\r\n^\r\n", '[{"a":"x"},{"a":"x"}]'],
            ["\u{FEFF}  {a: [1 ; 2], \"b c\": \"\\u00e9\"}  ", '{"a":[1,2],"b c":"é"}'],
            ["@a,b\n  x  , \"y\" ", '[{"a":"x","b":"y"}]'],
            [" \n ", 'null'],
        ];
        foreach ($cases as [$text, $json]) {
            self::assertSame($json, JDogo::toJson(JDogo::decode($text)), json_encode($text));
        }
    }

    public function testTyped(): void
    {
        self::assertSame("!JDOGO/2 @mode TYPED\nnull", JDogo::encode(null, mode: JDogo::TYPED));
        self::assertSame("!JDOGO/2 @doc\n{a:1}", JDogo::encode(['a' => 1], mode: JDogo::TYPED));
        $old = "!JDOGO/2 @mode TYPED\n@fields id:int32,name:string\n1|Ana\n2|B\\|o";
        self::assertSame('[{"id":1,"name":"Ana"},{"id":2,"name":"B|o"}]', JDogo::toJson(JDogo::decode($old)));
        self::assertSame('{"a":1}', JDogo::toJson(JDogo::decode("  !JDOGO/2 @mode TYPED\n{a=1}")));
        self::assertSame('"x\ny"', JDogo::toJson(JDogo::decode("!JDOGO/2 @mode TYPED\nx\\ny")));
    }

    public function testLegacy(): void
    {
        $cases = [
            ["@id,name\n1|Ana\n2|Bo", '[{"id":1,"name":"Ana"},{"id":2,"name":"Bo"}]'],
            ["@id,name\n1|Ana", '{"id":1,"name":"Ana"}'],
            ["@a\nnull\n{x=1,y}|", '[null,{"a":{"x":1,"y":null}}]'],
            ['@empty[]', '[]'],
            ['@nulls[2]', '[null,null]'],
            ['@nulls[x]', '[]'],
            ["@a,b\n[1,[2]]|\"\"", '{"a":[1,[2]],"b":""}'],
            ["@a,b\n1e999|x", null],
        ];
        foreach ($cases as [$text, $json]) {
            try {
                $got = JDogo::toJson(JDogo::decode($text));
            } catch (SyntaxError) {
                $got = null;
            }
            self::assertSame($json, $got, json_encode($text));
        }
        try {
            JDogo::decode('@nulls[5]', maxCollection: 3);
            self::fail('want a LimitError');
        } catch (LimitError) {
            $this->addToAssertionCount(1);
        }
    }

    public function testReadableOptions(): void
    {
        $rows = [];
        foreach (['ORD-1001', 'ORD-1002', 'ORD-1003', 'ORD-1004'] as $i => $o) {
            $rows[] = ['n' => $i, 'order' => $o . 'x'];
        }
        self::assertStringStartsWith('@n,order^ORD-', JDogo::encodeReadable($rows));
        self::assertStringStartsWith("@n,order\n", JDogo::encodeReadable($rows, 'Where is ORD-1002x?'));
        $sparse = [];
        for ($i = 0; $i < 4; $i++) {
            $sparse[] = ['id' => $i, "f$i" => 'x', 'g' . $i => 'y'];
        }
        self::assertStringStartsWith('@:id', JDogo::encodeReadable($sparse));
        self::assertStringStartsWith('@id,', JDogo::encodeReadable($sparse, denseRows: true));
    }

    /**
     * Column choices that match the Java codec byte for byte (expected strings are Java's own output): a
     * letter before a prefix digit is one UTF-16 unit (never half of 𝐀), the digit is any Unicode Nd ('٣',
     * not '²'), a no-break space is not whitespace, and a non-empty value costs at least one token.
     */
    public function testColumnChoicesMatchJava(): void
    {
        $cases = [
            [['𝐀1', '𝐀2', '𝐀3'], "@c\n𝐀1\n𝐀2\n𝐀3"],
            [['ab٣', 'ab٤', 'ab٥'], "@c^ab\n٣\n٤\n٥"],
            [['xé²1', 'xé²2', 'xé²3'], "@c\nxé²1\nxé²2\nxé²3"],
            [['é-', 'é-', "é-\u{a0}"], "@c^é-\n\"\"\n\"\"\n\u{a0}"],
            [[' é_', ' é_', ' ', ' '], "@c@\" é_\";\" \"\n0\n0\n1\n1"],
        ];
        foreach ($cases as [$col, $want]) {
            $rows = array_map(fn ($s) => ['c' => $s], $col);
            $got = JDogo::encode($rows);
            self::assertSame($want, $got);
            self::assertTrue(JDogo::equal($rows, JDogo::decode($got)));
        }
    }
}

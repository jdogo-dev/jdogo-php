<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\BigInt;
use JDogo\JDogo;
use JDogo\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * Every shared vector in jdogo-spec/fixtures that applies to the codec. A case one SDK fails is a bug in
 * that SDK or in the spec, never something to skip. The fixtures come from the 'spec' git submodule, or
 * from the directory JDOGO_SPEC_DIR names. They are read with JDogo::fromJson, which keeps key order,
 * '{}' and big integers exactly.
 */
final class ConformanceTest extends TestCase
{
    public static function fixture(string $name): mixed
    {
        $dir = getenv('JDOGO_SPEC_DIR') ?: __DIR__ . '/../spec';
        $path = $dir . '/fixtures/' . $name;
        if (!is_file($path)) {
            self::fail("missing $path: run 'git submodule update --init' or set JDOGO_SPEC_DIR");
        }
        return JDogo::fromJson((string) file_get_contents($path));
    }

    /** @return list<mixed> */
    private static function cases(mixed $v, string $key = ''): array
    {
        return $key === '' ? $v : $v->get($key);
    }

    private static function assertSameValue(mixed $want, mixed $got, string $id): void
    {
        self::assertTrue(
            JDogo::equal($want, $got),
            sprintf("%s:\nwant %.300s\ngot  %.300s", $id, JDogo::toJson($want), JDogo::toJson($got))
        );
    }

    public function testEncodeVectors(): void
    {
        $vectors = self::cases(self::fixture('conformance_encode_vectors.json'));
        self::assertGreaterThanOrEqual(200, count($vectors));
        $variants = 0;
        foreach ($vectors as $vec) {
            $id = $vec->get('id');
            $data = $vec->get('data');
            self::assertSame($vec->get('compact'), JDogo::encode($data), "$id: compact bytes");
            self::assertSameValue($data, JDogo::decode($vec->get('compact')), "$id (decode compact)");
            foreach ($vec->get('variants') as $variant) {
                $q = $variant->get('question');
                self::assertSame($variant->get('legible_keys'), JDogo::encodeReadable($data, $q), "$id: readable bytes (question $q)");
                self::assertSame($variant->get('dense'), JDogo::encodeReadable($data, $q, denseRows: true), "$id: dense bytes (question $q)");
                self::assertSameValue($data, JDogo::decode($variant->get('legible_keys')), "$id (decode readable)");
                $variants++;
            }
        }
        self::assertGreaterThan(200, $variants);
    }

    public function testConformanceRoundTrip(): void
    {
        foreach (self::cases(self::fixture('conformance_tests.json')) as $vec) {
            $id = $vec->get('id');
            $data = $vec->get('data');
            self::assertSameValue($data, JDogo::decode(JDogo::encode($data)), $id);
            self::assertSameValue($data, JDogo::decode(JDogo::encode($data, mode: JDogo::TYPED)), "$id (typed)");
        }
    }

    public function testWireVectors(): void
    {
        foreach (self::cases(self::fixture('conformance_wire_vectors.json')) as $vec) {
            self::assertSameValue($vec->get('data'), JDogo::decode($vec->get('wire')), $vec->get('id'));
        }
    }

    public function testValueVectors(): void
    {
        $f = self::fixture('value_vectors.json');
        foreach (self::cases($f, 'standalone') as $c) {
            $got = JDogo::encodeValue($c->get('value'));
            self::assertSame($c->get('standalone'), $got, $c->get('name'));
            self::assertSameValue($c->get('value'), JDogo::decode($got), $c->get('name') . ' (read back)');
        }
        foreach (self::cases($f, 'decode') as $c) {
            self::assertSameValue($c->get('expected'), JDogo::decode($c->get('text')), $c->get('name'));
        }
    }

    /** {"$num": "NaN"} and the like as the float JSON cannot hold. */
    private static function special(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map([self::class, 'special'], $v);
        }
        if ($v instanceof JsonObject) {
            if (count($v) === 1 && $v->has('$num')) {
                return match ($v->get('$num')) {
                    'NaN' => NAN,
                    'Infinity' => INF,
                    '-Infinity' => -INF,
                };
            }
            $out = new JsonObject();
            foreach ($v as $k => $e) {
                $out->set($k, self::special($e));
            }
            return $out;
        }
        return $v;
    }

    public function testNumberVectors(): void
    {
        $f = self::fixture('number_vectors.json');
        foreach (self::cases($f, 'encode') as $c) {
            self::assertSame($c->get('expected'), JDogo::encode(self::special($c->get('value'))), $c->get('name'));
        }
        foreach (self::cases($f, 'decode') as $c) {
            $name = $c->get('name');
            if ($c->get('error') !== null) {
                try {
                    $got = JDogo::decode($c->get('text'));
                    self::fail("$name: want error, got " . JDogo::toJson($got));
                } catch (\JDogo\SyntaxError $e) {
                    self::assertStringContainsString($c->get('error'), $e->getMessage(), $name);
                }
                continue;
            }
            $got = JDogo::decode($c->get('text'));
            if ($c->get('exact') !== null) {
                self::assertInstanceOf(BigInt::class, $got, $name);
                self::assertSame($c->get('exact'), $got->digits, $name);
            } else {
                self::assertSameValue($c->get('equals'), $got, $name);
            }
        }
    }

    public function testReadVectors(): void
    {
        foreach (self::cases(self::fixture('read_vectors.json'), 'cases') as $c) {
            $name = $c->get('name');
            if ($c->get('expected') === 'error') {
                $this->assertThrowsJDogo(fn () => JDogo::decode($c->get('text')), $name);
                continue;
            }
            self::assertSameValue($c->get('expected'), JDogo::decode($c->get('text')), $name);
        }
    }

    public function testTimeVectors(): void
    {
        $f = self::fixture('time_vectors.json');
        foreach (self::cases($f, 'encode') as $c) {
            $name = $c->get('name');
            $got = JDogo::encode($c->get('value'), timeDeltas: true);
            self::assertSame($c->get('expected'), $got, $name);
            self::assertSameValue($c->get('value'), JDogo::decode($got), "$name (decode)");
            self::assertStringNotContainsString('+t', JDogo::encode($c->get('value')), "$name: time columns without the option");
        }
        foreach (self::cases($f, 'decode') as $c) {
            self::assertSameValue($c->get('expected'), JDogo::decode($c->get('text')), $c->get('name'));
        }
        foreach (self::cases($f, 'invalid') as $c) {
            $e = $this->assertThrowsJDogo(fn () => JDogo::decode($c->get('text')), $c->get('name'));
            if (($c->get('error') ?? '') !== '') {
                self::assertStringContainsString($c->get('error'), $e->getMessage(), $c->get('name'));
            }
        }
    }

    /**
     * The shared reader edge cases (1.x text, escapes, every document kind, CRLF, malformed input), then
     * tests/read_edge_cases_extra.json: cases where the spec leaves the result open and this SDK reads as
     * Python, TypeScript and Go do (typed text, 1.x details, 1e-400).
     */
    public function testReadEdgeCases(): void
    {
        $shared = self::cases(self::fixture('read_edge_cases.json'), 'cases');
        $extra = self::cases(JDogo::fromJson((string) file_get_contents(__DIR__ . '/read_edge_cases_extra.json')), 'cases');
        self::assertCount(63, $shared);
        self::assertCount(17, $extra);
        foreach (array_merge($shared, $extra) as $c) {
            $name = $c->get('name');
            if ($c->get('error') === true) {
                $this->assertThrowsJDogo(fn () => JDogo::decode($c->get('text')), $name);
                continue;
            }
            self::assertSameValue($c->get('expected'), JDogo::decode($c->get('text')), $name);
        }
    }

    /** Spec 2.3.1 section 7: values every writer must write so that the default reader gives them back. */
    public function testRoundTripVectors(): void
    {
        $f = self::fixture('round_trip_vectors.json');
        $encode = self::cases($f, 'encode');
        self::assertNotEmpty($encode);
        foreach ($encode as $c) {
            $name = $c->get('name');
            $value = $c->get('value');
            $got = match ($c->get('mode')) {
                'compact' => JDogo::encode($value),
                'readable' => JDogo::encodeReadable($value),
                'value' => JDogo::encodeValue($value),
            };
            self::assertSame($c->get('expected'), $got, $name);
            self::assertSameValue($value, JDogo::decode($got), "$name (read back)");
        }
        foreach (self::cases($f, 'decode') as $c) {
            self::assertSameValue($c->get('expected'), JDogo::decode($c->get('text')), $c->get('name'));
        }
    }

    private function assertThrowsJDogo(callable $fn, string $name): \JDogo\JDogoException
    {
        try {
            $got = $fn();
        } catch (\JDogo\JDogoException $e) {
            $this->addToAssertionCount(1);
            return $e;
        }
        self::fail("$name: want an error, got " . JDogo::toJson($got));
    }
}

<?php

declare(strict_types=1);

namespace JDogo\Tests;

use JDogo\JDogo;
use JDogo\JDogoException;
use JDogo\JsonObject;
use JDogo\LimitError;
use JDogo\SyntaxError;
use PHPUnit\Framework\TestCase;

/**
 * The shared 3.0 API vectors (spec fixtures/api_vectors.json): the same encode and decode results in
 * every JDogo SDK.
 */
final class ApiVectorsTest extends TestCase
{
    /** @return list<JsonObject> */
    private static function section(string $name): array
    {
        $root = ConformanceTest::fixture('api_vectors.json');
        self::assertInstanceOf(JsonObject::class, $root);
        $cases = $root->get($name);
        self::assertIsArray($cases);
        self::assertNotEmpty($cases, $name);
        return $cases;
    }

    private static function assertKind(string $kind, \Throwable $e, string $name): void
    {
        $ok = match ($kind) {
            'decode' => $e instanceof SyntaxError,
            'limit' => $e instanceof LimitError,
            'argument' => $e instanceof \InvalidArgumentException,
            default => false,
        };
        self::assertTrue($ok, "$name: want a $kind error, got " . $e::class . ': ' . $e->getMessage());
    }

    public function testEncode(): void
    {
        foreach (self::section('encode') as $c) {
            $name = (string) $c->get('name');
            $text = JDogo::encode($c->get('value'), $c->get('timeDeltas') === true, (string) $c->get('mode'));
            self::assertSame($c->get('expected'), $text, $name);
            self::assertTrue(JDogo::equal($c->get('value'), JDogo::decode($text)), "$name: decode");
        }
    }

    public function testEncodeErrors(): void
    {
        foreach (self::section('encodeErrors') as $c) {
            $name = (string) $c->get('name');
            $value = $c->get('value');
            if ($c->has('nest')) {
                $value = 1;
                for ($i = 0; $i < (int) $c->get('nest'); $i++) {
                    $value = [$value];
                }
            }
            try {
                JDogo::encode($value, $c->get('timeDeltas') === true, (string) $c->get('mode'));
                self::fail("$name: want an error");
            } catch (\Throwable $e) {
                if ($e instanceof \PHPUnit\Framework\AssertionFailedError) {
                    throw $e;
                }
                self::assertKind((string) $c->get('error'), $e, $name);
            }
        }
    }

    public function testDecode(): void
    {
        foreach (self::section('decode') as $c) {
            $name = (string) $c->get('name');
            $got = JDogo::decode((string) $c->get('text'));
            self::assertTrue(JDogo::equal($c->get('expected'), $got), "$name: got " . JDogo::toJson($got));
        }
    }

    public function testDecodeErrors(): void
    {
        foreach (self::section('decodeErrors') as $c) {
            $name = (string) $c->get('name');
            try {
                JDogo::decode((string) $c->get('text'));
                self::fail("$name: want an error");
            } catch (JDogoException $e) {
                self::assertKind((string) $c->get('error'), $e, $name);
            }
        }
    }

    public function testTheTwoXNamesStillWorkUntil31(): void
    {
        self::assertSame(JDogo::encode(['a' => 1], mode: JDogo::TYPED), JDogo::encodeTyped(['a' => 1]));
        self::assertTrue(JDogo::equal(JDogo::decode("@id\n1\n2"), JDogo::read("@id\n1\n2")));
    }

    public function testDocumentOnlyKeepsThe2xDecode(): void
    {
        foreach ([JDogo::encode(['a' => 1], mode: JDogo::TYPED), "@id,name\n1|Ana", '@'] as $text) {
            JDogo::decode($text);
            try {
                JDogo::decode($text, documentOnly: true);
                self::fail("$text: want a SyntaxError");
            } catch (SyntaxError) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('[{"id":1}]', JDogo::toJson(JDogo::decode("@id\n1", documentOnly: true)));
    }
}

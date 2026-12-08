<?php

declare(strict_types=1);

namespace JDogo;

use JDogo\Internal\Decoder;
use JDogo\Internal\Encoder;
use JDogo\Internal\Legacy;
use JDogo\Internal\Readable;
use JDogo\Internal\Text;
use JDogo\Internal\Value;

/**
 * JDogo reads and writes JDogo, a compact, lossless text format for JSON-like data, aimed at LLM prompts
 * and APIs. This package implements JDogo spec 2.3.2 and writes the same bytes as the Java, Python,
 * TypeScript, Go, Dart and Swift SDKs on every shared conformance vector.
 *
 *     $text = JDogo::encode([
 *         ['id' => 1, 'name' => 'Ana', 'city' => 'Paris'],
 *         ['id' => 2, 'name' => 'Bo', 'city' => 'Oslo'],
 *     ]);                         // "@id,name,city\n1,Ana,Paris\n2,Bo,Oslo"
 *     $back = JDogo::decode($text);  // a list of two JsonObject rows
 *     JDogo::encode($rows, mode: JDogo::READABLE); // full keys and values, for logs
 *
 * Decoded values: null, bool, string, int, BigInt (integers beyond 64 bits), float, list (a PHP list)
 * and JsonObject (an object that keeps its key order; also `{}`). The encoders also accept associative
 * arrays and stdClass as objects (keys in their order; an empty array is the list `[]`), other objects
 * by their public properties, JsonSerializable, backed enums and GMP numbers.
 */
final class JDogo
{
    /** The JDogo specification this package implements. */
    public const SPEC_VERSION = '2.3.2';

    /** This package's version. */
    public const VERSION = '3.0.2';

    /**
     * The default reader limits, the same in every SDK: documents nested deeper than 64 levels or holding
     * more than 100,000 items in one list are refused. The encoders refuse values nested deeper than
     * MAX_DEPTH, so they never write text a reader would reject.
     */
    public const MAX_DEPTH = 64;
    public const MAX_COLLECTION = 100_000;
    /** Characters (bytes) a document may copy through column constants, dictionaries, prefixes, suffixes and '^' cells (spec 2.3.2). */
    public const MAX_EXPANSION = 50_000_000;

    /** The forms encode() writes, the same three in every JDogo SDK: the smallest lossless text (default). */
    public const COMPACT = 'compact';

    /** Full key names and values, for logs and prompts (encodeReadable() without its options). */
    public const READABLE = 'readable';

    /** The compact text after a '!JDOGO/2 @doc' line. */
    public const TYPED = 'typed';

    private function __construct()
    {
    }

    // ------------------------------------------------------------------ writing

    /**
     * The JDogo text for $value, by default the compact document: the lossless default format, the same
     * bytes the other SDKs write. decode() gives the value back.
     *
     * @param bool $timeDeltas write columns of canonical UTC timestamps ('2026-11-01T08:05:51Z', or with
     *   exactly three fraction digits) as '+t' / '+t3' differences (spec 2.2), in COMPACT mode only.
     *   Readers that only know spec 2.1 reject such documents, so turn it on once every reader is on 2.2.
     * @param string $mode self::COMPACT (default), self::READABLE or self::TYPED, as in every JDogo SDK
     * @throws LimitError when $value nests deeper than MAX_DEPTH
     * @throws \InvalidArgumentException for an unknown mode, or $timeDeltas with a mode other than COMPACT
     */
    public static function encode(mixed $value, bool $timeDeltas = false, string $mode = self::COMPACT): string
    {
        if (!in_array($mode, [self::COMPACT, self::READABLE, self::TYPED], true)) {
            throw new \InvalidArgumentException("unknown mode '$mode': use compact, readable or typed");
        }
        if ($timeDeltas && $mode !== self::COMPACT) {
            throw new \InvalidArgumentException('timeDeltas works with mode compact only');
        }
        $n = Value::normalize($value, 0, self::MAX_DEPTH);
        return match ($mode) {
            self::READABLE => Readable::encode($n, '', false),
            self::TYPED => $value === null
                ? Legacy::TYPED_V1_HEADER . "\nnull"
                : Legacy::TYPED_DOC_MARKER . "\n" . Encoder::compact($n, false),
            default => Encoder::compact($n, $timeDeltas),
        };
    }

    /**
     * Typed JDogo: the line '!JDOGO/2 @doc' followed by the compact document. null is written as
     * '!JDOGO/2 @mode TYPED' and a line 'null', as Java writes it.
     *
     * @deprecated 3.0 use encode($value, mode: JDogo::TYPED); kept until 3.1
     */
    public static function encodeTyped(mixed $value, bool $timeDeltas = false): string
    {
        $text = self::encode($value, $timeDeltas);
        if ($value === null) {
            return Legacy::TYPED_V1_HEADER . "\nnull";
        }
        return Legacy::TYPED_DOC_MARKER . "\n" . $text;
    }

    /**
     * One value on one line, readable on its own (spec 2.1 section 2): a context value or a tool payload.
     * A string that would start a document, or read as another type, is quoted.
     */
    public static function encodeValue(mixed $value): string
    {
        return Encoder::inline(Value::normalize($value, 0, self::MAX_DEPTH), false, true);
    }

    /**
     * Readable JDogo: full key names and values, with no differences, dictionaries or ditto marks. Larger
     * than encode()'s output but easy to read in logs and prompts; every reader decodes it. The same
     * bytes as Java's DocCodec.encodeLegibleKeys, Python's encode_readable and TypeScript's encodeReadable.
     *
     * @param string|null $question keeps columns verbatim when the question quotes one of their values,
     *   so a model can match the text it was asked about
     * @param bool $denseRows keeps wide sparse rows as one table instead of '@:' record lines
     */
    public static function encodeReadable(mixed $value, ?string $question = null, bool $denseRows = false): string
    {
        return Readable::encode(Value::normalize($value, 0, self::MAX_DEPTH), Text::valid($question ?? ''), $denseRows);
    }

    // ------------------------------------------------------------------ reading

    /**
     * Reads JDogo text, the same in every JDogo SDK: compact, readable and typed ('!JDOGO/2') text, any
     * JSON, and text written by JDogo 1.x when it is not a valid document and carries a 1.x marker (spec
     * 2.1 section 10). A byte-order mark is ignored and empty or whitespace-only text reads as null.
     * decode() never makes up values.
     *
     * @param bool $documentOnly read compact and readable documents and JSON only, as decode() did in 2.x:
     *   typed and 1.x text throw SyntaxError. For input that must be a document.
     * @param int $maxExpansion bytes a document may copy through column constants, dictionaries, prefixes,
     *   suffixes and '^' cells (spec 2.3.2 section 8)
     * @throws SyntaxError|LimitError
     */
    public static function decode(
        string $text,
        int $maxDepth = self::MAX_DEPTH,
        int $maxCollection = self::MAX_COLLECTION,
        bool $documentOnly = false,
        int $maxExpansion = self::MAX_EXPANSION,
    ): mixed {
        if ($documentOnly) {
            return Decoder::decode($text, $maxDepth, $maxCollection, $maxExpansion);
        }
        $text = Text::valid($text);
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        $legacy = new Legacy($maxDepth, $maxCollection, $maxExpansion);
        if (str_starts_with(Legacy::trimSpace($text), '!JDOGO/2')) {
            return $legacy->decodeTyped($text);
        }
        try {
            return Decoder::decode($text, $maxDepth, $maxCollection, $maxExpansion);
        } catch (SyntaxError $e) { // a limit is the answer, not a sign of 1.x text
            if (Legacy::looksV1($text)) {
                return $legacy->decodeV1($text);
            }
            throw $e;
        }
    }

    /**
     * decode(), under its 2.x name.
     *
     * @deprecated 3.0 use decode(), which reads the same text; kept until 3.1
     * @throws SyntaxError|LimitError
     */
    public static function read(string $text, int $maxDepth = self::MAX_DEPTH, int $maxCollection = self::MAX_COLLECTION): mixed
    {
        return self::decode($text, $maxDepth, $maxCollection);
    }

    // ------------------------------------------------------------------ JSON and values

    /**
     * Reads JSON text into the value model: keys in order, objects (also `{}`) as JsonObject, integers of
     * any size exactly, 88.0 a float. Unlike json_decode, nothing is lost.
     *
     * @throws SyntaxError
     */
    public static function fromJson(string $json): mixed
    {
        return Value::fromJson($json);
    }

    /** Compact JSON with keys in order, big integers as bare digits, NaN and infinities as null. */
    public static function toJson(mixed $value): string
    {
        return Value::toJson($value);
    }

    /**
     * Whether two values are the same JSON value: numbers by value (5 and 5.0 are equal, spec 2.1 rule
     * 5.2), objects by their keys in order and their values.
     */
    public static function equal(mixed $a, mixed $b): bool
    {
        return Value::equal($a, $b);
    }
}

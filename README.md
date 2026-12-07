<p align="center"><a href="https://jdogo.dev"><img src="https://jdogo.dev/assets/readme/hero.svg" alt="The same five records cost 121 tokens as JSON, 83 as TOON and 67 as JDogo" width="100%"></a></p>

# JDogo for PHP

[![Packagist](https://img.shields.io/packagist/v/jdogo/jdogo.svg)](https://packagist.org/packages/jdogo/jdogo)
[![License](https://img.shields.io/badge/license-Apache--2.0-green.svg)](https://www.apache.org/licenses/LICENSE-2.0)
[![Spec](https://img.shields.io/badge/spec-2.3.2-2e44d6.svg)](https://github.com/jdogo-dev/jdogo-spec)
[![Docs](https://img.shields.io/badge/docs-jdogo.dev-orange.svg)](https://jdogo.dev/docs/sdks)

JDogo is a compact, lossless text format for JSON-like data, made for LLM prompts and APIs. A list of objects becomes a table whose structure appears once, in a header, and the rows hold only values:

```text
@id+,customer,status,total
1001,Customer 0,shipped,20
1,Customer 1,pending,25
1,Customer 2,shipped,30
```

`id+` stores each id as the difference from the one above.

This package implements **JDogo spec 2.3.2**. It writes the same bytes as the [Java](https://github.com/jdogo-dev/jdogo-java), [Python](https://github.com/jdogo-dev/jdogo-python), [TypeScript](https://github.com/jdogo-dev/jdogo-js), [Go](https://github.com/jdogo-dev/jdogo-go), [Rust](https://github.com/jdogo-dev/jdogo-rust), [C#](https://github.com/jdogo-dev/jdogo-csharp), [Dart](https://github.com/jdogo-dev/jdogo-dart), [Swift](https://github.com/jdogo-dev/jdogo-swift) and [Ruby](https://github.com/jdogo-dev/jdogo-ruby) SDKs on every shared vector in [jdogo-spec](https://github.com/jdogo-dev/jdogo-spec), and reads everything they write.

**[Try it on your own data in the playground →](https://jdogo.dev/playground)** · [Docs for PHP](https://jdogo.dev/docs/sdk/php) · [Benchmarks](https://jdogo.dev/benchmarks) · [Every SDK](https://jdogo.dev/docs/sdks)

## Why JDogo

| | Measured |
|---|---|
| **Fewer tokens** | −53% prompt tokens against JSON, −30% against TOON 4.4, on 60 production payloads (o200k) |
| **Smaller on the wire** | 66% fewer bytes than minified JSON on 200 test payloads, 31% fewer after gzip and 21% smaller than Avro after gzip |
| **Lossless** | 200 of 200 round trips exact: key order, integers beyond 64 bits, every decimal digit, `null` kept apart from a missing value |
| **No schema to share** | Each document carries its own header, so a new field is a new column; Avro with an inferred schema kept 161 of the same 200 |
| **Same accuracy for models** | Five current models answered table questions about as well from JDogo as from JSON (364 vs 369 of 370, not a significant difference), with 40% fewer input tokens |
| **One format, eleven languages** | Every SDK writes the same bytes and reads every other's output, checked by shared vectors and cross-language fuzzing on every build |
| **Safe to adopt** | Any JSON is valid JDogo, so a reader accepts both and you can switch one service at a time |

## Where it fits

- **LLM prompts and agent tool results.** Encode rows before they go into a prompt: the model reads them as accurately as JSON, for about half the tokens.
- **APIs between services.** Send the body as `Content-Type: application/jdogo` to clients that ask for it with `Accept: application/jdogo`, and keep JSON for the rest. A PHP service can talk to Python, TypeScript, Java or any other JDogo SDK.
- **Queues, logs and files.** Event batches, telemetry and exports shrink the most: in the benchmark, a Kafka batch is 88% smaller than JSON and a 500-point time series 85% smaller, still 50% and 59% smaller after gzip.

## Install

```bash
composer require jdogo/jdogo
```

PHP 8.1 or newer. No dependencies, and no extensions beyond PHP's always-on PCRE: `mbstring` and `gmp` are used when they are loaded, never required.

## Quick start

```php
use JDogo\JDogo;

$text = JDogo::encode([
    ['id' => 1001, 'status' => 'shipped', 'total' => 20],
    ['id' => 1002, 'status' => 'pending', 'total' => 25.5],
]);
// "@id,status,total\n1001,shipped,20\n1002,pending,25.5"

$rows = JDogo::decode($text);  // a list of two JDogo\JsonObject rows
$rows[1]['status'];          // "pending"
JDogo::equal($rows, [        // true: the same JSON value
    ['id' => 1001, 'status' => 'shipped', 'total' => 20],
    ['id' => 1002, 'status' => 'pending', 'total' => 25.5],
]);
json_encode($rows);          // '[{"id":1001,...},{"id":1002,...}]', keys in order
```

## Modes

| Method | Writes | Spec |
|---|---|---|
| `JDogo::encode($v)` | The compact document: column differences (`id+`), dictionaries (`status@a;b`), shared prefixes and suffixes (`email$@example.com`), constants (`n=42`), ditto marks (`^`). The default, lossless format. | 2.0, 2.3 |
| `JDogo::encode($v, timeDeltas: true)` | The same, with columns of UTC timestamps stored as differences (`ts+t`, `ts+t3`). Readers on spec 2.1 reject them, so turn it on once every reader is on 2.2. | 2.2 |
| `JDogo::encode($v, mode: JDogo::READABLE)` | Readable JDogo: full keys and values, no differences or dictionaries; wide sparse rows as `@:` record lines. Larger, but easy to read in logs and prompts. The `question:` and `denseRows:` arguments match the other SDKs' prompt encoder. | 2.3 §3 |
| `JDogo::encode($v, mode: JDogo::TYPED)` | Typed JDogo: a line `!JDOGO/2 @doc`, then the compact document. | 2.0 §8 |
| `JDogo::encodeValue($v)` | One value on one line, readable on its own (a context value, a tool payload). | 2.1 §2 |

| Method | Reads |
|---|---|
| `JDogo::decode($text)` | Everything, as in every JDogo SDK (spec 2.1 §10): ignores a byte-order mark, reads compact, readable and typed JDogo and any JSON, and falls back to the JDogo 1.x reader only when the text is not a valid document and carries a 1.x marker. |

The 3.0 names are the same in every JDogo SDK: `encode` with a `mode` and `decode`. `JDogo::read()` and `JDogo::encodeTyped()` still work but are deprecated until 3.1 (`read` is now `decode`). In 2.x `decode` read documents and JSON only; it now also reads typed and 1.x text, and `JDogo::decode($text, documentOnly: true)` keeps the 2.x behaviour. `encodeReadable($v, question: $q, denseRows: true)` stays for its options. An unknown mode, or `timeDeltas` with a mode other than `compact`, throws `InvalidArgumentException`.

Malformed text throws `JDogo\SyntaxError` with the byte offset (`$e->offset`); readers never invent values such as nulls for missing cells. Documents nested deeper than 64 levels or with more than 100,000 items in one list throw `JDogo\LimitError` (change the limits with the `maxDepth:` and `maxCollection:` arguments). Both extend `JDogo\JDogoException`. The encoders refuse values nested deeper than 64 levels, so they never write text a reader would reject.

## Values

PHP arrays cannot tell `{}` from `[]`, or a list from an object whose keys are `"0"`, `"1"`, ..., and they turn the key `"1"` into the int `1`. So decoded objects come back as `JDogo\JsonObject`, an ordered object that keeps those apart:

| JSON | PHP |
|---|---|
| null | `null` |
| true, false | `bool` |
| string | `string` (UTF-8) |
| integer | `int`, or `JDogo\BigInt` beyond 64 bits (kept exactly as its digits) |
| other number | `float` (`88.0` stays a float) |
| list | a PHP list (`array_is_list`) |
| object | `JDogo\JsonObject`, keys in order, also when empty |

`JsonObject` implements `ArrayAccess`, `IteratorAggregate`, `Countable` and `JsonSerializable`. Its keys are always strings: `$obj['1']` and `$obj[1]` are the same key, `keys()` returns `"1"`, and iteration yields string keys. `has($key)` tells a null value from a missing key (`isset()` is false for both, as with arrays). `toArray()` gives a plain PHP array.

The encoders take:

- the decoded types above, and `JsonObject::of('id', 1, 'name', 'Ana')`;
- a **list** (`[]` and `['a', 'b']`) as a list, and any other **array** as an object, keys in their order (integer keys become their decimal names);
- `stdClass` as an object (`new stdClass` is `{}`), and any other object by its public properties, as `json_encode` does;
- `JsonSerializable` through `jsonSerialize()`, backed enums by their value, and `GMP` numbers.

`JDogo::fromJson()` reads JSON text into this model with nothing lost (key order, `{}`, big integers, `88.0`), `JDogo::toJson()` writes it back (big integers as bare digits), and `JDogo::equal()` compares two values (5 and 5.0 are equal, spec 2.1 rule 5.2).

Numbers follow the spec: a whole float below 10^15 is written as an integer, other floats with the shortest round-trip digits in ECMAScript layout (`.5`, `1e-7`, `1e+21`), whatever `serialize_precision` is set to; NaN and infinities as `null`; and a number too large for a 64-bit float (`1e999`) is a parse error. JDogo text is UTF-8: invalid UTF-8 in strings or in text being read becomes U+FFFD. Lengths and character classes in column choices count UTF-16 units, as the other SDKs do, so the bytes match theirs.

## Not in this release

This package is the codec. The AI helpers of the other SDKs (`ask()` and compute, the prompt builder and its instructions, the optimizer, MCP, context sync), the streaming reader and writer, and writing JDogo 1.x text are not included.

## Learn more

- [PHP on jdogo.dev](https://jdogo.dev/docs/sdk/php): install, types, options, limits and errors
- [Service-to-service transfer](https://jdogo.dev/docs/use-transfer): measurements, setup and rollout
- [Format guide](https://jdogo.dev/docs/format) and the [specification](https://github.com/jdogo-dev/jdogo-spec)
- [Benchmarks](https://jdogo.dev/benchmarks): every payload, format and model, from recorded runs
- [Playground](https://jdogo.dev/playground): paste your own data and compare formats

## Development

PHP is not needed on the host; the official images work:

```bash
git submodule update --init   # the shared fixtures, in spec/
docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/src -w /src composer:2 install
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/src -w /src php:8.3-cli vendor/bin/phpunit
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/src -w /src php:8.3-cli vendor/bin/phpstan analyse
```

The tests check every codec vector in `spec/fixtures` byte for byte, plus unit tests, a seeded random round trip in every mode and a mutation test of the readers. `JDOGO_SPEC_DIR` points them at another checkout of jdogo-spec.

`bin/fuzzbridge.php` and `bin/bench.php` are the PHP sides of the cross-language fuzzers (`scripts/fuzz_codecs.py`) and benchmark (`scripts/bench_codecs.py`) in the jdogo hub. They run with a bare `php`, without `composer install`:

```bash
php bin/fuzzbridge.php decode in.json out.json
php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M bin/bench.php spec/fixtures/conformance_encode_vectors.json out.json
```

## License

Apache 2.0

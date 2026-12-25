# Changelog

## Unreleased

- Composer downloads from Packagist now contain only `src/`, `composer.json`, the README, the changelog and the license (`.gitattributes` `export-ignore`): no tests, spec vectors, CI files or dev scripts.

## 3.1.1 (2026-12-25)

All 11 JDogo SDKs are released together as 3.1.1, on jdogo-spec `471a217`. The only code change is in jdogo-js (TypeScript / JavaScript).

- No changes in this SDK; it is released so every SDK keeps one version.

## 3.1.0 (2026-12-24)

All 11 JDogo SDKs are released together as 3.1.0, on jdogo-spec `471a217` (218 shared compute cases).

- **New: `JDogo\Compute`**, ported from the Python, TypeScript and Java SDKs. A model answers a question about a table with a one-line query expression and `Compute::run()` evaluates it over the rows exactly: count, count distinct, sum, avg, min, max, median, group by (top, bottom, rank, having), ratio and percent, with `where` filters, nested fields and list items. `Compute::verify()` recomputes the answer with a second, independent evaluator and returns "passed", "mismatch: ..." or "not checked: ...". Also `Compute::schemaCard()`, `prompt()`, `routingPrompt()`, `parseAnswer()`, `isNeedRows()` and the `INSTRUCTION` / `ROUTING_INSTRUCTION` text. There is no `ask()` in this SDK: send the prompt to your own model.
- **Exact sums** (the rules of jdogo-js 3.0.3): `sum` adds each value as the decimal it is written as (0.1 + 0.2 is 0.3; whole totals past 2^53 and past 64 bits stay exact) in pure PHP, without bcmath or gmp. The result is an int or a float when one holds the total exactly, else its digits in a string. `avg` divides the exact total, `median` takes the midpoint without overflow, and INF or NAN in an aggregate is an "out of range" error. `verify()` recounts whole sums exactly, so a rounded total is a mismatch.
- **Group-by and `Compute::verify()` use exact totals:** `top` / `bottom` / `rank` group scores for `sum` and `avg` come from the exact total, so 1e14 + 0.001 - 1e14 ranks as 0.001 (it ranked as 0), and only equal scores tie (no 1e-9 tolerance). `verify()` recounts decimal sums as written with its own helper and takes `avg` from the exact total instead of a float sum.
- **Full data view:** `Compute::prompt($question, $data, 'full')` sends the data itself instead of the schema card: the instruction, then a JDogo AUTO data block (a plain-language note on the header features the table uses, `Data (N rows):` and the readable JDogo text, rows numbered from 20 rows), then the question, byte for byte the Python, TypeScript and Java full view. `'schema'` stays the default; any other view throws `InvalidArgumentException`. Tests check 16 prompts made by the Python SDK (`tests/compute_full_view_vectors.json`).
- Tests run all 218 shared compute vectors and the instruction text of spec commit `471a217`.
- The Packagist page links to https://jdogo.dev (`homepage`).

## 3.0.2 (2026-12-08)

Spec 2.3.2. No output changes: every document is written with the same bytes as 3.0.1.

- No code changes.
- Tests run the shared vectors of spec commit `89e5317` (6 new API cases).

## 3.0.1 (2026-12-06)

Spec 2.3.2. No output changes for any value that encoded in 3.0.0.

- **Fix: objects inside arrays.** An object, a backed enum, a `JsonSerializable` or a `GMP` number inside a list or map threw a PHP `Error` ("Call to undefined method ...::toArray()") instead of being written; only a top-level object worked. A list of DTOs, entities or models now encodes as a table, as the README describes.
- **Security: expansion limit (spec 2.3.2 section 8).** Column constants, dictionary entries, prefixes, suffixes and `^` cells let a short document stand for far more data: 0.3 MB could read as 10 GB, and each repeated list or object was copied. `JDogo::decode` now counts what these copy (in bytes) and throws `LimitError` past 50,000,000 (`maxExpansion:`, `JDogo::MAX_EXPANSION`).
- **`DateTimeInterface` values encode as ISO 8601 with milliseconds** (`2026-01-02T03:04:05.678+00:00`); they were written as an empty object.
- A limit error is no longer retried as 1.x text.
## 3.0.0 (2026-12-05)

The first release, with the 3.0 names that every JDogo SDK shares. It implements spec 2.3.1 and writes the same bytes as the Java, Python, TypeScript, Go, Dart, Swift, Rust and C# SDKs.

- **`encode` takes a mode:** `JDogo::encode($v, mode: JDogo::READABLE)` or `JDogo::TYPED`; `JDogo::COMPACT` is the default. An unknown mode, or `timeDeltas` with another mode, throws `InvalidArgumentException`.
- **`decode` reads everything** (typed JDogo, documents, any JSON, and JDogo 1.x when the text carries a 1.x marker), as `decode` does in every SDK. `read()` and `encodeTyped()` remain, deprecated, until 3.1. `JDogo::decode($text, documentOnly: true)` keeps 2.x `decode`: documents and JSON only.
- `SPEC_VERSION` is `2.3.1` (it said 2.3.0) and `VERSION` is `3.0.0`. Tests run the shared 3.0 API vectors (`spec/fixtures/api_vectors.json`, 56 cases); the spec submodule moves to jdogo-spec 75f9119.
- CI reads the private `jdogo-spec` with the `SUBMODULES_TOKEN` secret.

Spec 2.3.1 (round trips): four values that did not read back as written, fixed as in every other SDK.

- Record lines (`@:`): a list or object value is followed by its space, so the next `name=value` field reads (rule 7.1).
- Readable affix columns: a middle part that starts with `~` or `^` is quoted (rule 7.2).
- A top-level string that starts with U+FEFF or `!JDOGO/` is quoted, like one that starts with `@` (rule 7.3).
- Record lines write fractional floats with the leading zero, `0.5` and `-0.25` (rule 7.4).
- New test for the shared `round_trip_vectors.json`; the spec submodule moves to 2.3.1 (7c1e39e).

The codec, built as 2.4.0 and never published:

- `JDogo::encode` (compact documents, optional spec 2.2 time columns), `encodeReadable` (with `question` and `denseRows`), `encodeTyped` and `encodeValue`; the same bytes as the Java, Python, TypeScript, Go, Dart and Swift SDKs on every shared vector.
- `JDogo::read` (byte-order mark, typed JDogo, documents, JDogo 1.x fallback) and `JDogo::decode`, with depth and size limits; errors are `SyntaxError` and `LimitError`.
- The value model: `JsonObject` (ordered, keeps `{}` apart from `[]`), `BigInt` for integers beyond 64 bits, lists as PHP lists; `fromJson`, `toJson` and `equal`.
- `bin/fuzzbridge.php` and `bin/bench.php` for the hub's cross-language fuzzers and benchmark.

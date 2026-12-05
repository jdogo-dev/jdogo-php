# Changelog

## 3.0.0 (unreleased)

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

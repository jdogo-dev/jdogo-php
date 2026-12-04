# Changelog

## 2.4.0 (unreleased)

The first PHP release, in step with the other SDKs' 2.4.0. It implements JDogo spec 2.3.0.

- `JDogo::encode` (compact documents, optional spec 2.2 time columns), `encodeReadable` (with `question` and `denseRows`), `encodeTyped` and `encodeValue`; the same bytes as the Java, Python, TypeScript, Go, Dart and Swift SDKs on every shared vector.
- `JDogo::read` (byte-order mark, typed JDogo, documents, JDogo 1.x fallback) and `JDogo::decode`, with depth and size limits; errors are `SyntaxError` and `LimitError`.
- The value model: `JsonObject` (ordered, keeps `{}` apart from `[]`), `BigInt` for integers beyond 64 bits, lists as PHP lists; `fromJson`, `toJson` and `equal`.
- `bin/fuzzbridge.php` and `bin/bench.php` for the hub's cross-language fuzzers and benchmark.

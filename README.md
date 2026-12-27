<p align="center">
  <a href="https://jdogo.dev">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://jdogo.dev/assets/readme/hero-dark.svg">
      <source media="(prefers-color-scheme: light)" srcset="https://jdogo.dev/assets/readme/hero-light.svg">
      <img alt="JDogo: 67 tokens vs TOON 83 and JSON 121 for the same five records" src="https://jdogo.dev/assets/readme/hero.svg" width="100%">
    </picture>
  </a>
</p>

<p align="center">
  <a href="https://packagist.org/packages/jdogo/jdogo"><img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/badges/packagist.svg" alt="Packagist v3.1.1"></a>
  <a href="https://www.php.net"><img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/badges/php-ver.svg" alt="PHP 8.1+"></a>
  <a href="https://github.com/jdogo-dev/jdogo-spec"><img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/badges/spec.svg" alt="Spec 2.3.2"></a>
  <a href="https://www.apache.org/licenses/LICENSE-2.0"><img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/badges/license.svg" alt="Apache-2.0"></a>
  <a href="https://jdogo.dev/docs/sdk/php"><img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/badges/docs.svg" alt="Docs"></a>
  <a href="https://youtu.be/r4_eN3yPzdk"><img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/badges/youtube.svg" alt="Watch Official Film"></a>
</p>

<p align="center">
  <strong>JDogo for PHP</strong> — Zero-dependency Spec 2.3.2 codec for Laravel, Symfony, APIs, and LLM prompts.<br>
  Half the LLM tokens, smaller than gzipped Avro, 100% lossless · Byte-identical across 11 languages · PHP 8.1+.
</p>

<p align="center">
  <a href="https://jdogo.dev/playground"><strong>Playground</strong></a> ·
  <a href="https://jdogo.dev/docs/sdk/php">PHP Docs</a> ·
  <a href="https://jdogo.dev/benchmarks">Benchmarks</a> ·
  <a href="https://jdogo.dev/docs/sdks">All 11 Languages</a>
</p>


<p align="center">
  <a href="https://youtu.be/r4_eN3yPzdk">
    <img src="https://raw.githubusercontent.com/jdogo-dev/jdogo/main/docs/images/readme/launch-film-thumb.jpg" alt="Watch JDogo 3.0 Official Launch Film on YouTube (−53.6% tokens, smaller than Avro, zero code changes)" width="85%">
  </a><br>
  <sub><a href="https://youtu.be/r4_eN3yPzdk">▶ Watch the official JDogo 3.0 launch film on YouTube (1:47)</a></sub>
</p>

---

## Install & Quick Start

```bash
composer require jdogo/jdogo
```

```php
use JDogo\JDogo;

$text = JDogo::encode([
    ['id' => 1001, 'status' => 'shipped', 'total' => 20],
    ['id' => 1002, 'status' => 'pending', 'total' => 25.5],
]);
// "@id,status,total\n1001,shipped,20\n1002,pending,25.5"

$rows = JDogo::decode($text); // list of ordered JDogo\JsonObject rows
$rows[1]['status'];           // "pending"
```

Supports `JsonSerializable`, `BackedEnum`, and `DateTimeInterface` (as ISO-8601), with `JDogo\BigInt` for arbitrary-size integers. No extensions required beyond standard PCRE.

---

## Why PHP backends use JDogo

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://jdogo.dev/assets/readme/tokens-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://jdogo.dev/assets/readme/tokens-light.svg">
    <img alt="Prompt tokens across 60 production payloads: JDogo 111,674 vs TOON 161,677 vs JSON 240,541" src="https://jdogo.dev/assets/readme/tokens.svg" width="100%">
  </picture>
</p>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://jdogo.dev/assets/readme/wire-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://jdogo.dev/assets/readme/wire-light.svg">
    <img alt="Wire size after gzip across 200 payloads: JDogo 332 KB vs Avro 417 KB vs JSON 480 KB" src="https://jdogo.dev/assets/readme/wire.svg" width="100%">
  </picture>
</p>

- **−53.6% LLM prompt tokens** vs. minified JSON and **−30.9%** vs. TOON 4.4 (`o200k`).
- **30.8% smaller than gzipped JSON** and **20.5% smaller than gzipped Avro**, with **no schema registry**.
- **200/200 lossless round trips** and **zero migration** (any valid JSON is valid JDogo).
- **Byte-identical** to Python, TypeScript, Java, Go, Rust, C#, Dart, Swift, and Ruby.

---

## Modes, timestamps & security limits

```php
// Readable mode or delta-encoded UTC timestamps (+t / +t3):
$logs = JDogo::encode($events, timeDeltas: true);
$readable = JDogo::encode($events, mode: JDogo::READABLE);

// Safe by default (Spec 2.3.2): depth <= 64, collection <= 100k, expansion <= 50M chars
$data = JDogo::decode($untrusted, maxExpansion: 50_000_000);
```

Full API & examples: **[jdogo.dev/docs/sdk/php](https://jdogo.dev/docs/sdk/php)**.

---

## Compute: exact answers about tables

Instead of counting rows itself, the model writes a one-line query (`count where status = "SHIPPED"`, `sum(amount)`, `top 3 group by team with sum(points)`) and `JDogo\Compute` evaluates it over the rows. The model's text is only parsed by a small grammar, never executed.

```php
use JDogo\Compute;

$prompt = Compute::prompt('How many orders shipped?', $rows);  // instruction + schema card + question
$prompt = Compute::prompt('How many orders shipped?', $rows, 'full');  // the rows themselves as JDogo
$expr = Compute::parseAnswer($reply);                         // null for NEED_ROWS or no expression
$result = Compute::run($expr, $rows);                         // $result->ok, $result->value, $result->error
$status = Compute::verify($expr, $rows, $result->value);      // "passed", "mismatch: ..." or "not checked: ..."
```

Sums are exact: each value adds as the decimal it is written as, so `0.1 + 0.2` is `0.3` and whole totals past 2^53 or past 64 bits stay exact. A total that neither an int nor a float holds exactly comes back as its decimal digits in a string (`"10000000000000000.5"`). `verify()` recomputes the answer with a second, simpler evaluator, so a rounded total is a mismatch. Rows can be `JsonObject` (from `JDogo::decode` or `JDogo::fromJson`), `stdClass`, or arrays with string keys. Every case in the shared compute vectors passes.

---

## Not in this release

This package is the codec and compute. The other AI helpers of the other SDKs (`ask()`, the prompt builder and its instructions, the optimizer, MCP, context sync), the streaming reader and writer, and writing JDogo 1.x text are not included. `Compute` has the same parts as their compute module, as a class of its own: you send the prompt to your model.

<details>
<summary><strong>Values and type mapping</strong></summary>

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

</details>

<details>
<summary><strong>Development & testing</strong></summary>

```bash
git clone --recurse-submodules https://github.com/jdogo-dev/jdogo-php
cd jdogo-php
composer install && vendor/bin/phpunit
```

</details>

## More from JDogo

This package is one part of JDogo. Around the same format:

- **MCP proxy, no code changes.** [`@jdogo/mcp-proxy`](https://github.com/jdogo-dev/jdogo-mcp-proxy) sits in front of any MCP server in Claude Code, Cursor or Codex: smaller tool results, big tables kept as handles the agent asks exact questions of, only the changes on later calls, exported files as handles (`lens`), and opt-in fresh answers in long sessions. Start with `npx -y @jdogo/mcp-proxy init --client codex` (or `claude`, `cursor`).
- **Exact answers.** The compute in this SDK is the same computation and check the proxy's `jdogo_ctx` and `lens` use: the model writes a query, JDogo computes it over every row and checks the result. See [grounded compute](https://jdogo.dev/docs/grounded-compute). Known issue in proxy 4.4.0: arithmetic between columns (`price * qty`) is done in floating point and can be off while the answer says checked; the fix is [in review](https://github.com/jdogo-dev/jdogo-mcp-proxy/pull/34).
- **Measured in long agent sessions.** With data that changed every turn, agents using the proxy's handles and refresh policy answered 316 of 432 questions correctly against 182 with raw JSON (Claude Haiku) and 90 of 96 against 76 (Codex); simulated workloads, limits on the [benchmarks page](https://jdogo.dev/benchmarks#lsTitle).
- **Try it** in the [playground](https://jdogo.dev/playground), or read the [docs](https://jdogo.dev/docs).

## License

[Apache-2.0](LICENSE)

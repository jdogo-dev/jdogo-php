<?php

declare(strict_types=1);

/*
 * The PHP side of the cross-language codec benchmark in the jdogo hub (scripts/bench_codecs.py). Every
 * SDK's bench program does the same:
 *
 *   php bin/bench.php <conformance_encode_vectors.json> <out.json>
 *
 * It reads the 206 shared values, checks that its compact output equals the shared bytes, then times one
 * pass over all values for each operation: compact encode, decode of the compact documents, readable
 * encode, and PHP's json_encode / json_decode as a baseline. Each time is the median of 11 batches of at
 * least 200 ms, after 1 s of warm-up. It writes nanoseconds per pass. Run it with OPcache's JIT for the
 * fastest numbers: php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M ...
 */

use JDogo\JDogo;

require __DIR__ . '/autoload.php';

if ($argc !== 3) {
    fwrite(STDERR, "usage: php bin/bench.php <conformance_encode_vectors.json> <out.json>\n");
    exit(2);
}
ini_set('memory_limit', '2G');

function median(callable $op): float
{
    for ($end = hrtime(true) + 1_000_000_000; hrtime(true) < $end;) {
        $op();
    }
    $start = hrtime(true);
    $op();
    $per = max(1, intdiv(200_000_000, max(hrtime(true) - $start, 1000)));
    $batches = [];
    for ($b = 0; $b < 11; $b++) {
        $start = hrtime(true);
        for ($i = 0; $i < $per; $i++) {
            $op();
        }
        $batches[] = (hrtime(true) - $start) / $per;
    }
    sort($batches);
    return $batches[5];
}

$raw = (string) file_get_contents($argv[1]);
$parsed = JDogo::fromJson($raw);
/** @var list<array<string, mixed>> $plain the same values as json_decode reads them, for the baseline */
$plain = json_decode($raw, true, 1024, JSON_THROW_ON_ERROR);

$values = [];
$compact = [];
$plainValues = [];
$jsonTexts = [];
foreach ($parsed as $i => $vec) {
    $values[] = $vec->get('data');
    $compact[] = $vec->get('compact');
    $plainValues[] = $plain[$i]['data'];
    $jsonTexts[] = json_encode($plain[$i]['data']);
}
$mismatches = 0;
foreach ($values as $i => $v) {
    if (JDogo::encode($v) !== $compact[$i]) {
        $mismatches++;
    }
}

$sink = null;
$results = [
    'sdk' => 'php',
    'values' => count($values),
    'mismatches' => $mismatches,
    'ns' => [
        'encode' => median(function () use ($values, &$sink) {
            foreach ($values as $v) {
                $sink = JDogo::encode($v);
            }
        }),
        'decode' => median(function () use ($compact, &$sink) {
            foreach ($compact as $c) {
                $sink = JDogo::decode($c);
            }
        }),
        'readable' => median(function () use ($values, &$sink) {
            foreach ($values as $v) {
                $sink = JDogo::encodeReadable($v);
            }
        }),
        'json_encode' => median(function () use ($plainValues, &$sink) {
            foreach ($plainValues as $v) {
                $sink = json_encode($v);
            }
        }),
        'json_decode' => median(function () use ($jsonTexts, &$sink) {
            foreach ($jsonTexts as $t) {
                $sink = json_decode((string) $t, true);
            }
        }),
    ],
];
file_put_contents($argv[2], json_encode($results));

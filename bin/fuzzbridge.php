<?php

declare(strict_types=1);

/*
 * The PHP side of the cross-language fuzzers in the jdogo hub (scripts/fuzz_codecs.py,
 * scripts/fuzz_malformed.py). It speaks the same protocol as the other bridges:
 *
 *   php bin/fuzzbridge.php encode in.json out.json    in: JSON array of JSON texts;          out: [{ok, text | error}]
 *   php bin/fuzzbridge.php timeencode ...             the same, with spec 2.2 time columns turned on
 *   php bin/fuzzbridge.php reencode ...               in: documents; decode each and encode it again
 *   php bin/fuzzbridge.php decode in.json out.json    in: JSON array of documents (or null); out: [{ok, json | error}]
 *   php bin/fuzzbridge.php typedencode / typeddecode  the same, for typed JDogo
 *   php bin/fuzzbridge.php legacydecode               decode with the default reader (1.x fallback)
 *
 * Each result also carries "ms", the time the call took, and failures carry "errorType".
 */

use JDogo\JDogo;

require __DIR__ . '/autoload.php';

if ($argc !== 4) {
    fwrite(STDERR, "usage: php bin/fuzzbridge.php <mode> in.json out.json\n");
    exit(2);
}
[, $mode, $inFile, $outFile] = $argv;
ini_set('memory_limit', '2G');

/** @return array<string, mixed> */
function failure(\Throwable $e): array
{
    $type = substr(strrchr('\\' . $e::class, '\\') ?: '', 1);
    $msg = explode("\n", $e->getMessage())[0];
    return ['ok' => false, 'error' => "$type: $msg", 'errorType' => $type];
}

/** @return array<string, mixed> */
function run(string $mode, mixed $item): array
{
    if (!is_string($item)) {
        return failure(new \InvalidArgumentException('no input'));
    }
    try {
        switch ($mode) {
            case 'encode':
            case 'timeencode':
            case 'typedencode':
            case 'reencode':
                $v = $mode === 'reencode' ? JDogo::decode($item, documentOnly: true) : JDogo::fromJson($item);
                $text = match ($mode) {
                    'timeencode' => JDogo::encode($v, timeDeltas: true),
                    'typedencode' => JDogo::encode($v, mode: JDogo::TYPED),
                    default => JDogo::encode($v),
                };
                return ['ok' => true, 'text' => $text];
            case 'decode':
            case 'typeddecode':
            case 'legacydecode':
                $v = JDogo::decode($item, documentOnly: $mode === 'decode'); // 'decode': the document reader, as in the other bridges
                return ['ok' => true, 'json' => JDogo::toJson($v)];
        }
        return failure(new \InvalidArgumentException("unknown mode \"$mode\""));
    } catch (\Throwable $e) { // anything but the package's own errors is a finding, reported like any failure
        return failure($e);
    }
}

$items = JDogo::fromJson((string) file_get_contents($inFile)); // keeps lone surrogates as U+FFFD, as other bridges do
if (!is_array($items)) {
    fwrite(STDERR, "in.json must hold a JSON array\n");
    exit(1);
}
$out = [];
foreach ($items as $item) {
    $start = hrtime(true);
    $r = run($mode, $item);
    $r['ms'] = round((hrtime(true) - $start) / 1e6, 3);
    $out[] = $r;
}
file_put_contents($outFile, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));

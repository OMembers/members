<?php
// Plain PHP check: ORIS strings are cut to TBL_RACE column widths (#78).
require __DIR__ . '/../../www/lib/race_store.inc.php';

$long = RaceLimitFieldLengths([
    'nazev' => str_repeat('ž', 80),
    'misto' => str_repeat('a', 60),
    'odkaz' => 'https://example.test/' . str_repeat('x', 120),
    'oddil' => 'ZBM-TOO-LONG',
    'oris_region' => str_repeat('JM, ', 20),
    'kategorie' => str_repeat('H21;', 100),
    'datum' => 123,
]);
$short = RaceLimitFieldLengths(['nazev' => 'Krátký název', 'oris_region' => null]);

$cases = [
    'nazev 70 chars (multibyte)' => [mb_strlen($long['nazev'], 'UTF-8'), 70],
    'nazev valid utf8' => [mb_check_encoding($long['nazev'], 'UTF-8'), true],
    'misto 50' => [strlen($long['misto']), 50],
    'odkaz 100' => [strlen($long['odkaz']), 100],
    'oddil 8' => [$long['oddil'], 'ZBM-TOO-'],
    'oris_region 64' => [strlen($long['oris_region']), 64],
    'kategorie untouched' => [strlen($long['kategorie']), 400],
    'int untouched' => [$long['datum'], 123],
    'short untouched' => [$short['nazev'], 'Krátký název'],
    'null untouched' => [$short['oris_region'], null],
];
foreach ($cases as $name => $case) {
    if ($case[0] !== $case[1]) {
        throw new RuntimeException('Failed: ' . $name . ' got ' . var_export($case[0], true));
    }
}
echo count($cases) . " race store limit cases passed\n";

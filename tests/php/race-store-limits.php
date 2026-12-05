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

// OrisDeadlineToDb follows the external deadline policy of #72 (RegistrationDeadline):
// exact timestamp when $g_external_is_exact_registration_deadline is set, legacy day cutoff otherwise.
$deadlineInputs = [
    'Prague 23:59:59' => 1797807599,
    'UTC 23:59:59' => 1797811199,
    'summer noon' => 1782900000,
    'Prague 00:30 (previous UTC day)' => 1797723000,
    'empty' => 0,
    'null' => null,
];
$deadlineCases = [];
foreach ([true, false] as $exact) {
    $GLOBALS['g_external_is_exact_registration_deadline'] = $exact;
    foreach ($deadlineInputs as $name => $input) {
        $expected = $exact ? (int)$input : RegistrationDeadline((int)$input);
        $deadlineCases[($exact ? 'exact ' : 'legacy ') . $name] = [OrisDeadlineToDb($input), $expected];
    }
}
$GLOBALS['g_external_is_exact_registration_deadline'] = true;
foreach ($deadlineCases as $name => $case) {
    if ($case[0] !== $case[1]) {
        throw new RuntimeException('Failed: OrisDeadlineToDb ' . $name . ' got ' . var_export($case[0], true));
    }
}
echo count($deadlineCases) . " ORIS deadline cases passed\n";

// Race dates (not deadlines) compared by calendar day (#78): a server that ran in UTC stored UTC midnight,
// the app now computes Prague midnight for the same day -> no "date changed".
date_default_timezone_set('UTC');
$utcMidnight = mktime(0, 0, 0, 12, 20, 2026);          // 2026-12-20 00:00 UTC (old server)
$utcSummer = mktime(0, 0, 0, 7, 1, 2026);
date_default_timezone_set('Europe/Prague');
$pragueMidnight = mktime(0, 0, 0, 12, 20, 2026);       // 2026-12-19 23:00 UTC (new bootstrap)
$pragueSummer = mktime(0, 0, 0, 7, 1, 2026);
$pragueNextDay = mktime(0, 0, 0, 12, 21, 2026);
$stored = ['datum' => (string)$utcMidnight, 'datum2' => '0', 'prihlasky1' => (string)$pragueSummer, 'nazev' => 'Závod'];
$dayCases = [
    'offsets differ' => [$utcMidnight !== $pragueMidnight, true],
    'same day winter' => [MembersSameDay($utcMidnight, $pragueMidnight), true],
    'same day summer' => [MembersSameDay($utcSummer, $pragueSummer), true],
    'next day differs' => [MembersSameDay($utcMidnight, $pragueNextDay), false],
    'zero vs zero' => [MembersSameDay(0, '0'), true],
    'zero vs date' => [MembersSameDay(0, $pragueMidnight), false],
    'no change detected' => [getChangedUpdates($stored, ['datum' => $pragueMidnight, 'datum2' => 0, 'prihlasky1' => $pragueSummer, 'nazev' => 'Závod']), []],
    'deadline time change detected' => [getChangedUpdates($stored, ['prihlasky1' => $pragueSummer + 3600]), ['prihlasky1' => $pragueSummer + 3600]],
    'real change detected' => [getChangedUpdates($stored, ['datum' => $pragueNextDay, 'datum2' => 0, 'prihlasky1' => $pragueSummer, 'nazev' => 'Jiný']), ['datum' => $pragueNextDay, 'nazev' => 'Jiný']],
];
foreach ($dayCases as $name => $case) {
    if ($case[0] !== $case[1]) {
        throw new RuntimeException('Failed: ' . $name . ' got ' . var_export($case[0], true));
    }
}
echo count($dayCases) . " race day comparison cases passed\n";
